<?php

declare(strict_types=1);

namespace App\Modules\Routing;

use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Emergency\EmergencyGate;
use App\Modules\Presence\Presence;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Picks who is asked first. This list is only advice: the final decision repeats every check inside the locked transaction.
 * The draw is weighted, so the best agent gets more work but never all of it, and the same request always gives the same order.
 */
final class Routing
{
    /** From this many agents on, the numbers for the draw are shared for two seconds. */
    private const MANY = 40;

    public function __construct(private Presence $presence, private EmergencyGate $emergency) {}

    /**
     * @param  list<int>  $exclude
     * @return list<int> agent ids, best first
     */
    public function candidates(string $direction, int $methodId, string $reference, array $exclude = []): array
    {
        $rows = $this->agents($direction, $methodId);
        $settings = Settings::row();
        $policy = $this->policy()[strtolower($direction)];
        $free = array_flip(array_diff($this->presence->whoIsRoutable(array_keys($rows), $settings), $this->emergency->stoppedAgents(), $exclude));
        $keyed = [];
        foreach (array_intersect_key($rows, $free) as $id => $r) {
            if ($direction !== 'DEPOSIT' && ! $this->serves($r->withdrawal_method_ids, $methodId)) {
                continue;
            }
            $rank = $r->score === null ? 0.5 : max(0.0, min(1.0, (float) $r->score));
            $weight = $policy['rank_weight'] * $rank + $policy['load_weight'] / (1 + (int) $r->open)
                + $policy['fairness_weight'] * ($r->waited === null ? 1.0 : min(1.0, (float) $r->waited / 1800));
            // Weighted order without replacement; the "dice" are a hash of the request and the agent.
            $dice = (hexdec(substr(hash('sha256', $reference.':'.$id), 0, 12)) + 1) / (16 ** 12 + 1);
            $keyed[$id] = $dice ** (1 / max(0.01, $weight));
        }
        arsort($keyed);

        return array_slice(array_keys($keyed), 0, max(1, (int) $policy['max_attempts']) * 4);
    }

    /**
     * Every agent with what the draw needs: the score, how much open work, and how long since the last request.
     * With many agents the same answer serves everybody for two seconds; that is exact enough for advice.
     *
     * @return array<int, object{withdrawal_method_ids: ?string, score: ?string, open: int, waited: ?string}>
     */
    private function agents(string $direction, int $methodId): array
    {
        $key = 'routing:'.Ctx::tenant().':'.($direction === 'DEPOSIT' ? 'D'.$methodId : 'W');
        $kept = Cache::get($key);
        if (is_string($kept)) {
            return array_map(static fn (array $r): object => (object) $r, json_decode($kept, true));
        }
        // The open work is counted from the open work, never by looking through an agent's history.
        $rows = DB::select("WITH open_work AS MATERIALIZED (
              SELECT agent_id, count(*) AS n FROM (
                SELECT x.agent_id FROM deposit_requests d JOIN deposit_assignments x ON x.deposit_id = d.id
                  WHERE d.tenant_id = :t AND d.status IN ('AWAITING_PAYMENT','PAYMENT_SUBMITTED','PROVIDER_CREDIT_PENDING','RECOVERY_PENDING')
                UNION ALL
                SELECT y.agent_id FROM withdrawal_requests w JOIN withdrawal_assignments y ON y.withdrawal_id = w.id AND y.revoked_at IS NULL
                  WHERE w.tenant_id = :t AND w.status IN ('AGENT_ASSIGNED','PROCESSING')) z GROUP BY agent_id)
            SELECT a.id, a.withdrawal_method_ids, coalesce(k.n, 0) AS open,
              coalesce((SELECT o.effective_score FROM agent_ranking_overrides o WHERE o.tenant_id = a.tenant_id AND o.agent_id = a.id AND o.domain = :d AND o.expires_at_ranking_run = 'NEXT' AND o.superseded_by IS NULL LIMIT 1),
                (SELECT s.score FROM agent_ranking_snapshots s WHERE s.tenant_id = a.tenant_id AND s.agent_id = a.id AND s.domain = :d ORDER BY s.id DESC LIMIT 1)) AS score,
              extract(epoch FROM now() - greatest((SELECT max(assigned_at) FROM deposit_assignments WHERE tenant_id = a.tenant_id AND agent_id = a.id),
                 (SELECT max(assigned_at) FROM withdrawal_assignments WHERE tenant_id = a.tenant_id AND agent_id = a.id))) AS waited
            FROM agents a LEFT JOIN open_work k ON k.agent_id = a.id WHERE a.tenant_id = :t AND a.status = 'ACTIVE'"
            .($direction === 'DEPOSIT' ? " AND EXISTS (SELECT 1 FROM agent_payment_accounts p WHERE p.tenant_id = a.tenant_id AND p.agent_id = a.id AND p.payment_method_id = :m AND p.status = 'ACTIVE')" : ''),
            ['t' => Ctx::tenant(), 'd' => $direction] + ($direction === 'DEPOSIT' ? ['m' => $methodId] : []));
        $agents = [];
        foreach ($rows as $r) {
            $agents[(int) $r->id] = $r;
        }
        if (count($agents) > self::MANY) {
            Cache::put($key, json_encode($agents, JSON_THROW_ON_ERROR), 2);
        }

        return $agents;
    }

    /** The checks that must hold at the moment of assignment, besides money and limits. */
    public function stillEligible(object $agent, string $direction, int $methodId): bool
    {
        return $agent->status === 'ACTIVE' && $this->presence->routable((int) $agent->id) && ! $this->emergency->agentStopped((int) $agent->id)
            && ($direction === 'DEPOSIT' || $this->serves($agent->withdrawal_method_ids, $methodId));
    }

    /** @return array{deposit: array<string, int>, withdrawal: array<string, int>} */
    public function policy(): array
    {
        $row = T::q('tenant_routing_policies')->first();
        $custom = $row?->mode === 'CUSTOM' ? T::json($row->config) : [];

        return array_replace_recursive(config('lalapay.routing'), $custom);
    }

    private function serves(?string $methodIds, int $methodId): bool
    {
        return $methodIds === null || in_array($methodId, T::json($methodIds), true);
    }
}
