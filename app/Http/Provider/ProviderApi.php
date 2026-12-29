<?php

declare(strict_types=1);

namespace App\Http\Provider;

use App\Kernel\Errors\DomainError;
use App\Kernel\Financial\Tx;
use App\Kernel\Http\In;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\T;
use App\Modules\Callbacks\Callbacks;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Features\Features;
use App\Modules\Providers\Integrations;
use App\Modules\Statements\Statements;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\ProviderView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** The API betting sites build against. Its shape is fixed by the published OpenAPI file. */
final class ProviderApi
{
    public function createSession(Request $request, CheckoutSessions $sessions): JsonResponse
    {
        $c = $request->attributes->get('credential');
        $in = In::take($request, ['direction' => 'required|string|in:DEPOSIT,WITHDRAWAL', 'player' => 'required|array', 'player.provider_player_id' => 'required|string|max:100', 'player.display_name' => 'nullable|string|max:100',
            'amount_policy' => 'required|array', 'amount_policy.type' => 'required|string|in:FIXED,RANGE', 'amount_policy.amount' => 'required_if:amount_policy.type,FIXED|array', 'amount_policy.min' => 'required_if:amount_policy.type,RANGE|array', 'amount_policy.max' => 'required_if:amount_policy.type,RANGE|array',
            'methods' => 'nullable|array|max:50', 'methods.*' => 'string|max:40', 'locale' => 'nullable|string|max:10', 'provider_intent_reference' => 'nullable|string|min:1|max:200', 'return_context' => 'nullable|array']);
        if (strlen((string) json_encode($in['return_context'])) > 4096) {
            throw DomainError::validation(['return_context' => 'SIZE']);
        }
        $currency = trim(Settings::currency());
        $policy = ['type' => $in['amount_policy']['type']];
        foreach ($policy['type'] === 'FIXED' ? ['amount'] : ['min', 'max'] as $k) {
            $m = $in['amount_policy'][$k];
            if (($m['currency'] ?? null) !== $currency) {
                throw DomainError::validation(["amount_policy.$k.currency" => 'NOT_SUPPORTED']);
            }
            $policy[$k] = Money::parse($m['amount'] ?? null, $currency, "amount_policy.$k.amount")->amount;
        }
        $make = ['direction' => $in['direction'], 'player_id' => $in['player']['provider_player_id'], 'player_name' => $in['player']['display_name'] ?? null, 'amount_policy' => $policy, 'currency' => $currency, 'allowed_methods' => $in['methods'],
            'return_context' => $in['return_context'], 'payout_destination' => null, 'locale' => $in['locale']];
        $intent = $in['provider_intent_reference'];
        $hash = Ref::hash($make);
        $result = Tx::run(function () use ($c, $sessions, $make, $intent, $hash): array {
            if ($intent !== null) {
                Tx::advisory('intent:'.$c->integration_id.':'.$intent);
                $old = T::q('provider_intents')->where(['integration_id' => $c->integration_id, 'provider_intent_reference' => $intent])->first();
                if ($old !== null) {
                    $s = T::find('checkout_sessions', (int) $old->bound_resource_id);
                    if ($s->request_hash !== $hash) {
                        throw DomainError::because('EXTERNAL_REFERENCE_ALREADY_USED', 'provider_intent_reference was used with other values');
                    }

                    return ['session' => $s, 'token' => null];
                }
            }
            $new = $sessions->create($c, $make);
            $id = (int) $new['session']->id;
            $set = ['request_hash' => $hash];
            if ($intent !== null) {
                $set['provider_intent_id'] = T::insert('provider_intents', ['integration_id' => $c->integration_id, 'provider_intent_reference' => $intent, 'bound_resource_type' => 'CHECKOUT_SESSION', 'bound_resource_id' => $id]);
                // Kept sealed only so that the identical request can be answered with the same address again.
                $set['return_context'] = json_encode(T::json($new['session']->return_context) + ['sealed_token' => Crypt::encryptString($new['token'])]);
            }
            T::q('checkout_sessions')->where('id', $id)->update($set);

            return ['session' => T::find('checkout_sessions', $id), 'token' => $new['token']];
        });
        $s = $result['session'];
        $token = $result['token'];
        if ($token === null && $s->status === 'ACTIVE' && strtotime($s->expires_at) > time()) {
            $token = Crypt::decryptString(T::json($s->return_context)['sealed_token']);
        }
        $policyOut = ['type' => $policy['type']] + array_map(static fn (string $a): array => ['amount' => $a, 'currency' => $currency], array_diff_key($policy, ['type' => 1]));

        return response()->json(['session' => ['token' => $token, 'token_ref' => $s->token_ref, 'embed_url' => $token === null ? null : self::checkoutUrl($token), 'expires_at' => Ref::iso($s->expires_at), 'direction' => $s->direction, 'amount_policy' => $policyOut,
            'methods' => T::json($s->allowed_methods) ?: Methods::query()->orderBy('m.sort_order')->get()->filter(static fn (object $m): bool => Methods::usable($m, $s->direction))->pluck('code')->values()->all()]], 201);
    }

    /** The token travels after "#", so it is never sent to a server or written into a log. */
    public static function checkoutUrl(string $token): string
    {
        return rtrim((string) (config('lalapay.urls.checkout') ?: config('lalapay.urls.app')), '/').'/checkout/'.Settings::tenant()->slug.'#'.$token;
    }

    public function session(Request $request, string $ref): JsonResponse
    {
        return response()->json($this->state($this->mine($request, $ref)));
    }

    public function revoke(Request $request, string $ref): JsonResponse
    {
        $s = $this->mine($request, $ref);
        T::q('checkout_sessions')->where(['id' => $s->id, 'status' => 'ACTIVE'])->update(['status' => 'REVOKED']);

        return response()->json($this->state(T::find('checkout_sessions', (int) $s->id)));
    }

    public function transaction(Request $request, string $ref): JsonResponse
    {
        $kind = ['DP-' => 'DEPOSIT', 'WD-' => 'WITHDRAWAL', 'MD-' => 'MANUAL'][substr($ref, 0, 3)] ?? throw DomainError::notFound();
        $c = $request->attributes->get('credential');
        $x = ProviderView::query($kind)->where('x.reference', $ref)->where('x.integration_id', $c->integration_id)->first();
        if ($x === null || ($kind === 'MANUAL' && $x->status === 'DRAFT') || ($kind !== 'MANUAL' && ! in_array((int) $x->api_credential_id, ProviderView::family($c), true))) {
            throw DomainError::notFound();
        }

        return response()->json(ProviderView::status($x));
    }

    public function feed(Request $request, Statements $statements): JsonResponse
    {
        Features::need('tenant_reconciliation_feed');
        $in = In::take($request, ['finalized_from' => 'required|date', 'finalized_to' => 'nullable|date', 'direction' => 'nullable|string|in:DEPOSIT,WITHDRAWAL', 'cursor' => 'nullable|string|max:300', 'limit' => 'nullable|integer|min:1|max:200']);
        $utc = new \DateTimeZone('UTC');
        $from = new \DateTimeImmutable($in['finalized_from'], $utc);
        $to = new \DateTimeImmutable($in['finalized_to'] ?? 'now', $utc);
        if ($to <= $from || $to->getTimestamp() - $from->getTimestamp() > 31 * 86400) {
            throw DomainError::validation(['finalized_to' => 'WINDOW']);
        }

        return response()->json($statements->feed($request->attributes->get('credential'), $from->format('Y-m-d\TH:i:s.uP'), $to->format('Y-m-d\TH:i:s.uP'), $in['direction'], $in['cursor'], (int) ($in['limit'] ?? 100)));
    }

    public function statement(Request $request, Statements $statements, string $day): JsonResponse
    {
        Features::need('tenant_reconciliation_feed');
        $in = In::take($request, ['cursor' => 'nullable|string|max:300', 'limit' => 'nullable|integer|min:1|max:200']);
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($d === false || $d->format('Y-m-d') !== $day) {
            throw DomainError::validation(['day' => 'FORMAT']);
        }

        return response()->json($statements->day($request->attributes->get('credential'), $day, $in['cursor'], (int) ($in['limit'] ?? 100)));
    }

    public function health(Request $request, Integrations $integrations): JsonResponse
    {
        $c = $request->attributes->get('credential');
        $i = $integrations->get((int) $c->integration_id);
        $wait = (int) DB::selectOne('SELECT coalesce(extract(epoch FROM now() - min(received_at)), 0) AS s FROM inbound_provider_callbacks WHERE integration_id = ? AND processed_at IS NULL', [$i->id])->s;

        return response()->json(['integration_status' => match (true) {
            ! in_array($i->status, ['ENABLED', 'CERTIFIED'], true) || Settings::tenant()->status !== 'ACTIVE' => 'PAUSED', $i->circuit_state !== 'CLOSED' => 'DEGRADED', default => 'OK'
        }, 'callback_lag_class' => $wait > 600 ? 'HIGH' : ($wait > 60 ? 'ELEVATED' : 'NORMAL')]);
    }

    public function callback(Request $request, Callbacks $callbacks, string $integration): JsonResponse
    {
        return response()->json(['received' => true, 'result' => $callbacks->receive($integration, $request->getContent(), $request->header('X-Timestamp'), $request->header('X-Signature'))]);
    }

    private function mine(Request $request, string $ref): object
    {
        $s = T::byRef('checkout_sessions', $ref, 'token_ref');
        if (! in_array((int) $s->api_credential_id, ProviderView::family($request->attributes->get('credential')), true)) {
            throw DomainError::notFound();
        }

        return $s;
    }

    /** @return array<string, mixed> */
    private function state(object $s): array
    {
        $x = ProviderView::query($s->direction)->where('x.checkout_session_id', $s->id)->first();
        $status = $s->status === 'ACTIVE' && strtotime($s->expires_at) <= time() ? 'EXPIRED' : $s->status;

        return ['token_ref' => $s->token_ref, 'status' => $status, 'expires_at' => Ref::iso($s->expires_at)] + ($x === null ? [] : ['transaction' => ProviderView::status($x)]);
    }
}
