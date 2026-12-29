<?php

declare(strict_types=1);

namespace App\Modules\Deposits;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Machine;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Capability;
use App\Modules\Approvals\Approval;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Emergency\EmergencyGate;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\Limits\Limits;
use App\Modules\Providers\AppliesProviderResult;
use App\Modules\Providers\Executor;
use App\Modules\Providers\Integrations;
use App\Modules\Providers\Journal;
use App\Modules\Providers\ProviderResult;
use App\Modules\Registry\ExternalRefs;
use App\Modules\Routing\Routing;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/** Player deposits, flows 1 to 4 and 6. A deposit belongs to one agent from assignment to the end; it is never passed on. */
final class Deposits implements AppliesProviderResult
{
    public function __construct(private FloatLedger $ledger, private Routing $routing, private ExternalRefs $refs, private EmergencyGate $emergency, private Integrations $integrations) {}

    /** The player asked for a deposit in a checkout session. Creates it and looks for an agent at once. */
    public function create(object $session, Money $amount, object $method): object
    {
        $this->integrations->assertOpen($this->integrations->get((int) $session->integration_id), 'DEPOSIT');
        $deposit = Tx::run(function () use ($session, $amount, $method): object {
            $day = Settings::capDay();
            Limits::assertPlayer('DEPOSIT', (int) $session->player_ref_id, $day);
            Methods::assertUsable($method, 'DEPOSIT');
            Limits::assertBounds('DEPOSIT', $method, $amount);
            $this->emergency->assertOpen('DEPOSIT', (int) $method->id, (int) $session->integration_id, $amount);
            CheckoutSessions::consume($session);
            $id = T::insert('deposit_requests', ['reference' => Ref::make('DP'), 'player_ref_id' => $session->player_ref_id, 'integration_id' => $session->integration_id,
                'checkout_session_id' => $session->id, 'payment_method_id' => $method->id, 'requested_amount' => $amount->amount, 'currency' => $amount->currency, 'cap_day' => $day]);
            $row = T::find('deposit_requests', $id);
            Machine::created('DEPOSIT', $row);

            return $row;
        });
        $this->route((int) $deposit->id);

        return T::find('deposit_requests', (int) $deposit->id);
    }

    /** Flow 1. Tries candidates one by one; each try is its own short transaction. */
    public function route(int $id): void
    {
        $d = T::find('deposit_requests', $id);
        if ($d->status !== 'CREATED') {
            return;
        }
        foreach ($this->routing->candidates('DEPOSIT', (int) $d->payment_method_id, $d->reference) as $agentId) {
            if (Tx::run(fn (): bool => $this->assign($id, $agentId))) {
                return;
            }
        }
        Tx::run(function () use ($id): void {
            $d = T::lock('deposit_requests', $id);
            if ($d->status === 'CREATED') {
                Machine::move('DEPOSIT', $d, 'NO_AGENT_AVAILABLE', ['failure_code' => 'NO_AGENT_AVAILABLE'], null, [], Actor::system());
                $this->tell($d);
            }
        });
    }

    /** @return bool true when the search is over (assigned now, or already handled) */
    private function assign(int $id, int $agentId): bool
    {
        $d = T::lock('deposit_requests', $id);
        if ($d->status !== 'CREATED') {
            return true;
        }
        $account = $this->ledger->lock($agentId);
        $agent = T::find('agents', $agentId);
        $amount = Money::db($d->requested_amount, trim($d->currency));
        $pay = T::q('agent_payment_accounts')->where(['agent_id' => $agentId, 'payment_method_id' => $d->payment_method_id, 'status' => 'ACTIVE'])->first();
        $day = Settings::capDay();
        if ($pay === null || ! $this->routing->stillEligible($agent, 'DEPOSIT', (int) $d->payment_method_id)
            || Limits::agentRefusal('DEPOSIT', $agentId, (int) $d->payment_method_id, $amount, $day) !== null
            || $this->ledger->available($account)->lt($amount)) {
            return false;
        }
        $v = T::find('agent_payment_account_versions', (int) $pay->current_version_id);
        $snapshot = T::insert('deposit_payment_account_snapshots', ['deposit_id' => $id, 'payment_method_id' => $d->payment_method_id, 'account_id' => $pay->id, 'account_version_id' => $v->id,
            'account_holder' => $v->account_holder, 'account_number_masked' => $v->account_number_masked, 'pii_vault_id' => $v->pii_vault_id, 'amount_displayed' => $amount->amount]);
        $parent = T::q('agent_hierarchy_current')->where('agent_id', $agentId)->value('parent_agent_id');
        T::put('deposit_assignments', ['deposit_id' => $id, 'agent_id' => $agentId, 'account_snapshot_id' => $snapshot, 'effective_parent_agent_id' => $parent, 'cap_day' => $day]);
        $this->ledger->expose($account, $id, $amount);
        $system = Actor::system();
        Machine::move('DEPOSIT', $d, 'AGENT_ASSIGNED', [], null, [], $system);
        $seconds = (int) Settings::row()->deposit_expiry_seconds;
        Machine::move('DEPOSIT', $d, 'AWAITING_PAYMENT', ['expiry_at' => DB::raw("now() + interval '$seconds seconds'")], null, ['agent_id' => $agentId], $system);

        return true;
    }

    /** The player says "I have paid" and gives the bank's reference, a picture of the payment, or both, as the company wants it. */
    public function submitPayment(object $session, ?string $externalRef, ?int $proofFileId): object
    {
        $s = Settings::row();
        $externalRef = trim((string) $externalRef) === '' ? null : trim((string) $externalRef);
        if ($externalRef === null && $s->deposit_code_required) {
            throw DomainError::validation(['reference' => 'REQUIRED']);
        }
        if ($proofFileId === null && $s->deposit_picture_required) {
            throw DomainError::validation(['proof_upload_id' => 'REQUIRED']);
        }
        $id = (int) (T::q('deposit_requests')->where('checkout_session_id', $session->id)->value('id') ?? throw DomainError::notFound());
        try {
            return Tx::run(function () use ($id, $externalRef, $proofFileId): object {
                $d = T::lock('deposit_requests', $id);
                if ($d->status !== 'AWAITING_PAYMENT') {
                    throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $d->status]);
                }
                $ref = $externalRef === null ? null : $this->refs->claim((int) $d->payment_method_id, $externalRef, 'DEPOSIT_SUBMISSION', $id);
                T::put('deposit_payment_submissions', ['deposit_id' => $id, 'external_ref_id' => $ref, 'external_ref_submitted' => $externalRef, 'proof_file_id' => $proofFileId]);
                Machine::move('DEPOSIT', $d, 'PAYMENT_SUBMITTED', ['submitted_at' => DB::raw('now()')], null, ['agent_id' => $this->agentOf($id)]);

                return $d;
            });
        } catch (DomainError $e) {
            $this->reportDuplicate($e, 'DEPOSIT', $id);
            throw $e;
        }
    }

    /**
     * Flows 2, 3 and 4. $amount null = exactly what was requested. $bankRef is needed only when the player sent a picture and no
     * number: whoever confirms reads it from the picture, so one payment still counts once.
     */
    public function confirm(string $reference, ?Money $amount, ?int $byAgentId, ?Approval $approval = null, bool $staff = false, ?string $bankRef = null): object
    {
        $id = (int) T::byRef('deposit_requests', $reference)->id;
        try {
            return $this->doConfirm($id, $amount, $byAgentId, $approval, $staff, $bankRef);
        } catch (DomainError $e) {
            $this->reportDuplicate($e, 'DEPOSIT', $id);
            throw $e;
        }
    }

    private function doConfirm(int $id, ?Money $amount, ?int $byAgentId, ?Approval $approval, bool $staff, ?string $bankRef): object
    {
        return Tx::run(function () use ($id, $amount, $byAgentId, $approval, $staff, $bankRef): object {
            if ($staff) {
                Tx::advisory(Ctx::tenant().':on-behalf'); // the daily amount counts for the whole company
            }
            $d = T::lock('deposit_requests', $id);
            $agentId = $this->agentOf($id);
            if (! $staff && $byAgentId !== $agentId) {
                throw DomainError::notFound();
            }
            if ($d->status !== 'PAYMENT_SUBMITTED') {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $d->status, 'resource_version' => (int) $d->version]);
            }
            if (! $staff) {
                Capability::need($agentId, 'resolve_deposit');
            }
            $typed = $this->submissionRef($id) === null ? $this->typedRef($d, $bankRef) : [];
            $approval?->consume();
            $requested = Money::db($d->requested_amount, trim($d->currency));
            $confirmed = $amount ?? $requested;
            if (! $confirmed->isPositive()) {
                throw DomainError::validation(['confirmed_amount' => 'POSITIVE']);
            }
            if ($staff) {
                $this->assertOnBehalfCaps($confirmed);
            }
            $account = $this->ledger->lock($agentId);
            if ($confirmed->gt($requested)) {
                $this->assertUpward($d, $agentId, $requested, $confirmed);
            }
            $this->ledger->convertExposure($account, $id, $confirmed);
            $type = match ($confirmed->cmp($requested)) {
                0 => 'NONE', -1 => 'DOWNWARD', default => 'UPWARD'
            };
            T::put('deposit_customization_metadata', ['deposit_id' => $id, 'customization_type' => $type, 'requested_amount' => $requested->amount, 'confirmed_amount' => $confirmed->amount,
                'difference' => $confirmed->minus($requested)->amount, 'difference_pct' => $confirmed->minus($requested)->percentOf($requested)]);
            Journal::intend((int) $d->integration_id, $d->reference, 'creditPlayer', '', Executor::amountRequest(T::find('player_refs', (int) $d->player_ref_id), $confirmed));
            Machine::move('DEPOSIT', $d, 'PROVIDER_CREDIT_PENDING', ['customization_type' => $type, 'resolved_on_behalf' => $staff] + $typed, $staff ? 'confirmed on behalf of the agent' : null, ['agent_id' => $agentId, 'on_behalf' => $staff]);

            return $d;
        });
    }

    /** Flow 6. Nothing is paid and nothing is charged; the reserved money is free again. */
    public function paymentNotFound(string $reference, ?int $byAgentId, ?string $note, bool $staff = false): object
    {
        $id = (int) T::byRef('deposit_requests', $reference)->id;

        return Tx::run(function () use ($id, $byAgentId, $note, $staff): object {
            $d = T::lock('deposit_requests', $id);
            $agentId = $this->agentOf($id);
            if (! $staff && $byAgentId !== $agentId) {
                throw DomainError::notFound();
            }
            if (! $staff) {
                Capability::need($agentId, 'resolve_deposit');
            }
            Machine::move('DEPOSIT', $d, 'PAYMENT_NOT_FOUND', ['resolved_on_behalf' => $staff], $note, ['agent_id' => $agentId, 'on_behalf' => $staff]);
            $this->ledger->releaseExposure($id);
            $this->refs->settle($this->submissionRef($id), 'TERMINAL_FAILED');
            $this->tell($d);

            return $d;
        });
    }

    /** The payment window closed. Races with "I have paid"; the row lock lets exactly one win. */
    public function expire(int $id, string $detail = 'payment window ended', bool $early = false): bool
    {
        return Tx::run(function () use ($id, $detail, $early): bool {
            $d = T::lock('deposit_requests', $id);
            if ($d->status !== 'AWAITING_PAYMENT' || (! $early && ! DB::selectOne('SELECT ?::timestamptz <= now() AS due', [$d->expiry_at])->due)) {
                return false;
            }
            Machine::move('DEPOSIT', $d, 'EXPIRED', [], $detail, ['agent_id' => $this->agentOf($id)], Actor::system());
            $this->ledger->releaseExposure($id);
            $this->tell($d);

            return true;
        });
    }

    public function dispatched(object $op): void {}

    /** Finality: the wallet credited the player (or definitely did not). */
    public function applied(object $op, ProviderResult $r): void
    {
        $d = T::q('deposit_requests')->where('reference', $op->transaction_ref)->lockForUpdate()->first();
        if (! in_array($d->status, ['PROVIDER_CREDIT_PENDING', 'RECOVERY_PENDING'], true)) {
            return;
        }
        $agentId = $this->agentOf((int) $d->id);
        $account = $this->ledger->lock($agentId);
        $hold = $this->ledger->lockHold('DEPOSIT', (int) $d->id);
        $system = Actor::system();
        if ($r->kind === 'SUCCESS') {
            $this->ledger->convertHold($account, $hold, 'DEPOSIT_DEBIT', $d->reference, (int) $op->id);
            Machine::move('DEPOSIT', $d, 'CONFIRMED', ['confirmed_amount' => $hold->amount, 'provider_finality_ref' => $r->ref], null, ['agent_id' => $agentId], $system);
            $this->refs->settle($this->submissionRef((int) $d->id), 'SUCCESSFUL');
        } elseif ($r->kind === 'FAILED') {
            $this->ledger->releaseHold($hold);
            Machine::move('DEPOSIT', $d, 'FAILED_PROVIDER', ['failure_code' => $r->code], $r->code, ['agent_id' => $agentId], $system);
            $this->refs->settle($this->submissionRef((int) $d->id), 'TERMINAL_FAILED');
        } elseif ($d->status === 'PROVIDER_CREDIT_PENDING') {
            Machine::move('DEPOSIT', $d, 'RECOVERY_PENDING', [], $r->code, ['agent_id' => $agentId], $system);
        }
    }

    public function agentOf(int $depositId): int
    {
        return (int) (T::q('deposit_assignments')->where('deposit_id', $depositId)->value('agent_id') ?? throw new DomainError('INVALID_STATE_TRANSITION'));
    }

    /** After a refused duplicate the reserving transaction is gone, so the fraud signal gets its own. */
    public function reportDuplicate(DomainError $e, string $kind, int $id): void
    {
        if ($e->errorCode === 'EXTERNAL_REFERENCE_ALREADY_USED') {
            Tx::run(static fn () => Outbox::emit('registry.duplicate_rejected', $kind, $id));
        }
    }

    /** Re-notify the agent and tell staff when a submitted payment waits too long. */
    public function alertSlaBreach(int $id): void
    {
        Tx::run(function () use ($id): void {
            $d = T::lock('deposit_requests', $id);
            if ($d->status !== 'PAYMENT_SUBMITTED' || $d->sla_alerted_at !== null) {
                return;
            }
            T::q('deposit_requests')->where('id', $id)->update(['sla_alerted_at' => DB::raw('now()')]);
            Trail::audit('deposit.sla_missed', 'deposit_requests', $id, null, ['reference' => $d->reference]);
            Outbox::emit('deposit.sla_missed', 'DEPOSIT', $id, ['reference' => $d->reference, 'agent_id' => $this->agentOf($id)], (int) $d->version + 1);
        });
    }

    /** Tells the betting site that no money came, when it wants to be told. */
    private function tell(object $d): void
    {
        $this->integrations->report((int) $d->integration_id, $d->reference, (int) $d->player_ref_id, $d->requested_amount, trim($d->currency));
    }

    /** @return array{typed_ref: string, typed_ref_id: int} */
    private function typedRef(object $d, ?string $bankRef): array
    {
        $bankRef = trim((string) $bankRef);
        if ($bankRef === '') {
            throw DomainError::validation(['bank_reference' => 'REQUIRED']);
        }

        return ['typed_ref' => mb_substr($bankRef, 0, 100), 'typed_ref_id' => $this->refs->claim((int) $d->payment_method_id, $bankRef, 'DEPOSIT_SUBMISSION', (int) $d->id)];
    }

    private function submissionRef(int $depositId): ?int
    {
        $v = T::q('deposit_payment_submissions')->where('deposit_id', $depositId)->value('external_ref_id') ?? T::find('deposit_requests', $depositId)->typed_ref_id;

        return $v === null ? null : (int) $v;
    }

    private function assertUpward(object $d, int $agentId, Money $requested, Money $confirmed): void
    {
        $extra = $confirmed->minus($requested);
        $max = Limits::value('deposit_max', $agentId, (int) $d->payment_method_id);
        if ($max !== null && $confirmed->gt(Money::db((string) $max, $confirmed->currency))) {
            throw Limits::exceeded('deposit_max', (string) $max);
        }
        $pct = Settings::row()->upward_customization_max_pct;
        if ($pct !== null && BigDecimal::of($extra->percentOf($requested))->isGreaterThan((string) $pct)) {
            throw Limits::exceeded('upward_customization_max_pct', (string) $pct);
        }
        $daily = Limits::value('deposit_daily_amount', $agentId, (int) $d->payment_method_id);
        $day = (string) T::q('deposit_assignments')->where('deposit_id', $d->id)->value('cap_day');
        if ($daily !== null && Limits::used('DEPOSIT', $agentId, $day, $confirmed->currency)->plus($extra)->gt(Money::db((string) $daily, $confirmed->currency))) {
            throw Limits::capped('deposit_daily_amount', (string) $daily);
        }
    }

    /** Blocked completely until the company sets a cap (owner decision 8). */
    private function assertOnBehalfCaps(Money $amount): void
    {
        $s = Settings::row();
        if ($s->on_behalf_max === null) {
            throw DomainError::because('LIMIT_EXCEEDED', 'Set a limit for confirming on behalf of agents first.', ['limit_key' => 'on_behalf_max', 'bound' => '0.00']);
        }
        if ($amount->gt(Money::db($s->on_behalf_max, $amount->currency))) {
            throw Limits::exceeded('on_behalf_max', $s->on_behalf_max);
        }
        if ($s->on_behalf_daily_amount !== null) {
            $today = DB::selectOne("SELECT coalesce(sum(m.confirmed_amount), 0) AS total FROM transaction_state_events e JOIN deposit_customization_metadata m ON m.deposit_id = e.resource_id AND m.tenant_id = e.tenant_id
                WHERE e.tenant_id = ? AND e.resource_type = 'DEPOSIT' AND e.to_status = 'PROVIDER_CREDIT_PENDING' AND e.cause = 'STAFF'
                  AND (e.occurred_at AT TIME ZONE (SELECT timezone FROM tenants WHERE id = e.tenant_id))::date = ?", [Ctx::tenant(), Settings::capDay()])->total;
            if (Money::db($today, $amount->currency)->plus($amount)->gt(Money::db($s->on_behalf_daily_amount, $amount->currency))) {
                throw Limits::capped('on_behalf_daily_amount', $s->on_behalf_daily_amount);
            }
        }
    }
}
