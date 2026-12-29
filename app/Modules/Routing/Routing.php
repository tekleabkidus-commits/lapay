<?php

declare(strict_types=1);

namespace App\Modules\Routing;

use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Emergency\EmergencyGate;
use App\Modules\Presence\Presence;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Picks who is asked first. This list is only advice: the final decision repeats every check inside the locked transaction.
 * The draw is weighted, so the best agent gets more work but never all of it, and the same request always gives the same order.
 */
final class Routing
{
    public function __construct(private Presence $presence, private EmergencyGate $emergency) {}

    /**
     * @param  list<int>  $exclude
     * @return list<int> agent ids, best first
     */
    public function candidates(string $direction, int $methodId, string $reference, array $exclude = []): array
    {
        $deposit = $direction === 'DEPOSIT';
        $rows = DB::select('SELECT a.id, a.withdrawal_method_ids,
              coalesce((SELECT o.effective_score FROM agent_ranking_overrides o WHERE o.tenant_id = a.tenant_id AND o.agent_id = a.id AND o.domain = ? AND o.expires_at_ranking_run = \'NEXT\' AND o.superseded_by IS NULL LIMIT 1),
                (SELECT s.score FROM agent_ranking_snapshots s WHERE s.tenant_id = a.tenant_id AND s.agent_id = a.id AND s.domain = ? ORDER BY s.id DESC LIMIT 1)) AS score,
              (SELECT count(*) FROM deposit_assignments x JOIN deposit_requests d ON d.id = x.deposit_id WHERE x.tenant_id = a.tenant_id AND d.tenant_id = a.tenant_id AND x.agent_id = a.id
                 AND d.status IN (\'AWAITING_PAYMENT\',\'PAYMENT_SUBMITTED\',\'PROVIDER_CREDIT_PENDING\',\'RECOVERY_PENDING\'))
              + (SELECT count(*) FROM withdrawal_assignments y JOIN withdrawal_requests w ON w.id = y.withdrawal_id WHERE y.tenant_id = a.tenant_id AND w.tenant_id = a.tenant_id AND y.agent_id = a.id
                 AND y.revoked_at IS NULL AND w.status IN (\'AGENT_ASSIGNED\',\'PROCESSING\')) AS open,
              extract(epoch FROM now() - greatest((SELECT max(assigned_at) FROM deposit_assignments WHERE tenant_id = a.tenant_id AND agent_id = a.id),
                 (SELECT max(assigned_at) FROM withdrawal_assignments WHERE tenant_id = a.tenant_id AND agent_id = a.id))) AS waited
            FROM agents a WHERE a.tenant_id = ? AND a.status = \'ACTIVE\''
            .($deposit ? ' AND EXISTS (SELECT 1 FROM agent_payment_accounts p WHERE p.tenant_id = a.tenant_id AND p.agent_id = a.id AND p.payment_method_id = ? AND p.status = \'ACTIVE\')' : ''),
            $deposit ? [$direction, $direction, Ctx::tenant(), $methodId] : [$direction, $direction, Ctx::tenant()]);

        $settings = Settings::row();
        $policy = $this->policy()[strtolower($direction)];
        $keyed = [];
        foreach ($rows as $r) {
            $id = (int) $r->id;
            if (in_array($id, $exclude, true) || ! $this->presence->routable($id, $settings) || $this->emergency->agentStopped($id)
                || (! $deposit && ! $this->serves($r->withdrawal_method_ids, $methodId))) {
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
