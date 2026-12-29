<?php

declare(strict_types=1);

namespace App\Modules\Features;

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

/** The only place that answers "is this feature on?". On = platform allows it, company chose it, and what it needs exists. */
final class Features
{
    public static function on(string $key, ?int $agentId = null): bool
    {
        return self::explain($key, $agentId)['effective'];
    }

    public static function need(string $key, ?int $agentId = null): void
    {
        if (! self::on($key, $agentId)) {
            throw DomainError::because('FEATURE_DISABLED', null, ['feature' => $key]);
        }
    }

    /** @return array{key: string, boundary: bool, enabled: bool, effective: bool, blocked_by: ?string} */
    public static function explain(string $key, ?int $agentId = null): array
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT c.saas_default, c.agent_allowance, tf.enabled,
              EXISTS (SELECT 1 FROM platform_feature_boundaries b WHERE b.tenant_id = ? AND b.key = c.key) AS boundary,
              (SELECT a.enabled FROM agent_feature_allowances a WHERE a.tenant_id = ? AND a.agent_id = ? AND a.key = c.key) AS allowed
            FROM feature_catalog c LEFT JOIN tenant_features tf ON tf.key = c.key AND tf.tenant_id = ? WHERE c.key = ?
            SQL, [Ctx::tenant(), Ctx::tenant(), $agentId, Ctx::tenant(), $key]) ?? throw new \LogicException("Unknown feature $key");
        $enabled = (bool) ($row->enabled ?? $row->saas_default);
        $missing = $enabled && $row->boundary ? self::missingDependency($key) : null;
        $agentOk = $agentId === null || ! $row->agent_allowance || $row->allowed;

        return ['key' => $key, 'boundary' => (bool) $row->boundary, 'enabled' => $enabled,
            'effective' => $row->boundary && $enabled && $missing === null && $agentOk, 'blocked_by' => $missing];
    }

    /** @return array<string, bool> */
    public static function effective(?int $agentId = null): array
    {
        $keys = DB::table('feature_catalog')->orderBy('key')->pluck('key')->all();

        return array_combine($keys, array_map(static fn (string $k): bool => self::on($k, $agentId), $keys));
    }

    /** What a switched-on feature still lacks, or null. Uses "for switching on" rules too. */
    public static function missingDependency(string $key): ?string
    {
        $capability = static fn (string $sql): bool => DB::selectOne(
            "SELECT 1 AS ok FROM provider_capabilities c JOIN tenant_provider_integrations i ON i.id = c.integration_id
             WHERE i.tenant_id = ? AND i.status IN ('CERTIFIED','ENABLED','DEGRADED') AND ($sql) LIMIT 1", [Ctx::tenant()]) !== null;

        return match ($key) {
            'manual_deposits' => $capability('c.supports_player_lookup') ? null : 'player_lookup',
            'psp_callback_deposits' => $capability("c.callback_ack_semantics = 'FINANCIAL_FINALITY' OR c.supports_status_lookup") ? null : 'callback_finality',
            'outbound_webhooks', 'tenant_reconciliation_feed' => T::q('api_credentials')->where('status', 'ACTIVE')->exists() ? null : 'active_credential',
            'telegram_notifications' => T::q('tenant_settings')->whereNotNull('telegram_token_ref')->exists() ? null : 'telegram_bot',
            'player_withdrawal_cancel' => $capability("c.withdrawal_mode IN ('RESERVE_CONFIRM_RELEASE','PSP_CALLBACK') OR c.refund_idempotency OR c.refund_status_lookup") ? null : 'release_or_refund',
            'agent_cashout_requests' => DB::table('platform_feature_boundaries')->where(['tenant_id' => Ctx::tenant(), 'key' => 'agent_topup_requests'])->exists() ? null : 'agent_topup_requests',
            default => null,
        };
    }
}
