<?php

declare(strict_types=1);

namespace App\Modules\Emergency;

use App\Kernel\Errors\DomainError;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\Ctx;
use Illuminate\Support\Facades\DB;

/** Emergency brakes stop new things from starting. They never touch what is already running. */
final class EmergencyGate
{
    /** The brake that blocks this new request, or null. Conditions inside one brake must all match; any one brake is enough. */
    public function blocking(string $direction, int $methodId, int $integrationId, ?Money $amount): ?object
    {
        return DB::selectOne(<<<'SQL'
            SELECT e.* FROM emergency_controls e
            WHERE e.status = 'ACTIVE' AND (e.auto_expires_at IS NULL OR e.auto_expires_at > now()) AND e.scope_kind <> 'AGENT'
              AND (e.tenant_id IS NULL OR e.tenant_id = ?)
              AND e.direction IN ('BOTH', ?)
              AND (e.payment_method_id IS NULL OR e.payment_method_id = ?)
              AND (e.rail_code IS NULL OR e.rail_code = (SELECT c.code FROM tenant_payment_methods m JOIN payment_methods_catalog c ON c.id = m.catalog_id WHERE m.id = ?))
              AND (e.integration_id IS NULL OR e.integration_id = ?)
              AND (e.provider_id IS NULL OR e.provider_id = (SELECT provider_id FROM tenant_provider_integrations WHERE id = ?))
              AND ((e.block_above IS NULL AND e.block_below IS NULL) OR (?::numeric IS NOT NULL AND (?::numeric > e.block_above OR ?::numeric < e.block_below)))
            ORDER BY e.id LIMIT 1
            SQL, [Ctx::tenant(), $direction.'S', $methodId, $methodId, $integrationId, $integrationId, $amount?->amount, $amount?->amount, $amount?->amount]);
    }

    public function assertOpen(string $direction, int $methodId, int $integrationId, ?Money $amount): void
    {
        $brake = $this->blocking($direction, $methodId, $integrationId, $amount);
        if ($brake !== null) {
            throw DomainError::because('SERVICE_UNAVAILABLE', $brake->scope_kind === 'THRESHOLD' ? 'temporarily unavailable for this amount' : null);
        }
    }

    public function agentStopped(int $agentId): bool
    {
        return in_array($agentId, $this->stoppedAgents(), true);
    }

    /** @return list<int> */
    public function stoppedAgents(): array
    {
        return array_map(intval(...), DB::table('emergency_controls')->where('tenant_id', Ctx::tenant())->where(['scope_kind' => 'AGENT', 'status' => 'ACTIVE'])
            ->whereRaw('(auto_expires_at IS NULL OR auto_expires_at > now())')->pluck('agent_id')->all());
    }
}
