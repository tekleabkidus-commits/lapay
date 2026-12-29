<?php

declare(strict_types=1);

namespace App\Http\Office;

use App\Http\Provider\ProviderApi;
use App\Kernel\Errors\DomainError;
use App\Kernel\Http\In;
use App\Kernel\Http\Page;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Authorization\Access;
use App\Modules\Callbacks\Callbacks;
use App\Modules\Checkout\Credentials;
use App\Modules\Providers\Executor;
use App\Modules\Providers\Integrations;
use App\Modules\Providers\Setup;
use App\Modules\Providers\Standard\ResultAddress;
use App\Modules\Providers\Standard\ResultMessages;
use App\Modules\Sandbox\Sandbox;
use App\Modules\Tenancy\Settings;
use App\Modules\Webhooks\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Keys, webhooks, logs and test tools. The back office and the developer portal use the same doors. */
final class OfficeConnect
{
    public function list(): JsonResponse
    {
        $api = rtrim((string) (config('lalapay.urls.api') ?: config('lalapay.urls.app')), '/');
        $rows = T::q('tenant_provider_integrations as i')->join('provider_definitions as p', 'p.id', '=', 'i.provider_id')->leftJoin('provider_capabilities as c', 'c.integration_id', '=', 'i.id')->orderBy('i.id')
            ->get(['i.*', 'p.code', 'p.display_name', 'p.integration_pattern', 'c.withdrawal_mode', 'c.supports_status_lookup', 'c.supports_player_lookup', 'c.hold_lifetime_seconds', 'c.emits_credit_reversal_events', 'c.emits_hold_revocation_events', 'c.native_idempotency']);

        return response()->json(['data' => ['test_company' => (bool) Settings::tenant()->is_demo, 'slug' => Settings::tenant()->slug, 'api_url' => $api.'/v1', 'origins' => T::q('iframe_allowed_origins')->orderBy('origin')->pluck('origin')->all(), 'event_types' => array_values(array_unique(Webhooks::MAP)),
            'integrations' => $rows->map(static function (object $i) use ($api): array {
                $config = T::json($i->endpoint_config);

                return ['id' => (int) $i->id, 'provider' => ['code' => $i->code, 'name' => $i->display_name], 'environment' => $i->environment, 'status' => $i->status, 'circuit' => $i->circuit_state, 'callback_url' => isset($config['public_ref']) ? $api.'/v1/callbacks/'.$config['public_ref'] : null, 'has_callback_secret' => isset($config['callback_secret_ref']),
                    'capabilities' => ['withdrawal_mode' => $i->withdrawal_mode, 'status_lookup' => $i->supports_status_lookup, 'player_lookup' => $i->supports_player_lookup, 'hold_seconds' => $i->hold_lifetime_seconds, 'reports_reversals' => $i->emits_credit_reversal_events, 'reports_lost_holds' => $i->emits_hold_revocation_events, 'idempotency' => $i->native_idempotency],
                    // The standard connection is told the result; a connection with a wallet is asked to hold and add money.
                    'results' => Integrations::tellsResults($i) ? ['url' => $config['result_url'] ?? null, 'trying' => T::q('provider_operations')->where('integration_id', $i->id)->where('status', 'AMBIGUOUS')->count()] : null,
                    'keys' => Credentials::list((int) $i->id), 'webhooks' => Webhooks::endpoints((int) $i->id)];
            })]]);
    }

    public function status(Request $request, Setup $setup, int $id): JsonResponse
    {
        $in = In::take($request, ['on' => 'required|boolean', 'reason' => 'required|string|min:5|max:500']);
        if ($in['on']) {
            app(Access::class)->need('integrations.edit');
        }
        $setup->status($id, $in['on'] ? 'ENABLED' : 'DISABLED', $in['reason']);

        return $this->list();
    }

    /** The secret is in this answer and never again. */
    public function newKey(Request $request, Credentials $credentials, int $id): JsonResponse
    {
        $in = In::take($request, ['replaces' => 'nullable|integer']);
        if ($in['replaces'] === null && T::q('api_credentials')->where(['integration_id' => $id, 'status' => 'ACTIVE'])->whereNull('overlap_until')->exists()) {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'There is a key already. Replace it instead.');
        }

        return self::secret($credentials->issue($id, $in['replaces'] === null ? null : (int) $in['replaces']));
    }

    public function revokeKey(Credentials $credentials, int $id): JsonResponse
    {
        $credentials->revoke($id);

        return $this->list();
    }

    public function newCallbackSecret(Callbacks $callbacks, int $id): JsonResponse
    {
        return self::secret(['secret' => $callbacks->newSecret($id)['secret']]);
    }

    public function newResultSecret(ResultAddress $results, int $id): JsonResponse
    {
        return self::secret(['secret' => $results->newSecret($id)]);
    }

    /** Sends two test messages first; see ResultAddress. */
    public function resultAddress(Request $request, ResultAddress $results, int $id): JsonResponse
    {
        $url = trim((string) In::take($request, ['url' => 'nullable|string|max:500'])['url']);
        $results->change($id, $url === '' ? null : $url);

        return $this->list();
    }

    /** Every result message of this connection, with what the betting site said. */
    public function results(Request $request, int $id): JsonResponse
    {
        $in = In::take($request, ['q' => 'nullable|string|max:60', 'state' => 'nullable|in:ACCEPTED,REFUSED,TRYING']);
        $q = T::q('provider_operations')->where('integration_id', T::find('tenant_provider_integrations', $id)->id)->where('operation_type', '<>', 'holdWithdrawal')
            ->when($in['q'] !== null, static fn ($q) => $q->where('transaction_ref', strtoupper($in['q'])))
            ->when($in['state'] !== null, static fn ($q) => $q->whereIn('status', ['ACCEPTED' => ['SUCCESS'], 'REFUSED' => ['FAILED'], 'TRYING' => ['PENDING', 'IN_FLIGHT', 'AMBIGUOUS']][$in['state']]));

        return response()->json(Page::of($q, $request, static fn (object $o): array => ['id' => (int) $o->id, 'reference' => $o->transaction_ref, 'message' => ResultMessages::for($o), 'delivery' => ResultMessages::delivery($o), 'can_send_again' => $o->status === 'AMBIGUOUS' || ($o->status === 'FAILED' && $o->operation_type === 'reportPaymentResult'), 'next_try_at' => Ref::iso($o->next_attempt_at), 'at' => Ref::iso($o->created_at)]));
    }

    /** Try a waiting message now instead of at its next turn. A refused "no money" message can be sent again too, after the site was repaired. */
    public function resultAgain(Executor $executor, int $id, int $message): JsonResponse
    {
        $one = static fn () => T::q('provider_operations')->where(['id' => $message, 'integration_id' => $id]);
        $one()->where(['status' => 'FAILED', 'operation_type' => 'reportPaymentResult'])->update(['status' => 'AMBIGUOUS', 'next_attempt_at' => DB::raw('now()'), 'updated_at' => DB::raw('now()')]);
        $o = $one()->where('status', 'AMBIGUOUS')->first() ?? throw DomainError::because('INVALID_STATE_TRANSITION', 'This message is not waiting any more.');
        $executor->recover((int) $o->id);

        return response()->json(['data' => ResultMessages::delivery(T::find('provider_operations', (int) $o->id))]);
    }

    public function addWebhook(Request $request, Webhooks $webhooks, int $id): JsonResponse
    {
        $in = In::take($request, ['url' => 'required|string|max:500', 'event_types' => 'nullable|array|max:30', 'event_types.*' => 'string|max:60']);

        return self::secret(['secret' => $webhooks->register($id, $in['url'], $in['event_types'] ?? [])['secret']]);
    }

    public function newWebhookSecret(Webhooks $webhooks, int $id): JsonResponse
    {
        return self::secret(['secret' => $webhooks->rotateSecret($id)]);
    }

    public function webhookStatus(Request $request, Webhooks $webhooks, int $id): JsonResponse
    {
        $webhooks->setActive($id, (bool) In::take($request, ['on' => 'required|boolean'])['on']);

        return $this->list();
    }

    public function webhookLog(Request $request): JsonResponse
    {
        $in = In::take($request, ['q' => 'nullable|string|max:80', 'result' => 'nullable|in:PENDING,DELIVERED,EXHAUSTED', 'event_id' => 'nullable|uuid']);
        $q = Webhooks::log()->when($in['q'] !== null, static fn ($q) => $q->where(static fn ($x) => $x->where('v.resource_ref', strtoupper($in['q']))->orWhere('v.event_type', strtolower($in['q']))))->when($in['result'] !== null, static fn ($q) => $q->where('d.final_state', $in['result']))->when($in['event_id'] !== null, static fn ($q) => $q->where('d.event_id', $in['event_id']));

        return response()->json(Page::of($q, $request, static fn (object $d): array => Webhooks::logWire($d), 'd.id'));
    }

    public function redeliver(Request $request, Webhooks $webhooks): JsonResponse
    {
        return response()->json(['data' => ['queued' => $webhooks->redeliver(In::take($request, ['event_id' => 'required|uuid'])['event_id'])]]);
    }

    public function logs(Request $request): JsonResponse
    {
        $in = In::take($request, ['q' => 'nullable|string|max:120', 'only_errors' => 'nullable|in:0,1', 'direction' => 'nullable|in:INBOUND,OUTBOUND']);
        $q = DB::table('api_logs')->where('tenant_id', Ctx::tenant())->when($in['only_errors'] === '1', static fn ($q) => $q->where('status_code', '>=', 400))->when($in['direction'] !== null, static fn ($q) => $q->where('direction', $in['direction']))
            ->when($in['q'] !== null, static fn ($q) => $q->where(static fn ($x) => $x->where('correlation_id', $in['q'])->orWhereRaw('surface ILIKE ?', ['%'.addcslashes($in['q'], '%_\\').'%'])));

        return response()->json(Page::of($q, $request, static fn (object $l): array => ['id' => (int) $l->id, 'direction' => $l->direction, 'call' => $l->surface, 'http_status' => $l->status_code, 'took_ms' => $l->duration_ms, 'request' => json_decode($l->request ?? 'null', true), 'response' => json_decode($l->response ?? 'null', true), 'correlation_id' => $l->correlation_id, 'at' => Ref::iso($l->occurred_at)]));
    }

    // ----- test tools ----------------------------------------------------------------------------------------------

    public function flows(Sandbox $sandbox, int $id): JsonResponse
    {
        Sandbox::assertTest();
        $flows = $sandbox->flows($id);
        $w = DB::table('sim_wallets')->where('integration_id', T::find('tenant_provider_integrations', $id)->id)->where('player_id', 'not like', 'SBX-FLOW-%')->orderBy('player_id')->limit(100)->get();
        $ops = DB::table('sim_wallet_operations')->where('integration_id', $id)->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => ['flows' => array_map(static fn (string $k, array $f): array => ['key' => $k, 'title' => $f[0], 'direction' => $f[1], 'amount' => $f[2], 'what' => $f[3]], array_keys($flows), $flows),
            'wallets' => $w->map(static fn (object $x): array => ['player' => $x->player_id, 'name' => $x->display_name, 'balance' => $x->balance, 'held' => $x->held]), 'calls' => $ops->map(static fn (object $o): array => ['operation' => $o->operation, 'reference' => $o->our_reference, 'player' => $o->player_id, 'amount' => $o->amount, 'result' => $o->result, 'calls' => (int) $o->calls, 'at' => Ref::iso($o->created_at)])]]);
    }

    public function play(Request $request, Sandbox $sandbox, int $id): JsonResponse
    {
        return response()->json(['data' => $sandbox->play($id, In::take($request, ['flow' => 'required|string|max:60'])['flow'])]);
    }

    public function testSession(Request $request, Sandbox $sandbox, int $id): JsonResponse
    {
        $in = In::take($request, ['direction' => 'required|in:DEPOSIT,WITHDRAWAL', 'amount' => 'required|array', 'player' => 'nullable|string|max:60|regex:/^[A-Za-z0-9._-]+$/']);
        $s = $sandbox->session($id, $in['direction'], Money::parse($in['amount'], trim(Settings::currency()))->amount, $in['player'] ?? 'SBX-PLAYER-OK');

        return response()->json(['data' => ['session_ref' => $s['session']->token_ref, 'url' => ProviderApi::checkoutUrl((string) $s['token'])]], 201);
    }

    public function simulateCallback(Request $request, Sandbox $sandbox, int $id): JsonResponse
    {
        $in = In::take($request, ['event_type' => 'required|in:player_credit.reversed,withdrawal_hold.revoked', 'reference' => 'required|string|max:40', 'amount' => 'nullable|string|max:30']);

        return response()->json(['data' => ['result' => $sandbox->callback($id, $in['event_type'], $in['reference'], $in['amount'])]]);
    }

    public function reset(Sandbox $sandbox, int $id): JsonResponse
    {
        $sandbox->reset($id);

        return $this->flows($sandbox, $id);
    }

    /** @param array<string, string> $data */
    private static function secret(array $data): JsonResponse
    {
        return response()->json(['data' => $data], 201, ['Cache-Control' => 'no-store, private']);
    }
}
