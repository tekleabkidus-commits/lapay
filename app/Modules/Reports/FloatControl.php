<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;

/** Opening + everything that happened = closing, for all agents together or one of them. Read straight from the ledger. */
final class FloatControl
{
    public const TYPES = ['ADMIN_TOPUP', 'WITHDRAWAL_CREDIT', 'WITHDRAWAL_EXCEPTION_CREDIT', 'COMMISSION_CREDIT', 'ADJUSTMENT_CREDIT', 'DEPOSIT_DEBIT', 'MANUAL_DEPOSIT_DEBIT', 'ADMIN_DEDUCTION', 'ADJUSTMENT_DEBIT', 'REVERSAL'];

    /** @return array<string, mixed> */
    public function between(string $from, string $to, ?int $agentId = null): array
    {
        $tz = Settings::tenant()->timezone;
        $cur = trim(Settings::currency());
        $bind = [$from, $tz, $to, $tz, Ctx::tenant(), $agentId, $agentId];
        $r = DB::select('WITH w AS (SELECT (?::date::timestamp AT TIME ZONE ?) AS a, ((?::date + 1)::timestamp AT TIME ZONE ?) AS b)
            SELECT l.entry_type, coalesce(sum(l.amount) FILTER (WHERE l.created_at < w.a), 0) AS before, coalesce(sum(l.amount) FILTER (WHERE l.created_at >= w.a), 0) AS moved, count(*) FILTER (WHERE l.created_at >= w.a) AS n,
              count(*) FILTER (WHERE l.created_at >= w.a AND l.entry_type IN (\'ADMIN_TOPUP\',\'ADMIN_DEDUCTION\') AND l.bank_ref IS NULL) AS no_bank_ref, max(l.id) AS last_id
            FROM w, agent_float_ledger_entries l JOIN agent_float_accounts f ON f.id = l.float_account_id WHERE l.tenant_id = ? AND l.created_at < w.b AND (?::bigint IS NULL OR f.agent_id = ?) GROUP BY l.entry_type', $bind);
        $by = array_column($r, null, 'entry_type');
        $opening = Money::zero($cur);
        $closing = Money::zero($cur);
        $lines = [];
        foreach (self::TYPES as $type) {
            $moved = Money::db($by[$type]->moved ?? '0', $cur);
            $opening = $opening->plus(Money::db($by[$type]->before ?? '0', $cur));
            $closing = $closing->plus($moved);
            $lines[] = ['type' => $type, 'amount' => $moved->amount, 'count' => (int) ($by[$type]->n ?? 0)];
        }
        $memo = DB::selectOne("SELECT (SELECT coalesce(sum(e.amount), 0) FROM routing_exposures e JOIN agent_float_accounts f ON f.id = e.float_account_id WHERE e.tenant_id = t.id AND e.status = 'ACTIVE' AND (?::bigint IS NULL OR f.agent_id = ?)) AS reserved,
              (SELECT coalesce(sum(h.amount), 0) FROM float_holds h JOIN agent_float_accounts f ON f.id = h.float_account_id WHERE h.tenant_id = t.id AND h.status = 'ACTIVE' AND (?::bigint IS NULL OR f.agent_id = ?)) AS locked,
              (SELECT coalesce(sum(p.amount), 0) FROM pending_reversals p JOIN agent_float_accounts f ON f.id = p.float_account_id WHERE p.tenant_id = t.id AND p.status = 'OUTSTANDING' AND (?::bigint IS NULL OR f.agent_id = ?)) AS debts,
              (SELECT coalesce(sum(ledger_balance), 0) FROM agent_float_accounts WHERE tenant_id = t.id AND (?::bigint IS NULL OR agent_id = ?)) AS balance_now,
              (SELECT count(*) FROM withdrawal_requests WHERE tenant_id = t.id AND status IN ('FROZEN_FOR_REVIEW','EXCEPTION_REVIEW','RECOVERY_PENDING')) AS withdrawals_open,
              (SELECT count(*) FROM deposit_requests WHERE tenant_id = t.id AND status = 'RECOVERY_PENDING') AS deposits_open FROM tenants t WHERE t.id = ?", [$agentId, $agentId, $agentId, $agentId, $agentId, $agentId, $agentId, $agentId, Ctx::tenant()]);
        $manual = ($by['ADMIN_TOPUP']->n ?? 0) + ($by['ADMIN_DEDUCTION']->n ?? 0);
        $missing = ($by['ADMIN_TOPUP']->no_bank_ref ?? 0) + ($by['ADMIN_DEDUCTION']->no_bank_ref ?? 0);

        return ['from' => $from, 'to' => $to, 'currency' => $cur, 'opening' => $opening->amount, 'lines' => $lines, 'closing' => $opening->plus($closing)->amount,
            'memo' => ['reserved' => $memo->reserved, 'locked' => $memo->locked, 'debts' => $memo->debts, 'balance_now' => $memo->balance_now, 'withdrawals_open' => (int) $memo->withdrawals_open, 'deposits_open' => (int) $memo->deposits_open],
            'bank_reference_coverage' => $manual === 0 ? null : round(100 * ($manual - $missing) / $manual, 1), 'data_as_of' => Ref::iso(now()->toIso8601String()), 'last_ledger_id' => (int) max([0, ...array_map(static fn (object $x): int => (int) $x->last_id, $r)])];
    }

    /** Keeps the closed day, so that a later difference would be noticed. */
    public function keep(string $day): void
    {
        $x = $this->between($day, $day);
        DB::insert('INSERT INTO rpt_tenant_float_control_daily (tenant_id, day, currency, opening, lines, closing, memo, source_max_ledger_id) VALUES (?,?,?,?,?,?,?,?) ON CONFLICT (tenant_id, day) DO NOTHING',
            [Ctx::tenant(), $day, $x['currency'], $x['opening'], json_encode($x['lines']), $x['closing'], json_encode($x['memo']), $x['last_ledger_id']]);
    }

    /** @return list<array<string, mixed>> */
    public function days(int $limit = 31): array
    {
        return T::q('rpt_tenant_float_control_daily')->orderByDesc('day')->limit($limit)->get()->map(static fn (object $r): array => ['day' => $r->day, 'opening' => $r->opening, 'closing' => $r->closing])->all();
    }
}
