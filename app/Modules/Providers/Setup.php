<?php

declare(strict_types=1);

namespace App\Modules\Providers;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Tenancy\T;
use App\Modules\Callbacks\Callbacks;
use App\Modules\Providers\Standard\ResultAddress;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;

/** Connects a company to a betting wallet. Test companies get test connections, real ones never do. */
final class Setup
{
    private const SIMULATOR = ['withdrawal_mode' => 'RESERVE_CONFIRM_RELEASE', 'status_lookup_visibility' => 'ACCEPTED_AND_COMPLETED', 'callback_ack_semantics' => 'RECEIVED_ONLY', 'native_idempotency' => 'NATIVE',
        'hold_lifetime_seconds' => 86400, 'numeric_representation' => 'decimal_string', 'supports_status_lookup' => 't', 'supports_player_lookup' => 't', 'emits_credit_reversal_events' => 't', 'emits_hold_revocation_events' => 't', 'reversal_reference_model' => 'OUR_REFERENCE'];

    /** The betting site changes the balance itself and is told the result, so there is nothing to hold and nothing to look up. */
    private const STANDARD = ['withdrawal_mode' => 'PSP_CALLBACK', 'callback_ack_semantics' => 'FINANCIAL_FINALITY', 'native_idempotency' => 'NATIVE', 'numeric_representation' => 'decimal_string',
        'supports_player_lookup' => 't', 'emits_credit_reversal_events' => 't', 'reversal_reference_model' => 'OUR_REFERENCE'];

    public function __construct(private Callbacks $callbacks, private ResultAddress $results) {}

    /** @return array{id: int, callback: array{public_ref: string, secret: string}, result_secret?: string} */
    public function connect(string $providerCode, string $environment): array
    {
        $p = DB::table('provider_definitions')->where(['code' => $providerCode, 'active' => true])->first() ?? throw DomainError::validation(['provider' => 'NOT_AVAILABLE']);
        $v = DB::table('provider_adapter_versions')->where(['provider_id' => $p->id, 'certified' => true])->orderByDesc('id')->first() ?? throw DomainError::validation(['provider' => 'NOT_CERTIFIED']);
        if (($environment === 'SANDBOX') !== (bool) Settings::tenant()->is_demo) {
            throw DomainError::validation(['environment' => 'WRONG_COMPANY_KIND']);
        }
        if ($providerCode === 'FAKE' && $environment !== 'SANDBOX') {
            throw DomainError::validation(['provider' => 'TEST_ONLY']);
        }
        if (T::q('tenant_provider_integrations')->where(['provider_id' => $p->id, 'environment' => $environment])->exists()) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'This connection exists already.');
        }
        $id = T::insert('tenant_provider_integrations', ['provider_id' => $p->id, 'adapter_version_id' => $v->id, 'environment' => $environment, 'status' => 'TESTING']);
        // What a provider can do is certified evidence; the everyday login cannot write it.
        $can = ['FAKE' => self::SIMULATOR, 'STANDARD' => self::STANDARD][$providerCode] ?? null;
        if ($can !== null) {
            DB::connection('pgsql_owner')->table('provider_capabilities')->insertOrIgnore($can + ['integration_id' => $id, 'currency_list' => json_encode([trim(Settings::currency())])]);
        }
        $callback = $this->callbacks->newSecret($id);
        $secret = $providerCode === 'STANDARD' ? ['result_secret' => $this->results->newSecret($id)] : [];
        // A test connection works at once, with the built-in betting site. A real one waits for the address of the real site.
        if ($environment === 'SANDBOX' && $can !== null) {
            $this->status($id, 'ENABLED', 'test connection');
        }
        Trail::audit('integration.created', 'tenant_provider_integrations', $id, null, ['provider' => $providerCode, 'environment' => $environment]);

        return ['id' => $id, 'callback' => $callback] + $secret;
    }

    public function status(int $id, string $to, string $reason): void
    {
        $i = T::find('tenant_provider_integrations', $id);
        if (! in_array($to, ['ENABLED', 'DISABLED'], true) || $i->status === $to) {
            throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $i->status]);
        }
        if ($to === 'ENABLED' && ! DB::table('provider_capabilities')->where('integration_id', $id)->exists()) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'What this provider can do has not been certified yet.');
        }
        if ($to === 'ENABLED' && $i->environment === 'PRODUCTION' && DB::table('provider_definitions')->where(['id' => $i->provider_id, 'code' => 'STANDARD'])->exists() && ! isset(T::json($i->endpoint_config)['result_url'])) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'Save the address for results first.');
        }
        T::q('tenant_provider_integrations')->where('id', $id)->update(['status' => $to, 'updated_at' => DB::raw('now()')]);
        Trail::audit('integration.'.strtolower($to), 'tenant_provider_integrations', $id, ['status' => $i->status], ['status' => $to], $reason);
    }
}
