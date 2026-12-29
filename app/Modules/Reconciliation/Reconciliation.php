<?php

declare(strict_types=1);

namespace App\Modules\Reconciliation;

use App\Kernel\Events\Alerts;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Reports\FloatControl;
use App\Modules\Statements\Statements;
use Illuminate\Support\Facades\DB;

/**
 * Checks that the books agree with themselves, with its own queries. It only reports: nothing here ever repairs money.
 * Each query returns rows that must not exist: tenant_id, item, and anything useful as evidence.
 */
final class Reconciliation
{
    /** suite => [how often, [[class, summary, sql]...]] */
    public const SUITES = [
        'ledger' => ['quarter', [
            ['M1', 'An agent balance is not the sum of its entries', 'SELECT a.tenant_id, a.id AS item, a.ledger_balance, x.total, a.last_sequence, x.seq, x.n FROM agent_float_accounts a JOIN LATERAL
                (SELECT coalesce(sum(amount), 0) AS total, coalesce(max(sequence), 0) AS seq, count(*) AS n FROM agent_float_ledger_entries WHERE float_account_id = a.id) x ON TRUE WHERE a.ledger_balance <> x.total OR a.last_sequence <> x.seq OR x.seq <> x.n'],
            ['M1', 'A balance_after does not follow from the entry before', 'SELECT * FROM (SELECT tenant_id, id AS item, amount, balance_after, coalesce(lag(balance_after) OVER (PARTITION BY float_account_id ORDER BY sequence), 0) AS before
                FROM agent_float_ledger_entries) x WHERE balance_after <> before + amount'],
            ['M1', 'More is reserved and locked than the balance holds', "SELECT a.tenant_id, a.id AS item, a.ledger_balance FROM agent_float_accounts a WHERE a.ledger_balance < (SELECT coalesce(sum(amount), 0) FROM routing_exposures WHERE float_account_id = a.id AND status = 'ACTIVE')
                + (SELECT coalesce(sum(amount), 0) FROM float_holds WHERE float_account_id = a.id AND status = 'ACTIVE')"],
        ]],
        'reservations' => ['quarter', [
            ['M2', 'A finished deposit still reserves money', "SELECT e.tenant_id, d.reference AS item, d.status FROM routing_exposures e JOIN deposit_requests d ON d.id = e.deposit_id WHERE e.status = 'ACTIVE' AND d.status NOT IN ('CREATED','AGENT_ASSIGNED','AWAITING_PAYMENT','PAYMENT_SUBMITTED')"],
            ['M2', 'A waiting deposit reserves nothing', "SELECT d.tenant_id, d.reference AS item, d.status FROM deposit_requests d WHERE d.status IN ('AWAITING_PAYMENT','PAYMENT_SUBMITTED') AND NOT EXISTS (SELECT 1 FROM routing_exposures e WHERE e.deposit_id = d.id AND e.status = 'ACTIVE' AND e.amount = d.requested_amount)"],
            ['M2', 'A finished deposit still locks money', "SELECT h.tenant_id, d.reference AS item, d.status FROM float_holds h JOIN deposit_requests d ON d.id = h.source_id WHERE h.source_type = 'DEPOSIT' AND h.status = 'ACTIVE' AND d.status NOT IN ('PROVIDER_CREDIT_PENDING','RECOVERY_PENDING')
                UNION ALL SELECT h.tenant_id, d.reference, d.status FROM float_holds h JOIN manual_deposits d ON d.id = h.source_id WHERE h.source_type = 'MANUAL_DEPOSIT' AND h.status = 'ACTIVE' AND d.status NOT IN ('HARD_HOLD_CREATED','PROVIDER_CREDIT_PENDING','RECOVERY_PENDING')"],
        ]],
        'deposits' => ['quarter', [
            ['M1', 'A confirmed deposit has no matching charge', "SELECT d.tenant_id, d.reference AS item, d.confirmed_amount FROM deposit_requests d WHERE d.status = 'CONFIRMED' AND (SELECT coalesce(sum(amount), 0) FROM agent_float_ledger_entries l WHERE l.tenant_id = d.tenant_id AND l.transaction_reference = d.reference AND l.entry_type = 'DEPOSIT_DEBIT') <> -d.confirmed_amount
                UNION ALL SELECT d.tenant_id, d.reference, d.amount FROM manual_deposits d WHERE d.status = 'CONFIRMED' AND (SELECT coalesce(sum(amount), 0) FROM agent_float_ledger_entries l WHERE l.tenant_id = d.tenant_id AND l.transaction_reference = d.reference AND l.entry_type = 'MANUAL_DEPOSIT_DEBIT') <> -d.amount"],
            ['M1', 'A charge belongs to a deposit that is not confirmed', "SELECT l.tenant_id, l.transaction_reference AS item, l.amount FROM agent_float_ledger_entries l WHERE l.entry_type = 'DEPOSIT_DEBIT' AND NOT EXISTS (SELECT 1 FROM deposit_requests d WHERE d.reference = l.transaction_reference AND d.status = 'CONFIRMED')"],
        ]],
        'withdrawals' => ['quarter', [
            ['M1', 'A paid withdrawal was not credited exactly once', "SELECT w.tenant_id, w.reference AS item, w.status FROM withdrawal_requests w WHERE (w.status IN ('CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT')) <> ((SELECT coalesce(sum(amount), 0) FROM agent_float_ledger_entries l WHERE l.tenant_id = w.tenant_id AND l.transaction_reference = w.reference AND l.entry_type LIKE 'WITHDRAWAL%') = w.amount)"],
            ['M2', 'A withdrawal has two agents or none', "SELECT w.tenant_id, w.reference AS item, w.status FROM withdrawal_requests w WHERE w.status IN ('AGENT_ASSIGNED','PROCESSING','PAYOUT_CLAIMED','PROVIDER_CONFIRM_PENDING','CONFIRMED') AND (SELECT count(*) FROM withdrawal_assignments a WHERE a.withdrawal_id = w.id AND a.revoked_at IS NULL) <> 1"],
        ]],
        'provider' => ['quarter', [
            ['M3', 'The betting site agreed but our record did not move on', "SELECT o.tenant_id, o.transaction_ref AS item, o.operation_type FROM provider_operations o WHERE o.status = 'SUCCESS' AND o.updated_at < now() - interval '10 minutes' AND (
                (o.operation_type = 'creditPlayer' AND EXISTS (SELECT 1 FROM deposit_requests d WHERE d.reference = o.transaction_ref AND d.status <> 'CONFIRMED'))
                OR (o.operation_type = 'confirmWithdrawal' AND EXISTS (SELECT 1 FROM withdrawal_requests w WHERE w.reference = o.transaction_ref AND w.status NOT IN ('CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT')))
                OR (o.operation_type IN ('releaseWithdrawal','refundWithdrawal') AND EXISTS (SELECT 1 FROM withdrawal_requests w WHERE w.reference = o.transaction_ref AND w.status <> 'CANCELLED')))"],
            ['M4', 'A question to the betting site is open for more than an hour', "SELECT tenant_id, transaction_ref AS item, operation_type, status FROM provider_operations WHERE status IN ('PENDING','IN_FLIGHT','AMBIGUOUS') AND created_at < now() - interval '1 hour'"],
        ]],
        'debts' => ['quarter', [
            ['M2', 'An agent with a debt is not stopped', "SELECT p.tenant_id, a.public_ref AS item, a.status FROM pending_reversals p JOIN agent_float_accounts f ON f.id = p.float_account_id JOIN agents a ON a.id = f.agent_id WHERE p.status = 'OUTSTANDING' AND a.status NOT IN ('RISK_FROZEN','BLOCKED')"],
            ['M1', 'A paid debt has no matching entry', "SELECT p.tenant_id, p.id AS item FROM pending_reversals p JOIN agent_float_ledger_entries l ON l.id = p.posted_reversal_entry_id WHERE p.status = 'POSTED' AND (l.amount <> -p.amount OR l.reversal_of <> p.original_ledger_entry_id)"],
        ]],
        'funding' => ['quarter', [
            ['M1', 'A finished funding request does not match its entry', "SELECT r.tenant_id, r.reference AS item FROM float_funding_requests r JOIN agent_float_ledger_entries l ON l.id = r.executed_ledger_entry_id WHERE abs(l.amount) <> r.amount OR (r.kind = 'TOPUP') <> (l.amount > 0)"],
        ]],
        'references' => ['hour', [
            ['M2', 'One bank reference was counted twice', "SELECT tenant_id, max(id)::text AS item, count(*) AS n FROM external_transaction_refs WHERE outcome = 'SUCCESSFUL' GROUP BY tenant_id, split_part(scope_key, '#', 1), ref_norm HAVING count(*) > 1"],
        ]],
        'currency' => ['night', [
            ['M1', 'An amount is in the wrong currency', 'SELECT l.tenant_id, l.id AS item, l.currency FROM agent_float_ledger_entries l JOIN tenants t ON t.id = l.tenant_id WHERE l.currency <> t.operating_currency'],
        ]],
        'approvals' => ['night', [
            ['M1', 'A withdrawal from an agent balance has no second approver', "SELECT l.tenant_id, l.id AS item, l.entry_type FROM agent_float_ledger_entries l WHERE l.entry_type IN ('ADMIN_DEDUCTION','ADJUSTMENT_DEBIT')
                AND NOT EXISTS (SELECT 1 FROM dual_approval_requests d WHERE d.tenant_id = l.tenant_id AND d.status = 'EXECUTED' AND d.approved_by <> d.initiated_by AND d.payload->>'operation_reference' = l.operation_reference)
                AND NOT EXISTS (SELECT 1 FROM float_funding_requests r WHERE r.executed_ledger_entry_id = l.id AND r.dual_approval_request_id IS NOT NULL)"],
        ]],
    ];

    /** @return int number of open problems found */
    public function run(string $suite): int
    {
        $id = (int) DB::table('reconciliation_runs')->insertGetId(['suite' => $suite]);
        $found = 0;
        try {
            $seen = [];
            if ($suite === 'statements') {
                $found = $this->statements();
            } else {
                foreach (self::SUITES[$suite][1] as $n => [$class, $summary, $sql]) {
                    foreach (DB::select("SELECT * FROM ($sql) q LIMIT 200") as $row) {
                        $print = $suite.':'.$n.':'.$row->tenant_id.':'.$row->item;
                        $seen[] = $print;
                        $found++;
                        $this->note($suite, $class, $summary, $print, $row);
                    }
                }
                DB::table('reconciliation_mismatches')->where('suite', $suite)->whereNull('resolved_at')->whereNotIn('fingerprint', $seen)->update(['resolved_at' => DB::raw('now()')]);
            }
            DB::table('reconciliation_runs')->where('id', $id)->update(['finished_at' => DB::raw('now()'), 'mismatch_count' => $found]);
        } catch (\Throwable $e) {
            DB::table('reconciliation_runs')->where('id', $id)->update(['finished_at' => DB::raw('now()'), 'error' => mb_substr($e->getMessage(), 0, 500)]);
            Alerts::raise('P2', 'reconciliation_failed', $suite, "The money check \"$suite\" could not run.");
            report($e);
        }

        return $found;
    }

    public function every(string $when): int
    {
        $n = 0;
        foreach (self::SUITES as $suite => [$often]) {
            $n += $often === $when ? $this->run($suite) : 0;
        }

        return $n + ($when === 'night' ? $this->run('statements') : 0);
    }

    private function note(string $suite, string $class, string $summary, string $print, object $row): void
    {
        $severity = in_array($class, ['M1', 'M2'], true) ? 'P1' : 'P2';
        DB::insert('INSERT INTO reconciliation_mismatches (suite, fingerprint, tenant_id, class, severity, summary, evidence) VALUES (?,?,?,?,?,?,?) ON CONFLICT (fingerprint) DO UPDATE SET last_seen_at = now(), resolved_at = NULL, evidence = excluded.evidence',
            [$suite, $print, $row->tenant_id, $class, $severity, $summary, json_encode($row)]);
        Ctx::as($row->tenant_id === null ? null : (int) $row->tenant_id, static fn () => Alerts::raise($severity, 'books_do_not_agree', $print, $summary.' ('.$row->item.')', (array) $row));
    }

    /** Yesterday's statement for each betting site key and each company's daily balance control. */
    private function statements(): int
    {
        foreach (DB::select("SELECT t.id, ((now() AT TIME ZONE t.timezone)::date - 1)::text AS day FROM tenants t WHERE t.status IN ('ACTIVE','SUSPENDED','OFFBOARDING')") as $t) {
            Ctx::as((int) $t->id, static function () use ($t): void {
                app(FloatControl::class)->keep($t->day);
                foreach (DB::table('api_credentials')->where('tenant_id', $t->id)->whereNull('rotated_from_id')->get() as $c) {
                    app(Statements::class)->day($c, $t->day);
                }
            });
        }

        return (int) DB::table('ops_alerts')->where('code', 'statement_changed')->whereNull('resolved_at')->count();
    }
}
