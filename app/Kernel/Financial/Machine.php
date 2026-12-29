<?php

declare(strict_types=1);

namespace App\Kernel\Financial;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Checkout\StatusMemory;
use Illuminate\Support\Facades\DB;

/** The legal moves of every request, in one table. A move is a guarded update, a state event, an audit event and an outbox event. */
final class Machine
{
    private const TABLES = ['DEPOSIT' => 'deposit_requests', 'MANUAL_DEPOSIT' => 'manual_deposits', 'WITHDRAWAL' => 'withdrawal_requests', 'FUNDING_REQUEST' => 'float_funding_requests'];

    /** from => [to...]; the event name is given by EVENTS */
    public const MOVES = [
        'DEPOSIT' => [
            'CREATED' => ['NO_AGENT_AVAILABLE', 'AGENT_ASSIGNED'],
            'AGENT_ASSIGNED' => ['AWAITING_PAYMENT'],
            'AWAITING_PAYMENT' => ['EXPIRED', 'PAYMENT_SUBMITTED'],
            'PAYMENT_SUBMITTED' => ['PAYMENT_NOT_FOUND', 'PROVIDER_CREDIT_PENDING'],
            'PROVIDER_CREDIT_PENDING' => ['RECOVERY_PENDING', 'FAILED_PROVIDER', 'CONFIRMED'],
            'RECOVERY_PENDING' => ['FAILED_PROVIDER', 'CONFIRMED'],
        ],
        'MANUAL_DEPOSIT' => [
            'DRAFT' => ['HARD_HOLD_CREATED'], 'HARD_HOLD_CREATED' => ['PROVIDER_CREDIT_PENDING'],
            'PROVIDER_CREDIT_PENDING' => ['RECOVERY_PENDING', 'FAILED_PROVIDER', 'CONFIRMED'],
            'RECOVERY_PENDING' => ['FAILED_PROVIDER', 'CONFIRMED'],
        ],
        'WITHDRAWAL' => [
            'CREATED' => ['HOLD_PENDING'],
            'HOLD_PENDING' => ['PLAYER_BALANCE_HELD', 'HOLD_FAILED'],
            'PLAYER_BALANCE_HELD' => ['AGENT_ASSIGNED', 'CANCEL_PENDING'],
            'AGENT_ASSIGNED' => ['PROCESSING', 'AGENT_ASSIGNED', 'CANCEL_PENDING'],
            'PROCESSING' => ['AGENT_ASSIGNED', 'CANCEL_PENDING', 'PAYOUT_CLAIMED', 'FROZEN_FOR_REVIEW'],
            'FROZEN_FOR_REVIEW' => ['PAYOUT_CLAIMED', 'AGENT_ASSIGNED', 'CANCEL_PENDING'],
            'PAYOUT_CLAIMED' => ['PROVIDER_CONFIRM_PENDING', 'CONFIRMED', 'RECOVERY_PENDING', 'EXCEPTION_REVIEW'],
            'PROVIDER_CONFIRM_PENDING' => ['CONFIRMED', 'RECOVERY_PENDING', 'EXCEPTION_REVIEW'],
            'RECOVERY_PENDING' => ['CONFIRMED', 'EXCEPTION_REVIEW'],
            'EXCEPTION_REVIEW' => ['CONFIRMED', 'EXCEPTION_RESOLVED_CREDIT_AGENT', 'EXCEPTION_RESOLVED_UNPAID'],
            'CANCEL_PENDING' => ['PROVIDER_RELEASE_PENDING', 'CANCELLED'],
            'PROVIDER_RELEASE_PENDING' => ['CANCELLED'],
        ],
        'FUNDING_REQUEST' => [
            'SUBMITTED' => ['UNDER_REVIEW', 'APPROVED', 'REJECTED', 'WITHDRAWN'],
            'UNDER_REVIEW' => ['APPROVED', 'REJECTED', 'WITHDRAWN'],
            'APPROVED' => ['EXECUTED', 'UNDER_REVIEW', 'REJECTED'],
        ],
    ];

    public const TERMINAL = [
        'DEPOSIT' => ['NO_AGENT_AVAILABLE', 'EXPIRED', 'PAYMENT_NOT_FOUND', 'FAILED_PROVIDER', 'CONFIRMED'],
        'MANUAL_DEPOSIT' => ['FAILED_PROVIDER', 'CONFIRMED'],
        'WITHDRAWAL' => ['HOLD_FAILED', 'CANCELLED', 'CONFIRMED', 'EXCEPTION_RESOLVED_CREDIT_AGENT', 'EXCEPTION_RESOLVED_UNPAID'],
        'FUNDING_REQUEST' => [],
    ];

    private const EVENTS = [
        'DEPOSIT' => ['NO_AGENT_AVAILABLE' => 'deposit.no_agent_available', 'AGENT_ASSIGNED' => null, 'AWAITING_PAYMENT' => 'deposit.assigned', 'EXPIRED' => 'deposit.expired',
            'PAYMENT_SUBMITTED' => 'deposit.payment_submitted', 'PAYMENT_NOT_FOUND' => 'deposit.payment_not_found', 'PROVIDER_CREDIT_PENDING' => 'deposit.provider_credit_pending',
            'RECOVERY_PENDING' => 'deposit.recovery_pending', 'FAILED_PROVIDER' => 'deposit.failed', 'CONFIRMED' => 'deposit.confirmed'],
        'MANUAL_DEPOSIT' => ['HARD_HOLD_CREATED' => null, 'PROVIDER_CREDIT_PENDING' => 'manual_deposit.pending', 'RECOVERY_PENDING' => 'manual_deposit.recovery_pending',
            'FAILED_PROVIDER' => 'manual_deposit.failed', 'CONFIRMED' => 'manual_deposit.confirmed'],
        'WITHDRAWAL' => ['HOLD_PENDING' => 'withdrawal.hold_pending', 'PLAYER_BALANCE_HELD' => 'withdrawal.player_balance_held', 'HOLD_FAILED' => 'withdrawal.hold_failed',
            'AGENT_ASSIGNED' => 'withdrawal.assigned', 'PROCESSING' => 'withdrawal.processing', 'FROZEN_FOR_REVIEW' => 'withdrawal.frozen_for_review', 'PAYOUT_CLAIMED' => 'withdrawal.payout_claimed',
            'PROVIDER_CONFIRM_PENDING' => null, 'RECOVERY_PENDING' => 'withdrawal.recovery_pending', 'CONFIRMED' => 'withdrawal.confirmed', 'CANCEL_PENDING' => 'withdrawal.cancel_pending',
            'PROVIDER_RELEASE_PENDING' => null, 'CANCELLED' => 'withdrawal.cancelled', 'EXCEPTION_REVIEW' => 'withdrawal.exception_review_entered',
            'EXCEPTION_RESOLVED_CREDIT_AGENT' => 'withdrawal.exception_resolved', 'EXCEPTION_RESOLVED_UNPAID' => 'withdrawal.exception_resolved'],
        'FUNDING_REQUEST' => ['UNDER_REVIEW' => 'funding_request.under_review', 'APPROVED' => 'funding_request.approved', 'REJECTED' => 'funding_request.rejected',
            'EXECUTED' => 'funding_request.executed', 'WITHDRAWN' => 'funding_request.withdrawn'],
    ];

    /**
     * Move a locked row. $row is updated in place.
     *
     * @param  array<string, mixed>  $set  further columns
     * @param  array<string, mixed>  $payload  extra facts for the event
     */
    public static function move(string $kind, object $row, string $to, array $set = [], ?string $detail = null, array $payload = [], ?Actor $actor = null, ?string $event = null): void
    {
        $from = $row->status;
        if (! in_array($to, self::MOVES[$kind][$from] ?? [], true)) {
            throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $from, 'resource_version' => (int) $row->version]);
        }
        $table = self::TABLES[$kind];
        $values = T::encode($set) + ['status' => $to, 'updated_at' => DB::raw('now()')];
        if (in_array($to, self::TERMINAL[$kind], true)) {
            $values += ['finalized_at' => DB::raw('now()')];
        }
        if (T::q($table)->where('id', $row->id)->where('status', $from)->update($values) !== 1) {
            throw new DomainError('INVALID_STATE_TRANSITION');
        }
        foreach ((array) T::q($table)->where('id', $row->id)->first() as $column => $value) {
            $row->{$column} = $value;
        }
        if (isset($row->checkout_session_id)) {
            DB::afterCommit(static fn () => StatusMemory::changed((int) $row->checkout_session_id));
        }
        $version = isset($row->assignment_version) ? (int) $row->assignment_version : null;
        Trail::state($kind, (int) $row->id, $from, $to, $detail, $version, $actor);
        Trail::audit(strtolower($kind).'.'.strtolower($to), $table, (int) $row->id, ['status' => $from], ['status' => $to, 'reference' => $row->reference], $detail);
        $name = $event ?? self::EVENTS[$kind][$to];
        if ($name !== null) {
            Outbox::emit($name, $kind, (int) $row->id, $payload + ['reference' => $row->reference, 'actor_realm' => ($actor ?? Ctx::actor())->realm], (int) $row->version);
        }
    }

    public static function created(string $kind, object $row): void
    {
        Trail::state($kind, (int) $row->id, null, $row->status);
        Trail::audit(strtolower($kind).'.created', self::TABLES[$kind], (int) $row->id, null, ['status' => $row->status, 'reference' => $row->reference]);
    }
}
