<?php

declare(strict_types=1);

namespace App\Modules\Ranking;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** How well agents work, once every few days. Only work that was routed to them counts; staff decisions and player mistakes do not. */
final class Ranking
{
    public const DOMAINS = ['DEPOSIT', 'WITHDRAWAL'];

    /** @return array<string, array<string, float|int|string>> */
    public function policy(): array
    {
        $row = T::q('tenant_ranking_policies')->first();
        $c = array_replace_recursive(config('lalapay.ranking'), $row?->mode === 'CUSTOM' ? T::json($row->config) : []);

        return $c + ['version' => (int) ($row->version ?? 1)];
    }

    /**
     * Current figures without publishing anything.
     *
     * @param  array<string, mixed>|null  $policy  to try other weights
     * @return list<array<string, mixed>> best first
     */
    public function compute(string $domain, ?array $policy = null, ?int $agentId = null): array
    {
        $p = $policy ?? $this->policy();
        $c = $p['confidence'];
        $sla = (int) Settings::row()->agent_action_sla_seconds;
        $days = (int) $c['window_days'];
        $rows = $domain === 'DEPOSIT' ? DB::select("WITH x AS (
              SELECT a.agent_id, d.id, d.player_ref_id, d.status, d.customization_type, d.resolved_on_behalf, a.assigned_at, extract(epoch FROM coalesce((SELECT min(e.occurred_at) FROM transaction_state_events e
                  WHERE e.resource_type = 'DEPOSIT' AND e.resource_id = d.id AND e.to_status IN ('PROVIDER_CREDIT_PENDING','PAYMENT_NOT_FOUND')), d.finalized_at) - d.submitted_at) AS secs
              FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id WHERE a.tenant_id = ? AND d.submitted_at IS NOT NULL AND d.finalized_at > now() - make_interval(days => ?)
                AND NOT EXISTS (SELECT 1 FROM fraud_flags f WHERE f.tenant_id = a.tenant_id AND f.subject_type = 'TRANSACTION' AND f.subject_id = d.id AND f.status = 'RESOLVED_ACTIONED'))
            SELECT agent_id, count(*) AS n, count(DISTINCT player_ref_id) AS players, count(DISTINCT assigned_at::date) AS days,
              percentile_cont(0.5) WITHIN GROUP (ORDER BY secs) FILTER (WHERE NOT resolved_on_behalf) AS median_s, percentile_cont(0.9) WITHIN GROUP (ORDER BY secs) FILTER (WHERE NOT resolved_on_behalf) AS p90_s,
              count(*) FILTER (WHERE NOT resolved_on_behalf) AS answered, count(*) FILTER (WHERE status = 'PAYMENT_NOT_FOUND') AS bad, count(*) FILTER (WHERE customization_type <> 'NONE') AS changed,
              count(*) FILTER (WHERE secs > ?) AS late FROM x GROUP BY agent_id", [Ctx::tenant(), $days, $sla])
            : DB::select("WITH x AS (
              SELECT a.agent_id, w.player_ref_id, a.assigned_at, a.revoke_cause, r.performance_impact, r.actor_type, w.status, w.resolved_by_staff,
                extract(epoch FROM (SELECT min(e.occurred_at) FROM transaction_state_events e WHERE e.resource_type = 'WITHDRAWAL' AND e.resource_id = w.id AND e.to_status = 'PAYOUT_CLAIMED') - a.assigned_at) AS secs
              FROM withdrawal_assignments a JOIN withdrawal_requests w ON w.id = a.withdrawal_id LEFT JOIN withdrawal_reason_snapshots r ON r.withdrawal_id = a.withdrawal_id AND r.assignment_version = a.assignment_version
              WHERE a.tenant_id = ? AND w.finalized_at > now() - make_interval(days => ?))
            SELECT agent_id, count(*) AS n, count(DISTINCT player_ref_id) AS players, count(DISTINCT assigned_at::date) AS days,
              percentile_cont(0.5) WITHIN GROUP (ORDER BY secs) FILTER (WHERE revoke_cause IS NULL AND status = 'CONFIRMED' AND NOT resolved_by_staff) AS median_s,
              percentile_cont(0.9) WITHIN GROUP (ORDER BY secs) FILTER (WHERE revoke_cause IS NULL AND status = 'CONFIRMED' AND NOT resolved_by_staff) AS p90_s,
              count(*) FILTER (WHERE status = 'CONFIRMED' AND revoke_cause IS NULL) AS answered, count(*) FILTER (WHERE performance_impact = 'NEGATIVE' OR revoke_cause = 'ACCEPT_TIMEOUT') AS bad,
              0 AS changed, count(*) FILTER (WHERE revoke_cause = 'ACCEPT_TIMEOUT') AS late,
              count(*) FILTER (WHERE performance_impact = 'NONE' AND coalesce(revoke_cause, '') <> 'ACCEPT_TIMEOUT' AND status <> 'CONFIRMED') AS not_his_fault FROM x GROUP BY agent_id", [Ctx::tenant(), $days]);
        $stats = array_column($rows, null, 'agent_id');
        $online = DB::table('agent_presence_aggregates')->where('tenant_id', Ctx::tenant())->whereRaw('period_start > now() - make_interval(days => ?)', [$days])->groupBy('agent_id')->selectRaw('agent_id, avg(availability_pct) AS pct')->pluck('pct', 'agent_id');
        $agents = T::q('agents')->whereIn('status', ['ACTIVE', 'SUSPENDED'])->get(['id', 'public_ref', 'display_name', 'status']);
        $weights = array_map(floatval(...), $p[$domain]);
        $target = $domain === 'DEPOSIT' ? $sla : (int) Settings::row()->withdrawal_processing_sla_seconds;

        $out = [];
        foreach ($agents as $a) {
            $s = $stats[$a->id] ?? null;
            $n = (int) ($s->n ?? 0);
            $fast = static fn (mixed $secs): float => $secs === null ? 0.5 : max(0.0, 1.0 - (float) $secs / (2 * $target));
            $base = max(1, $n - (int) ($s->not_his_fault ?? 0));
            $parts = $n === 0 ? [] : array_intersect_key([
                'median_time' => $fast($s->median_s), 'p90_time' => $fast($s->p90_s), 'success_rate' => min(1.0, $s->answered / $base), 'pnf_rate' => 1 - $s->bad / $n, 'agent_caused' => 1 - $s->bad / $n,
                'customized_rate' => 1 - $s->changed / $n, 'sla_miss' => 1 - $s->late / $n, 'availability' => (float) ($online[$a->id] ?? 50) / 100, 'unique_players' => min(1.0, $s->players * (int) $c['player_cap'] / $n),
            ], $weights);
            $sum = array_sum(array_intersect_key($weights, $parts));
            $raw = 0.0;
            foreach ($parts as $k => $v) {
                $raw += $weights[$k] * $v;
            }
            $out[] = ['agent_id' => (int) $a->id, 'ref' => $a->public_ref, 'name' => $a->display_name, 'transactions' => $n, 'raw' => $sum > 0 ? $raw / $sum : null, 'parts' => array_map(static fn (float $v): float => round($v, 4), $parts),
                'median_seconds' => $s?->median_s === null ? null : (int) $s->median_s, 'late' => (int) ($s->late ?? 0), 'unique_players' => (int) ($s->players ?? 0), 'negative' => (int) ($s->bad ?? 0),
                'probation' => $n < (int) $c['min_transactions'] || (int) ($s->days ?? 0) < (int) $c['min_days']];
        }
        // Few transactions prove little, so such agents stay close to the average.
        $known = array_filter(array_column($out, 'raw'), static fn ($v): bool => $v !== null);
        $mean = $known === [] ? 0.5 : array_sum($known) / count($known);
        $prior = (float) $c['prior_weight'];
        foreach ($out as &$o) {
            $o['score'] = round((($o['raw'] ?? $mean) * $o['transactions'] + $mean * $prior) / max(1, $o['transactions'] + $prior), 6);
            $o['confidence'] = round($o['transactions'] / ($o['transactions'] + $prior), 3);
        }
        unset($o);
        usort($out, static fn (array $x, array $y): int => [$y['score'], $x['ref']] <=> [$x['score'], $y['ref']]);
        foreach ($out as $i => &$o) {
            $o['rank'] = $i + 1;
        }
        unset($o);

        return $agentId === null ? $out : array_values(array_filter($out, static fn (array $o): bool => $o['agent_id'] === $agentId));
    }

    /** Publishes new ranks. Personal corrections made by staff end here. */
    public function run(bool $byHand = false): string
    {
        $period = DB::selectOne('SELECT to_char(now() AT TIME ZONE timezone, \'YYYY-MM-DD\') AS d FROM tenants WHERE id = ?', [Ctx::tenant()])->d.($byHand ? ':manual:'.strtolower((string) Str::ulid()) : '');
        $version = $this->policy()['version'];

        return Tx::run(function () use ($period, $version, $byHand): string {
            Tx::advisory('ranking:'.Ctx::tenant());
            if (T::q('agent_ranking_snapshots')->where('period_key', $period)->exists()) {
                return $period;
            }
            foreach (self::DOMAINS as $domain) {
                $before = $this->latest($domain);
                foreach ($this->compute($domain) as $o) {
                    $old = $before[$o['agent_id']]->rank ?? null;
                    T::put('agent_ranking_snapshots', ['agent_id' => $o['agent_id'], 'domain' => $domain, 'period_key' => $period, 'rank' => $o['rank'], 'score' => $o['score'], 'previous_rank' => $old, 'delta' => $old === null ? null : $old - $o['rank'], 'config_version' => $version]);
                }
            }
            $ended = T::q('agent_ranking_overrides')->where('expires_at_ranking_run', 'NEXT')->update(['expires_at_ranking_run' => $period]);
            $s = Settings::row();
            DB::update('UPDATE tenant_settings s SET ranking_next_at = (((now() AT TIME ZONE t.timezone)::date + s.ranking_interval_days) + s.ranking_time::time) AT TIME ZONE t.timezone FROM tenants t WHERE t.id = s.tenant_id AND s.id = ?', [$s->id]);
            Trail::audit('ranking.published', 'agent_ranking_snapshots', null, null, ['period' => $period, 'by_hand' => $byHand, 'overrides_ended' => $ended]);
            Outbox::emit('ranking.published', 'TENANT', Ctx::tenant(), ['period' => $period]);

            return $period;
        });
    }

    public function due(): int
    {
        $n = 0;
        foreach (DB::select("SELECT s.tenant_id, s.ranking_next_at IS NULL AS first FROM tenant_settings s JOIN tenants t ON t.id = s.tenant_id WHERE t.status = 'ACTIVE' AND (s.ranking_next_at IS NULL OR s.ranking_next_at <= now()) LIMIT 100") as $r) {
            Ctx::as((int) $r->tenant_id, fn () => $this->run());
            $n++;
        }

        return $n;
    }

    /** @return array<int, object> agent id => latest published row with a running correction applied */
    public function latest(string $domain): array
    {
        $rows = DB::select("SELECT DISTINCT ON (s.agent_id) s.*, o.effective_rank, o.effective_score, o.reason AS override_reason, o.id AS override_id, o.version AS override_version FROM agent_ranking_snapshots s
            LEFT JOIN agent_ranking_overrides o ON o.tenant_id = s.tenant_id AND o.agent_id = s.agent_id AND o.domain = s.domain AND o.expires_at_ranking_run = 'NEXT' AND o.superseded_by IS NULL
            WHERE s.tenant_id = ? AND s.domain = ? ORDER BY s.agent_id, s.id DESC", [Ctx::tenant(), $domain]);

        return array_column($rows, null, 'agent_id');
    }

    /** @return list<array<string, mixed>> */
    public function board(string $domain): array
    {
        $names = T::q('agents')->pluck('display_name', 'id');
        $refs = T::q('agents')->pluck('public_ref', 'id');
        $rows = array_values($this->latest($domain));
        $place = static fn (object $r): array => [(int) ($r->effective_rank ?? $r->rank), (string) $names[$r->agent_id]];
        usort($rows, static fn (object $a, object $b): int => $place($a) <=> $place($b));

        return array_map(static fn (object $r): array => ['agent_id' => (int) $r->agent_id, 'ref' => $refs[$r->agent_id], 'name' => $names[$r->agent_id], 'rank' => (int) ($r->effective_rank ?? $r->rank), 'score' => (float) ($r->effective_score ?? $r->score),
            'calculated_rank' => (int) $r->rank, 'calculated_score' => (float) $r->score, 'change' => $r->delta === null ? null : (int) $r->delta, 'period' => $r->period_key, 'at' => Ref::iso($r->calculated_at),
            'corrected' => $r->override_id === null ? null : ['id' => (int) $r->override_id, 'reason' => $r->override_reason, 'version' => (int) $r->override_version]], $rows);
    }

    /** Until the next run this agent counts with the given score. */
    public function override(string $agentRef, string $domain, float $score, int $rank, string $reason): void
    {
        $agent = T::byRef('agents', $agentRef, 'public_ref');
        Tx::run(function () use ($agent, $domain, $score, $rank, $reason): void {
            $now = $this->latest($domain)[$agent->id] ?? throw DomainError::because('INVALID_STATE_TRANSITION', 'There is no published ranking yet.');
            $id = T::insert('agent_ranking_overrides', ['agent_id' => $agent->id, 'domain' => $domain, 'automatic_score' => $now->score, 'automatic_rank' => $now->rank, 'override_score' => $score, 'override_rank' => $rank, 'effective_score' => $score, 'effective_rank' => $rank,
                'reason' => $reason, 'actor_id' => Ctx::actor()->id, 'expires_at_ranking_run' => 'NEXT']);
            if ($now->override_id !== null) {
                T::q('agent_ranking_overrides')->where('id', $now->override_id)->update(['superseded_by' => $id]);
            }
            Trail::audit('ranking.corrected', 'agents', (int) $agent->id, ['score' => $now->score, 'rank' => $now->rank], ['score' => $score, 'rank' => $rank, 'domain' => $domain], $reason);
        });
    }

    public function removeOverride(int $id, string $reason): void
    {
        Tx::run(static function () use ($id, $reason): void {
            $o = T::lock('agent_ranking_overrides', $id);
            if ($o->expires_at_ranking_run !== 'NEXT' || $o->superseded_by !== null) {
                throw new DomainError('INVALID_STATE_TRANSITION');
            }
            T::q('agent_ranking_overrides')->where('id', $id)->update(['expires_at_ranking_run' => 'REMOVED']);
            Trail::audit('ranking.correction_removed', 'agents', (int) $o->agent_id, ['override' => $id], null, $reason);
        });
    }
}
