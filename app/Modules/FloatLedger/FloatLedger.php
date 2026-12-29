<?php

declare(strict_types=1);

namespace App\Modules\FloatLedger;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Tenancy\Settings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** The only code that writes ledger entries, exposures and holds. */
final class FloatLedger
{
    /** Lock position 2: the agent's account. Everything about one agent's money queues here. */
    public function lock(int $agentId): object
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('The account lock needs a transaction.');
        }
        $currency = Settings::currency();
        $row = T::q('agent_float_accounts')->where(['agent_id' => $agentId, 'currency' => $currency])->lockForUpdate()->first();
        if ($row === null) {
            DB::insert('INSERT INTO agent_float_accounts (tenant_id, agent_id, currency) VALUES (?,?,?) ON CONFLICT ON CONSTRAINT ux_float_account DO NOTHING', [Ctx::tenant(), $agentId, $currency]);
            $row = T::q('agent_float_accounts')->where(['agent_id' => $agentId, 'currency' => $currency])->lockForUpdate()->first();
        }

        return $row;
    }

    /** What the agent can really use: balance minus money reserved for assigned deposits minus money locked for confirmations. */
    public function available(object $account): Money
    {
        $r = DB::selectOne("SELECT (SELECT ledger_balance FROM agent_float_accounts WHERE id = ?)
              - (SELECT coalesce(sum(amount), 0) FROM routing_exposures WHERE float_account_id = ? AND status = 'ACTIVE')
              - (SELECT coalesce(sum(amount), 0) FROM float_holds WHERE float_account_id = ? AND status = 'ACTIVE') AS a", [$account->id, $account->id, $account->id]);

        return Money::db($r->a, trim($account->currency));
    }

    /** @return array{ledger_balance: Money, reserved: Money, locked: Money, available: Money, version: int} */
    public function summary(int $agentId): array
    {
        $currency = Settings::currency();
        $r = DB::selectOne("SELECT a.ledger_balance, a.version,
              (SELECT coalesce(sum(amount), 0) FROM routing_exposures WHERE float_account_id = a.id AND status = 'ACTIVE') AS reserved,
              (SELECT coalesce(sum(amount), 0) FROM float_holds WHERE float_account_id = a.id AND status = 'ACTIVE') AS locked
            FROM agent_float_accounts a WHERE a.tenant_id = ? AND a.agent_id = ? AND a.currency = ?", [Ctx::tenant(), $agentId, $currency]);
        $m = static fn (?string $v): Money => Money::db($v, $currency);
        $balance = $m($r?->ledger_balance);
        $reserved = $m($r?->reserved);
        $locked = $m($r?->locked);

        return ['ledger_balance' => $balance, 'reserved' => $reserved, 'locked' => $locked, 'available' => $balance->minus($reserved)->minus($locked), 'version' => (int) ($r->version ?? 0)];
    }

    /** @return array<string, mixed> */
    public function wire(int $agentId): array
    {
        $s = $this->summary($agentId);

        return ['ledger_balance' => $s['ledger_balance']->wire(), 'reserved' => $s['reserved']->wire(), 'locked' => $s['locked']->wire(), 'available' => $s['available']->wire(), 'resource_version' => $s['version']];
    }

    public function needAvailable(object $account, Money $amount): void
    {
        $available = $this->available($account);
        if ($available->lt($amount)) {
            throw DomainError::because('INSUFFICIENT_AVAILABLE_FLOAT', null, ['available' => $available->wire()]);
        }
    }

    /**
     * Append one entry. The caller holds the account lock ($account came from lock()).
     *
     * @param  array{transaction_reference?: ?string, operation_reference?: ?string, provider_operation_id?: ?int, reversal_of?: ?int, reason?: ?string, bank_ref?: ?string, evidence_refs?: ?array<array-key, mixed>}  $links
     */
    public function append(object $account, string $type, Money $signed, array $links = [], ?Actor $actor = null): int
    {
        $actor ??= Ctx::actor();
        if (! in_array($actor->realm, ['AGENT', 'TENANT', 'SAAS'], true)) {
            $actor = Actor::system();
        }
        $after = Money::db($account->ledger_balance, $signed->currency)->plus($signed);
        if ($after->isNegative()) {
            throw DomainError::because('INSUFFICIENT_AVAILABLE_FLOAT');
        }
        try {
            // A savepoint, so a repeated staff command can be answered instead of poisoning the transaction.
            $id = DB::transaction(static fn (): int => T::insert('agent_float_ledger_entries', $links + [
                'float_account_id' => $account->id, 'sequence' => $account->last_sequence + 1, 'entry_type' => $type,
                'amount' => $signed->amount, 'balance_after' => $after->amount, 'currency' => $signed->currency,
                'actor_type' => $actor->auditType(), 'actor_id' => $actor->id, 'correlation_id' => Ctx::correlation(),
            ]));
        } catch (UniqueConstraintViolationException $e) {
            throw str_contains($e->getMessage(), 'ux_ledger_operation_ref')
                ? DomainError::because('INVALID_STATE_TRANSITION', 'This operation was already recorded.')
                : $e;
        }
        DB::table('agent_float_accounts')->where('id', $account->id)->update([
            'ledger_balance' => $after->amount, 'last_sequence' => $account->last_sequence + 1, 'version' => DB::raw('version + 1'), 'updated_at' => DB::raw('now()'),
        ]);
        $account->ledger_balance = $after->amount;
        $account->last_sequence++;
        Trail::audit('ledger.'.strtolower($type), 'agent_float_ledger_entries', $id, null,
            ['agent_id' => (int) $account->agent_id, 'amount' => $signed->amount, 'balance_after' => $after->amount, 'reference' => $links['transaction_reference'] ?? $links['operation_reference'] ?? null], $links['reason'] ?? null);
        Outbox::emit('agent.float_changed', 'AGENT', (int) $account->agent_id, ['entry_type' => $type, 'ledger_entry_id' => $id], (int) $account->version + 1);
        if ($signed->isPositive()) {
            $this->settleObligations($account);
        }

        return $id;
    }

    /** Flow 23: after every credit, pay the oldest obligations first, each in full, and stop at the first that does not fit. */
    private function settleObligations(object $account): void
    {
        if (T::q('agents')->where('id', $account->agent_id)->value('status') !== 'RISK_FROZEN') {
            return;
        }
        $due = T::q('pending_reversals')->where('float_account_id', $account->id)->where('status', 'OUTSTANDING')->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($due as $o) {
            $amount = Money::db($o->amount, trim($account->currency));
            if ($this->available($account)->lt($amount)) {
                break;
            }
            $entry = $this->append($account, 'REVERSAL', $amount->negate(), ['reversal_of' => (int) $o->original_ledger_entry_id, 'reason' => $o->reason], Actor::system());
            T::q('pending_reversals')->where('id', $o->id)->update(['status' => 'POSTED', 'posted_reversal_entry_id' => $entry, 'posted_at' => DB::raw('now()')]);
            Outbox::emit('pending_reversal.posted', 'AGENT', (int) $account->agent_id, ['pending_reversal_id' => (int) $o->id]);
        }
    }

    // ----- exposures and holds -----------------------------------------------------------------------------------

    public function expose(object $account, int $depositId, Money $amount): void
    {
        $this->needAvailable($account, $amount);
        T::put('routing_exposures', ['float_account_id' => $account->id, 'deposit_id' => $depositId, 'amount' => $amount->amount]);
    }

    public function releaseExposure(int $depositId): void
    {
        T::q('routing_exposures')->where('deposit_id', $depositId)->where('status', 'ACTIVE')
            ->update(['status' => 'RELEASED', 'released_amount' => DB::raw('amount'), 'resolved_at' => DB::raw('now()')]);
    }

    /** Exposure R becomes a hold C. A larger C needs the difference to be available now. */
    public function convertExposure(object $account, int $depositId, Money $confirmed): void
    {
        $exposure = T::q('routing_exposures')->where('deposit_id', $depositId)->lockForUpdate()->first();
        if ($exposure === null || $exposure->status !== 'ACTIVE') {
            throw new DomainError('INVALID_STATE_TRANSITION');
        }
        $requested = Money::db($exposure->amount, $confirmed->currency);
        if ($confirmed->gt($requested)) {
            $this->needAvailable($account, $confirmed->minus($requested));
        }
        $down = $confirmed->lt($requested);
        T::q('routing_exposures')->where('id', $exposure->id)->update(['status' => $down ? 'PARTIALLY_CONVERTED' : 'CONVERTED_TO_HOLD',
            'released_amount' => $down ? $requested->minus($confirmed)->amount : '0', 'resolved_at' => DB::raw('now()')]);
        T::put('float_holds', ['float_account_id' => $account->id, 'source_type' => 'DEPOSIT', 'source_id' => $depositId, 'amount' => $confirmed->amount]);
    }

    public function holdForManual(object $account, int $manualId, Money $amount): void
    {
        $this->needAvailable($account, $amount);
        T::put('float_holds', ['float_account_id' => $account->id, 'source_type' => 'MANUAL_DEPOSIT', 'source_id' => $manualId, 'amount' => $amount->amount]);
    }

    public function lockHold(string $source, int $sourceId): object
    {
        return T::q('float_holds')->where(['source_type' => $source, 'source_id' => $sourceId])->lockForUpdate()->first()
            ?? throw new \LogicException('A money-holding request has no hold.');
    }

    /** The hold turns into exactly one ledger debit. */
    public function convertHold(object $account, object $hold, string $entryType, string $reference, int $providerOperationId): int
    {
        if ($hold->status !== 'ACTIVE') {
            throw new \LogicException('The hold was already used.');
        }
        // The hold stops counting in the same statement group that posts its debit.
        $entry = $this->append($account, $entryType, Money::db($hold->amount, trim($account->currency))->negate(),
            ['transaction_reference' => $reference, 'provider_operation_id' => $providerOperationId], Actor::system());
        T::q('float_holds')->where('id', $hold->id)->update(['status' => 'CONVERTED', 'converted_ledger_entry_id' => $entry, 'resolved_at' => DB::raw('now()')]);

        return $entry;
    }

    public function releaseHold(object $hold): void
    {
        T::q('float_holds')->where('id', $hold->id)->where('status', 'ACTIVE')->update(['status' => 'RELEASED', 'resolved_at' => DB::raw('now()')]);
    }

    /** @return array<string, mixed> */
    public static function entryWire(object $e, bool $staff): array
    {
        $currency = trim($e->currency);
        $row = [
            'id' => (int) $e->id, 'sequence' => (int) $e->sequence, 'type' => $e->entry_type,
            'amount' => Money::db($e->amount, $currency)->wire(), 'balance_after' => Money::db($e->balance_after, $currency)->wire(),
            'reference' => $e->transaction_reference, 'origin' => in_array($e->actor_type, ['TENANT_USER', 'SAAS_USER'], true) ? 'STAFF' : 'SYSTEM',
            'created_at' => Ref::iso($e->created_at),
        ];
        if ($staff) {
            $row += ['operation_reference' => $e->operation_reference, 'actor_type' => $e->actor_type, 'actor_id' => $e->actor_id === null ? null : (int) $e->actor_id,
                'reason' => $e->reason, 'bank_ref' => $e->bank_ref, 'evidence_refs' => T::json($e->evidence_refs), 'reversal_of' => $e->reversal_of === null ? null : (int) $e->reversal_of,
                'correlation_id' => $e->correlation_id];
        }

        return $row;
    }
}
