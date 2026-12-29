<?php

declare(strict_types=1);

namespace App\Modules\Notify;

use App\Kernel\Events\Event;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\T;
use App\Modules\Fraud\Rules;
use Illuminate\Support\Facades\DB;

/** Every notification the system can send, with its words. No full account numbers and no player names. */
final class Messages
{
    /** type => [label, critical: the in-app copy cannot be switched off, sound on by default] */
    public const AGENT = [
        'deposit_paid' => ['A player says the payment was sent', true, true],
        'deposit_late' => ['A deposit is waiting too long for my answer', true, true],
        'withdrawal_assigned' => ['A new withdrawal was given to me', true, true],
        'withdrawal_removed' => ['A withdrawal was taken from me or cancelled', true, false],
        'withdrawal_late' => ['A withdrawal takes too long', true, true],
        'withdrawal_done' => ['A withdrawal I paid is confirmed', false, false],
        'balance_changed' => ['Staff changed my balance', true, false],
        'funding_decided' => ['My top-up or cash-out request was decided', true, false],
        'account_decided' => ['My payment account was approved or refused', true, false],
        'status_changed' => ['My account status changed', true, false],
        'payment_search' => ['A player says an old payment was sent', true, true],
    ];

    /** The only events that tell somebody something. Every event of agent() and staff() below must be here. */
    public const EVENTS = [
        'deposit.payment_submitted', 'deposit.sla_missed', 'withdrawal.assigned', 'withdrawal.redirected', 'withdrawal.sla_missed', 'withdrawal.cancelled',
        'withdrawal.frozen_for_review', 'withdrawal.confirmed', 'agent.float_changed', 'funding_request.executed', 'funding_request.rejected',
        'payment_account.changed', 'agent.status_changed', 'payment_search.opened', 'approval.requested', 'funding_request.submitted',
        'funding_request.sla_missed', 'withdrawal.exception_review_entered', 'deposit.provider_reversal_reported', 'manual_deposit.provider_reversal_reported',
        'payment_search.agent_says_no', 'fraud.signal_raised', 'deposit.no_agent_available', 'webhook.endpoint_disabled', 'ops.alert_raised',
        'emergency.changed',
    ];

    /** type => [label, permission a staff member needs to receive it, severity] */
    public const STAFF = [
        'approval_needed' => ['Something needs a second person', null, 'ACTION'],
        'funding_requested' => ['An agent asked for a top-up or cash-out', 'funding_requests.review', 'ACTION'],
        'funding_late' => ['A funding request is waiting too long', 'funding_requests.review', 'P2'],
        'account_waiting' => ['A payment account needs approval', 'agent_payment_accounts.approve', 'ACTION'],
        'withdrawal_frozen' => ['A withdrawal was frozen', 'withdrawals.resolve_frozen_paid', 'P2'],
        'withdrawal_exception' => ['An agent paid but the betting site refused', 'withdrawals.resolve_post_payout_exception', 'P1'],
        'payment_search' => ['A missing payment must be searched', 'deposits.resolve_on_behalf_pnf', 'ACTION'],
        'provider_reversal' => ['The betting site took a deposit back', 'ledger.reverse', 'P2'],
        'fraud_signal' => ['A fraud rule raised a signal', 'fraud.overview.view', 'ACTION'],
        'no_agent' => ['A player found no agent', 'routing.view', 'ACTION'],
        'webhook_disabled' => ['Webhooks to the betting site were switched off', 'integrations.webhooks.view', 'P1'],
        'system_alert' => ['A serious problem in the system', 'emergency.activate', 'P1'],
        'emergency' => ['An emergency stop was switched on or off', 'emergency.activate', 'P2'],
    ];

    /** @return array{type: string, title: string, body: string, link: string}|null */
    public static function agent(Event $e): ?array
    {
        $ref = (string) ($e->payload['reference'] ?? '');
        $make = static fn (string $type, string $title, string $body, string $link): array => compact('type', 'title', 'body', 'link');
        $amount = static fn (string $table, string $column): string => self::amount(T::find($table, $e->resourceId), $column);

        return match ($e->type) {
            'deposit.payment_submitted' => $make('deposit_paid', 'Check your account: '.$amount('deposit_requests', 'requested_amount'), "The player says the money for $ref was sent. Confirm only when it is in your account.", '/deposits/'.$ref),
            'deposit.sla_missed' => $make('deposit_late', "Please answer $ref", 'The player is waiting. Confirm the payment or report that it did not arrive.', '/deposits/'.$ref),
            'withdrawal.assigned', 'withdrawal.redirected' => $make('withdrawal_assigned', 'New withdrawal: '.$amount('withdrawal_requests', 'amount'), "Open $ref and start it, or report a problem.", '/withdrawals/'.$ref),
            'withdrawal.sla_missed' => $make('withdrawal_late', "$ref takes too long", 'Enter the payout reference, or report a problem if you have not paid.', '/withdrawals/'.$ref),
            'withdrawal.cancelled' => $make('withdrawal_removed', "$ref was cancelled", 'Do not send money for it.', '/withdrawals'),
            'withdrawal.frozen_for_review' => $make('withdrawal_removed', "$ref is being checked", 'Do not send money for it now. Support will contact you.', '/withdrawals/'.$ref),
            'withdrawal.confirmed' => $make('withdrawal_done', "$ref is confirmed", $amount('withdrawal_requests', 'amount').' was added to your balance.', '/withdrawals/'.$ref),
            'agent.float_changed' => in_array($e->payload['entry_type'] ?? '', ['ADMIN_TOPUP', 'ADMIN_DEDUCTION', 'COMMISSION_CREDIT', 'ADJUSTMENT_CREDIT', 'ADJUSTMENT_DEBIT', 'REVERSAL'], true)
                ? $make('balance_changed', 'Your balance changed', self::entry((int) $e->payload['ledger_entry_id']), '/balance') : null,
            'funding_request.executed' => $make('funding_decided', "$ref is done", $amount('float_funding_requests', 'amount').' was processed.', '/funding'),
            'funding_request.rejected' => $make('funding_decided', "$ref was refused", 'Open the request to read the reason.', '/funding'),
            'payment_account.changed' => isset($e->payload['decision']) ? $make('account_decided', $e->payload['decision'] === 'APPROVED' ? 'Payment account approved' : 'Payment account refused', 'Open your payment accounts for details.', '/accounts') : null,
            'agent.status_changed' => $make('status_changed', 'Your status is now '.strtolower(str_replace('_', ' ', (string) $e->payload['to'])), 'Ask your company if you have questions.', '/'),
            'payment_search.opened' => $make('payment_search', 'Please look again: '.self::amount(T::find('deposit_requests', (int) $e->payload['deposit_id']), 'requested_amount'), 'A player says this money was sent to you. Look in your account and answer.', '/searches'),
            default => null,
        };
    }

    /** @return array{type: string, title: string, body: string, link: string, permission: ?string}|null */
    public static function staff(Event $e): ?array
    {
        $ref = (string) ($e->payload['reference'] ?? '');
        $make = static fn (string $type, string $title, string $body, string $link, ?string $permission = null): array => ['type' => $type, 'title' => $title, 'body' => $body, 'link' => $link, 'permission' => $permission ?? self::STAFF[$type][1]];

        return match ($e->type) {
            'approval.requested' => $make('approval_needed', 'A second person is needed', 'Please check and decide: '.strtolower(str_replace('_', ' ', (string) $e->payload['action_type'])).'.', '/approvals', (string) $e->payload['permission']),
            'funding_request.submitted' => $make('funding_requested', "New request $ref", 'An agent asked for a '.(($e->payload['kind'] ?? '') === 'TOPUP' ? 'top-up' : 'cash-out').'.', '/funding'),
            'funding_request.sla_missed' => $make('funding_late', "$ref waits too long", 'Please review it.', '/funding'),
            'payment_account.changed' => ($e->payload['status'] ?? '') === 'WAITING' ? $make('account_waiting', 'Payment account to approve', 'An agent added or changed a payment account.', '/accounts') : null,
            'withdrawal.frozen_for_review' => $make('withdrawal_frozen', "$ref is frozen", 'Two people must decide what happened.', '/withdrawals/'.$ref),
            'withdrawal.exception_review_entered' => $make('withdrawal_exception', "$ref needs a decision", 'The agent says it was paid, but the betting site refused to finish it.', '/withdrawals/'.$ref),
            'deposit.provider_reversal_reported', 'manual_deposit.provider_reversal_reported' => $make('provider_reversal', "$ref was taken back", 'The betting site removed this deposit from the player. Please decide.', ($e->resourceType === 'DEPOSIT' ? '/deposits/' : '/manual-deposits/').$ref),
            'payment_search.opened' => $make('payment_search', "New search $ref", 'A player says a payment was sent, but it was not found. The agent looks first.', '/payment-searches'),
            'payment_search.agent_says_no' => $make('payment_search', "$ref: the agent did not find it", 'Please check the receipt and decide.', '/payment-searches'),
            'fraud.signal_raised' => in_array($e->payload['severity'] ?? '', ['HIGH', 'CRITICAL'], true) ? $make('fraud_signal', 'New fraud signal', (string) (Rules::ALL[$e->payload['rule']]['title'] ?? $e->payload['rule']), '/fraud') : null,
            'deposit.no_agent_available' => $make('no_agent', 'A player found no agent', "Nobody could take $ref. Check who is online and their balances.", '/deposits/'.$ref),
            'webhook.endpoint_disabled' => $make('webhook_disabled', 'Webhooks were switched off', 'The betting site did not answer for too long.', '/integration'),
            'ops.alert_raised' => in_array($e->payload['severity'] ?? '', ['P1', 'P2'], true) ? $make('system_alert', 'Problem: '.(string) DB::table('ops_alerts')->where('id', $e->resourceId)->value('title'), 'Open the health page.', '/health') : null,
            'emergency.changed' => $make('emergency', $e->payload['status'] === 'ACTIVE' ? 'Emergency stop is on' : 'Emergency stop is off', 'See what is stopped on the emergency page.', '/emergency'),
            default => null,
        };
    }

    private static function amount(object $row, string $column): string
    {
        return Money::db($row->{$column}, trim($row->currency))->display();
    }

    private static function entry(int $id): string
    {
        $e = T::find('agent_float_ledger_entries', $id);
        $m = Money::db($e->amount, trim($e->currency));

        return ($m->isNegative() ? 'Taken out: ' : 'Added: ').$m->abs()->display().'. New balance: '.Money::db($e->balance_after, trim($e->currency))->display().'.';
    }
}
