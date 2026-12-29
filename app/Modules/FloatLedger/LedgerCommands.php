<?php

declare(strict_types=1);

namespace App\Modules\FloatLedger;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Lifecycle;
use App\Modules\Approvals\Approval;
use App\Modules\Approvals\Approvals;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Staff changes to an agent's balance (flows 17 to 22). Every decrease needs two people. An increase needs one,
 * unless the company set a threshold above which it needs two.
 */
final class LedgerCommands
{
    private const DEPOSIT_TABLES = ['DEPOSIT_DEBIT' => 'deposit_requests', 'MANUAL_DEPOSIT_DEBIT' => 'manual_deposits'];

    public const TYPES = [
        // type => [permission, sign]
        'ADMIN_TOPUP' => ['agents.topup_balance', 1],
        'ADMIN_DEDUCTION' => ['agents.deduct_balance', -1],
        'ADJUSTMENT_CREDIT' => ['ledger.adjust', 1],
        'ADJUSTMENT_DEBIT' => ['ledger.adjust', -1],
        'COMMISSION_CREDIT' => ['commission.post', 1],
    ];

    public function __construct(private FloatLedger $ledger, private Approvals $approvals, private Lifecycle $lifecycle) {}

    /**
     * The caller already checked the permission.
     *
     * @param  list<string>  $evidence
     * @return array{entry_id?: int, approval?: object}
     */
    public function change(string $type, int $agentId, Money $amount, string $operationReference, string $reason, ?string $bankRef = null, array $evidence = []): array
    {
        [$permission, $sign] = self::TYPES[$type];
        $agent = T::find('agents', $agentId);
        if (! $amount->isPositive()) {
            throw DomainError::validation(['amount' => 'POSITIVE']);
        }
        if (T::q('agent_float_ledger_entries')->where('operation_reference', $operationReference)->exists()) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'This operation was already recorded.');
        }
        $payload = ['type' => $type, 'agent_id' => $agentId, 'agent_ref' => $agent->public_ref, 'agent_name' => $agent->display_name, 'amount' => $amount->amount, 'currency' => $amount->currency,
            'operation_reference' => $operationReference, 'bank_ref' => $bankRef];
        if ($this->needsTwo($type, $amount)) {
            if ($sign < 0 && $this->ledger->summary($agentId)['available']->lt($amount)) {
                throw DomainError::because('INSUFFICIENT_AVAILABLE_FLOAT');
            }

            return ['approval' => $this->approvals->request('LEDGER_'.$type, $permission, 'agent_float', $agentId, $agent->public_ref, $payload, $reason, $evidence)];
        }

        return ['entry_id' => $this->post($payload, $reason, $evidence, null)];
    }

    /** @param array<string, mixed> $p */
    public function executeApproved(array $p, Approval $approval): void
    {
        $this->post($p, (string) $approval->row->reason, $approval->evidence(), $approval);
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array<array-key, mixed>  $evidence
     */
    private function post(array $p, string $reason, array $evidence, ?Approval $approval): int
    {
        return Tx::run(function () use ($p, $reason, $evidence, $approval): int {
            $approval?->consume();
            $account = $this->ledger->lock($p['agent_id']);
            $amount = Money::db($p['amount'], $p['currency']);
            if (self::TYPES[$p['type']][1] < 0) {
                $this->ledger->needAvailable($account, $amount);
                $amount = $amount->negate();
            }

            return $this->ledger->append($account, $p['type'], $amount, ['operation_reference' => $p['operation_reference'], 'reason' => $reason, 'bank_ref' => $p['bank_ref'], 'evidence_refs' => $evidence === [] ? null : $evidence]);
        });
    }

    public function needsTwo(string $type, Money $amount): bool
    {
        if (self::TYPES[$type][1] < 0) {
            return true;
        }
        $threshold = Settings::row()->dual_credit_threshold;

        return $threshold !== null && $amount->gt(Money::db($threshold, $amount->currency));
    }

    /**
     * Flow 21. Undo one entry completely. Undoing money an agent received takes money away, so it needs two people.
     *
     * @param  list<string>  $evidence
     * @return array{entry_id?: int, approval?: object}
     */
    public function reverse(int $entryId, string $operationReference, string $reason, array $evidence): array
    {
        $e = T::find('agent_float_ledger_entries', $entryId);
        $this->assertReversible($e);
        $agentId = (int) T::find('agent_float_accounts', (int) $e->float_account_id)->agent_id;
        $payload = ['entry_id' => $entryId, 'agent_id' => $agentId, 'amount' => $e->amount, 'entry_type' => $e->entry_type, 'operation_reference' => $operationReference];
        $credit = Money::db($e->amount)->isNegative();
        if (! $credit || $this->isReportedByProvider($e)) {
            return ['approval' => $this->approvals->request('LEDGER_REVERSAL', 'ledger.reverse', 'ledger_entry', $entryId, $e->transaction_reference ?? $e->operation_reference, $payload, $reason, $evidence)];
        }

        return ['entry_id' => $this->postReversal($payload, $reason, $evidence, null)];
    }

    /** @param array<string, mixed> $p */
    public function executeReversal(array $p, Approval $approval): void
    {
        $this->postReversal($p, (string) $approval->row->reason, $approval->evidence(), $approval);
    }

    /**
     * @param  array<string, mixed>  $p
     * @param  array<array-key, mixed>  $evidence
     */
    private function postReversal(array $p, string $reason, array $evidence, ?Approval $approval): int
    {
        return Tx::run(function () use ($p, $reason, $evidence, $approval): int {
            $e = T::find('agent_float_ledger_entries', $p['entry_id']);
            $table = self::DEPOSIT_TABLES[$e->entry_type] ?? '';
            $deposit = $this->isReportedByProvider($e) ? T::q($table)->where('reference', $e->transaction_reference)->lockForUpdate()->first() : null;
            $approval?->consume();
            $account = $this->ledger->lock($p['agent_id']);
            $this->assertReversible($e);
            $amount = Money::db($e->amount, trim($e->currency))->negate();
            if ($amount->isNegative()) {
                $this->ledger->needAvailable($account, $amount->abs());
            }
            $id = $this->ledger->append($account, 'REVERSAL', $amount, ['reversal_of' => $e->id, 'operation_reference' => $p['operation_reference'], 'reason' => $reason, 'evidence_refs' => $evidence === [] ? null : $evidence]);
            if ($deposit !== null) {
                T::q($table)->where('id', $deposit->id)->update(['provider_reversal_status' => 'RESOLVED_AGENT_RECREDITED']);
                T::q('fraud_flags')->where('id', $deposit->provider_reversal_case_id)->update(['status' => 'RESOLVED_CLEARED', 'resolution_note' => $reason, 'updated_at' => DB::raw('now()')]);
                $kind = $table === 'manual_deposits' ? 'MANUAL_DEPOSIT' : 'DEPOSIT';
                Outbox::emit(strtolower($kind).'.provider_reversal_resolved', $kind, (int) $deposit->id, ['reference' => $deposit->reference, 'outcome' => 'RESOLVED_AGENT_RECREDITED'], (int) $deposit->version + 1);
            }

            return $id;
        });
    }

    /**
     * Flow 22. The money is already gone, so the debt is written down, the agent stops, and every later credit pays the debt first.
     *
     * @param  list<string>  $evidence
     */
    public function owe(int $entryId, string $reason, array $evidence): object
    {
        return Tx::run(function () use ($entryId, $reason, $evidence): object {
            $e = T::find('agent_float_ledger_entries', $entryId);
            $account = $this->ledger->lock((int) T::find('agent_float_accounts', (int) $e->float_account_id)->agent_id);
            $agent = T::lock('agents', (int) $account->agent_id);
            $this->assertReversible($e);
            $amount = Money::db($e->amount, trim($e->currency));
            if (! $amount->isPositive()) {
                throw DomainError::validation(['ledger_entry_id' => 'NOT_A_CREDIT']);
            }
            if (! $this->ledger->available($account)->lt($amount)) {
                throw DomainError::because('INVALID_STATE_TRANSITION', 'The balance covers this; reverse it instead.');
            }
            $actor = Ctx::actor();
            $id = T::insert('pending_reversals', ['float_account_id' => $account->id, 'original_ledger_entry_id' => $e->id, 'amount' => $amount->amount, 'reason' => $reason, 'evidence_refs' => $evidence,
                'created_by_type' => $actor->realm === 'SYSTEM' ? 'SYSTEM' : $actor->auditType(), 'created_by' => $actor->id]);
            Trail::audit('pending_reversal.created', 'pending_reversals', $id, null, ['agent' => $agent->public_ref, 'amount' => $amount->amount], $reason);
            if ($agent->status !== 'RISK_FROZEN') {
                $this->lifecycle->set($agent, 'RISK_FROZEN', $reason, $actor->realm === 'SYSTEM' ? Actor::system() : null);
            }

            return T::find('pending_reversals', $id);
        });
    }

    private function assertReversible(object $e): void
    {
        if ($e->entry_type === 'REVERSAL' || T::q('agent_float_ledger_entries')->where('reversal_of', $e->id)->exists() || T::q('pending_reversals')->where('original_ledger_entry_id', $e->id)->exists()) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'This entry was already reversed.');
        }
    }

    private function isReportedByProvider(object $e): bool
    {
        $table = self::DEPOSIT_TABLES[$e->entry_type] ?? null;

        return $table !== null && T::q($table)->where('reference', $e->transaction_reference)->where('provider_reversal_status', 'REPORTED')->exists();
    }

    /** The betting site took a deposit back and the agent does not get the balance back (for example, because the agent was involved). */
    public function refuseRecredit(string $reference, string $reason): void
    {
        Tx::run(static function () use ($reference, $reason): void {
            [$table, $kind] = str_starts_with($reference, 'MD-') ? ['manual_deposits', 'MANUAL_DEPOSIT'] : ['deposit_requests', 'DEPOSIT'];
            $d = T::lock($table, (int) T::byRef($table, $reference)->id);
            if ($d->provider_reversal_status !== 'REPORTED') {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $d->provider_reversal_status]);
            }
            T::q($table)->where('id', $d->id)->update(['provider_reversal_status' => 'RESOLVED_NO_RECREDIT']);
            T::q('fraud_flags')->where('id', $d->provider_reversal_case_id)->update(['status' => 'RESOLVED_ACTIONED', 'resolution_note' => $reason, 'updated_at' => DB::raw('now()')]);
            Trail::audit('deposit.provider_reversal_resolved', $table, (int) $d->id, ['status' => 'REPORTED'], ['status' => 'RESOLVED_NO_RECREDIT'], $reason);
            Outbox::emit(strtolower($kind).'.provider_reversal_resolved', $kind, (int) $d->id, ['reference' => $reference, 'outcome' => 'RESOLVED_NO_RECREDIT'], (int) $d->version + 1);
        });
    }

    /**
     * Commission from a list. Each line is its own commit and can be sent again safely.
     *
     * @param  list<array{agent_ref: string, period: string, amount: string}>  $lines
     * @return list<array{agent_ref: string, period: string, result: string}>
     */
    public function commissionBatch(array $lines, string $reason): array
    {
        $out = [];
        $currency = Settings::currency();
        foreach ($lines as $line) {
            try {
                if (preg_match('/^[A-Za-z0-9._\-]{1,40}$/', $line['period']) !== 1) {
                    throw DomainError::validation(['period' => 'FORMAT']);
                }
                $agent = T::byRef('agents', $line['agent_ref'], 'public_ref');
                $r = $this->change('COMMISSION_CREDIT', (int) $agent->id, Money::parse($line['amount'], $currency), self::commissionReference($agent->public_ref, $line['period']), $reason);
                $result = isset($r['entry_id']) ? 'POSTED' : 'WAITING_FOR_APPROVAL';
            } catch (DomainError $e) {
                $result = $e->errorCode === 'INVALID_STATE_TRANSITION' ? 'ALREADY_POSTED' : $e->errorCode;
            }
            $out[] = ['agent_ref' => $line['agent_ref'], 'period' => $line['period'], 'result' => $result];
        }

        return $out;
    }

    public static function commissionReference(string $agentRef, string $period): string
    {
        return $agentRef.':'.$period;
    }
}
