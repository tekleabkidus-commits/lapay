<?php

declare(strict_types=1);

namespace App\Http\Provider;

use App\Kernel\Errors\DomainError;
use App\Kernel\Http\In;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\T;
use App\Modules\Callbacks\Callbacks;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Checkout\DirectWithdrawals;
use App\Modules\Features\Features;
use App\Modules\Files\Files;
use App\Modules\Limits\Limits;
use App\Modules\PaymentSearches\PaymentSearches;
use App\Modules\Providers\Integrations;
use App\Modules\Providers\Standard\ResultMessages;
use App\Modules\Statements\Statements;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\ProviderView;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** The API betting sites build against. Its shape is fixed by the published OpenAPI file. */
final class ProviderApi
{
    public function createSession(Request $request, CheckoutSessions $sessions): JsonResponse
    {
        $c = $request->attributes->get('credential');
        $in = In::take($request, ['direction' => 'required|string|in:DEPOSIT,WITHDRAWAL', 'player' => 'required|array', 'player.provider_player_id' => 'required|string|max:100', 'player.display_name' => 'nullable|string|max:100',
            'amount_policy' => 'required|array', 'amount_policy.type' => 'required|string|in:FIXED,RANGE', 'amount_policy.amount' => 'required_if:amount_policy.type,FIXED|array', 'amount_policy.min' => 'required_if:amount_policy.type,RANGE|array', 'amount_policy.max' => 'required_if:amount_policy.type,RANGE|array',
            'methods' => 'nullable|array|max:50', 'methods.*' => 'string|max:40', 'locale' => 'nullable|string|max:10', 'provider_intent_reference' => 'nullable|string|min:1|max:200', 'return_context' => 'nullable|array', 'return_url' => 'nullable|string|max:2000']);
        self::smallContext($in['return_context']);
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
            'return_context' => $in['return_context'], 'payout_destination' => null, 'locale' => $in['locale']] + ($in['return_url'] === null ? [] : ['return_url' => $in['return_url']]);
        ['session' => $s, 'token' => $token] = $sessions->open($c, $make, $in['provider_intent_reference']);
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

    public function revoke(Request $request, CheckoutSessions $sessions, string $ref): JsonResponse
    {
        $s = $this->mine($request, $ref);
        $sessions->close((int) $s->id, 'SITE');

        return response()->json($this->state(T::find('checkout_sessions', (int) $s->id)));
    }

    /** The betting site asked for the bank account in its own form. */
    public function createWithdrawal(Request $request, DirectWithdrawals $direct): JsonResponse
    {
        $c = $request->attributes->get('credential');
        $in = In::take($request, ['provider_intent_reference' => 'required|string|min:1|max:200', 'player' => 'required|array', 'player.provider_player_id' => 'required|string|max:100', 'player.display_name' => 'nullable|string|max:100', 'amount' => 'required|array',
            'method' => 'required|string|max:40', 'destination' => 'required|array', 'destination.account_number' => 'required|string|max:60', 'destination.account_holder' => 'required|string|min:2|max:120', 'return_context' => 'nullable|array']);
        self::smallContext($in['return_context']);
        $currency = trim(Settings::currency());
        if (($in['amount']['currency'] ?? null) !== $currency) {
            throw DomainError::validation(['amount.currency' => 'NOT_SUPPORTED']);
        }
        $s = $direct->create($c, $in['provider_intent_reference'], $in['player']['provider_player_id'], $in['player']['display_name'] ?? null, Money::parse($in['amount'], $currency), $in['method'], $in['destination']['account_number'], $in['destination']['account_holder'], $in['return_context']);

        return response()->json($this->state($s), 201);
    }

    /** The betting site stops a withdrawal for its player, as long as no agent has started to pay. */
    public function cancelWithdrawal(Request $request, Withdrawals $withdrawals, string $ref): JsonResponse
    {
        $w = T::byRef('withdrawal_requests', $ref);
        $s = T::find('checkout_sessions', (int) $w->checkout_session_id);
        $this->own($request, $s);
        $withdrawals->cancelByPlayer($s, true);

        return response()->json($this->state($s));
    }

    /** What happened to one order, asked with the betting site's own number. */
    public function order(Request $request, CheckoutSessions $sessions): JsonResponse
    {
        $in = In::take($request, ['provider_intent_reference' => 'required|string|max:200']);
        $s = $sessions->ofOrder((int) $request->attributes->get('credential')->integration_id, $in['provider_intent_reference']) ?? throw DomainError::notFound();
        $this->own($request, $s);

        return response()->json($this->state($s));
    }

    /** The banks a player can use now, with the smallest and largest amount. */
    public function methods(Request $request): JsonResponse
    {
        $in = In::take($request, ['direction' => 'required|string|in:DEPOSIT,WITHDRAWAL']);
        $cur = trim(Settings::currency());
        $served = $in['direction'] === 'DEPOSIT' ? Methods::withAgents() : null;
        $rows = Methods::query()->where('m.active', true)->where('c.active', true)->orderBy('m.sort_order')->get();
        $bounds = Limits::boundsOf($in['direction'], $rows, $cur);
        $rows = $rows->map(static function (object $m) use ($in, $bounds, $served): array {
            [$min, $max] = $bounds[(int) $m->id];

            return ['code' => $m->code, 'name' => Methods::name($m), 'available' => Methods::usable($m, $in['direction']) && ($served === null || in_array((int) $m->id, $served, true)), 'min' => $min?->wire(), 'max' => $max?->wire(), 'account_number_pattern' => $m->validation_regex];
        });

        return response()->json(['direction' => $in['direction'], 'currency' => $cur, 'methods' => $rows->values()->all()]);
    }

    public function searchPayment(Request $request, PaymentSearches $searches, CheckoutSessions $sessions, Files $files): JsonResponse
    {
        $c = $request->attributes->get('credential');
        $in = In::take($request, ['provider_intent_reference' => 'required_without:reference|nullable|string|max:200', 'reference' => 'nullable|string|max:40', 'external_reference' => 'nullable|string|min:4|max:100', 'note' => 'nullable|string|max:1000', 'pictures' => 'nullable|array|max:3', 'pictures.*' => 'string|max:2800000']);
        if ($in['reference'] !== null) {
            $d = T::byRef('deposit_requests', $in['reference']);
        } else {
            $s = $sessions->ofOrder((int) $c->integration_id, $in['provider_intent_reference']) ?? throw DomainError::notFound();
            $d = T::q('deposit_requests')->where('checkout_session_id', $s->id)->first() ?? throw DomainError::because('INVALID_STATE_TRANSITION', 'The player never started this payment, so there is nothing to search.');
        }
        $this->own($request, T::find('checkout_sessions', (int) $d->checkout_session_id));
        $p = $searches->running($d);
        if ($p === null) {
            if (($in['external_reference'] ?? '') === '' && ($in['pictures'] ?? []) === []) {
                throw DomainError::validation(['pictures' => 'REQUIRED'], 'Send the bank reference, a picture of the receipt, or both.');
            }
            $p = $searches->open($d, $in['external_reference'], $in['note'], array_map(static fn (string $x): int => self::picture($files, $x), array_values($in['pictures'] ?? [])));
        }

        return response()->json(PaymentSearches::published(PaymentSearches::query()->where('p.id', $p->id)->first() ?? throw DomainError::notFound()), 201);
    }

    public function paymentSearch(Request $request, string $ref): JsonResponse
    {
        $p = PaymentSearches::query()->where('p.reference', $ref)->first() ?? throw DomainError::notFound();
        $this->own($request, T::find('checkout_sessions', (int) T::byRef('deposit_requests', $p->deposit_reference)->checkout_session_id));

        return response()->json(PaymentSearches::published($p));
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
        $this->own($request, $s);

        return $s;
    }

    /** Only the key that opened a session, or one of the same family, may see it. */
    private function own(Request $request, object $session): void
    {
        if (! in_array((int) $session->api_credential_id, ProviderView::family($request->attributes->get('credential')), true)) {
            throw DomainError::notFound();
        }
    }

    /** @return array<string, mixed> */
    private function state(object $s): array
    {
        $x = ProviderView::query($s->direction)->where('x.checkout_session_id', $s->id)->first();
        $status = $s->status === 'ACTIVE' && strtotime($s->expires_at) <= time() ? 'EXPIRED' : $s->status;
        $order = $s->provider_intent_id === null ? null : T::find('provider_intents', (int) $s->provider_intent_id)->provider_intent_reference;

        return ['token_ref' => $s->token_ref, 'status' => $status, 'expires_at' => Ref::iso($s->expires_at)] + ($order === null ? [] : ['provider_intent_reference' => $order]) + ($x === null ? [] : ['transaction' => ProviderView::status($x)])
            + (Integrations::tellsResults(app(Integrations::class)->get((int) $s->integration_id)) ? ['result_message' => ResultMessages::last($s)] : []);
    }

    /** @param array<string, mixed>|null $context */
    private static function smallContext(?array $context): void
    {
        if (strlen((string) json_encode($context)) > 4096) {
            throw DomainError::validation(['return_context' => 'SIZE']);
        }
    }

    private static function picture(Files $files, string $base64): int
    {
        $bytes = base64_decode((string) preg_replace('#^data:image/[a-z]+;base64,#', '', $base64), true);
        if ($bytes === false || $bytes === '') {
            throw DomainError::validation(['pictures' => 'BASE64']);
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'lp');
        try {
            file_put_contents($path, $bytes);

            return (int) $files->store(new UploadedFile($path, 'receipt', null, null, true), 'DEPOSIT_PROOF', 'SYSTEM', null)->id;
        } finally {
            @unlink($path);
        }
    }
}
