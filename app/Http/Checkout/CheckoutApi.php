<?php

declare(strict_types=1);

namespace App\Http\Checkout;

use App\Kernel\Errors\DomainError;
use App\Kernel\Http\In;
use App\Kernel\Money\Money;
use App\Kernel\Security\Vault;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\T;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Checkout\StatusMemory;
use App\Modules\Deposits\Deposits;
use App\Modules\Features\Features;
use App\Modules\Files\Files;
use App\Modules\Limits\Limits;
use App\Modules\Providers\Integrations;
use App\Modules\Tenancy\Branding;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\PublicStatus;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** What the player's payment window can do. Reload at any moment shows the true state. */
final class CheckoutApi
{
    public function session(Request $request): JsonResponse
    {
        $s = self::s($request);
        $cur = trim($s->currency);
        $policy = T::json($s->amount_policy);
        $codes = T::json($s->allowed_methods);
        // A deposit needs an agent with an account at that bank, so a bank without one is not offered.
        $served = $s->direction === 'DEPOSIT' ? Methods::withAgents() : null;
        $methods = Methods::query()->orderBy('m.sort_order')->get()->filter(static fn (object $m): bool => Methods::usable($m, $s->direction) && ($served === null || in_array((int) $m->id, $served, true)) && ($codes === [] || in_array($m->code, $codes, true)));
        $bounds = Limits::boundsOf($s->direction, $methods, $cur);
        $methods = $methods->map(static function (object $m) use ($bounds): array {
            [$min, $max] = $bounds[(int) $m->id];

            return ['code' => $m->code, 'name' => Methods::name($m), 'min' => $min?->wire(), 'max' => $max?->wire(), 'help' => $m->instructions];
        })->values()->all();
        $brand = Branding::wire();
        $options = T::json(T::q('tenant_iframe_configurations')->value('event_options'));
        // In the standard connection the betting site changes the balance itself, and our page may stand alone.
        $standard = Integrations::tellsResults(app(Integrations::class)->get((int) $s->integration_id));
        $rules = Settings::row();
        $picture = $rules->deposit_picture_required ? 'MUST' : (Features::on('deposit_proof_upload') ? 'MAY' : 'NO');

        return response()->json(['data' => ['session_ref' => $s->token_ref, 'direction' => $s->direction, 'status' => $s->status === 'ACTIVE' && strtotime($s->expires_at) <= time() ? 'EXPIRED' : $s->status, 'closed_by' => $s->closed_by, 'expires_at' => Ref::iso($s->expires_at), 'server_time' => Ref::iso(now()->toIso8601String()),
            'player_id' => T::find('player_refs', (int) $s->player_ref_id)->provider_player_id, 'order_number' => $s->provider_intent_id === null ? null : T::find('provider_intents', (int) $s->provider_intent_id)->provider_intent_reference, 'return_url' => $s->return_url, 'site_keeps_balance' => $standard,
            'amount' => ['type' => $policy['type']] + array_map(static fn (string $a): array => ['amount' => $a, 'currency' => $cur], array_diff_key($policy, ['type' => 1])),
            'currency' => $cur, 'methods' => $methods, 'proof' => ['code' => $rules->deposit_code_required, 'picture' => $picture], 'brand' => array_intersect_key($brand, array_flip(['brand_name', 'primary_logo_url', 'primary_color', 'accent_color', 'background_color', 'text_color', 'support_telegram_link', 'support_phone', 'support_email'])),
            'origins' => T::q('iframe_allowed_origins')->pluck('origin')->all(), 'direct_open' => $standard || ($options['direct_open'] ?? false), 'transaction' => $this->transactionOf($s)]]);
    }

    public function createDeposit(Request $request, Deposits $deposits): JsonResponse
    {
        $s = $this->side($request, 'DEPOSIT');
        $in = In::take($request, ['method' => 'required|string|max:40', 'amount' => 'nullable|array']);
        $deposits->create($s, CheckoutSessions::amount($s, $in['amount']), $this->method($s, $in['method']));

        return $this->answer($s, 201);
    }

    public function submitPayment(Request $request, Deposits $deposits): JsonResponse
    {
        $s = $this->side($request, 'DEPOSIT');
        $in = In::take($request, ['reference' => 'nullable|string|min:4|max:100', 'proof_upload_id' => 'nullable|string|max:60']);
        $deposits->submitPayment($s, $in['reference'], Files::owned($in['proof_upload_id'], 'DEPOSIT_PROOF', 'PLAYER', (int) $s->id));

        return $this->answer($s);
    }

    public function upload(Request $request, Files $files): JsonResponse
    {
        $s = $this->side($request, 'DEPOSIT');
        if (! Settings::row()->deposit_picture_required) {
            Features::need('deposit_proof_upload');
        }
        $in = In::take($request, ['file' => 'required|file']);
        $f = $files->store($in['file'], 'DEPOSIT_PROOF', 'PLAYER', (int) $s->id);

        return response()->json(['data' => ['ref' => $f->public_ref]], 201);
    }

    public function createWithdrawal(Request $request, Withdrawals $withdrawals): JsonResponse
    {
        $s = $this->side($request, 'WITHDRAWAL');
        $in = In::take($request, ['method' => 'required|string|max:40', 'amount' => 'nullable|array', 'number' => 'required|string|max:60', 'holder' => 'required|string|min:2|max:120', 'details_checked' => 'required|accepted']);
        $m = $this->method($s, $in['method']);
        Methods::assertAccountNumber($m, $in['number'], 'number');
        $withdrawals->create($s, CheckoutSessions::amount($s, $in['amount']), $m, ['number' => trim($in['number']), 'holder' => trim($in['holder']), 'source' => 'PLAYER_ENTERED']);

        return $this->answer($s, 201);
    }

    public function cancel(Request $request, Withdrawals $withdrawals): JsonResponse
    {
        $s = $this->side($request, 'WITHDRAWAL');
        $withdrawals->cancelByPlayer($s);

        return $this->answer($s);
    }

    /** The player pressed X before anything started. */
    public function close(Request $request, CheckoutSessions $sessions): JsonResponse
    {
        $s = self::s($request);
        // A page with a wallet behind it took nothing, so it stays open until its time ends, as before.
        if (Integrations::tellsResults(app(Integrations::class)->get((int) $s->integration_id))) {
            $sessions->close((int) $s->id, 'PLAYER');
        }

        return response()->json(['data' => ['status' => T::find('checkout_sessions', (int) $s->id)->status]]);
    }

    public function transaction(Request $request): JsonResponse
    {
        $kept = $request->attributes->get('kept');
        if ($kept !== null) {
            return self::reply(StatusMemory::open($kept, app(StringEncrypter::class)));
        }
        $s = self::s($request);
        $mark = StatusMemory::mark((int) $s->id);
        [$t, $pace] = $this->read($s);
        if ($t === null) {
            return self::reply(null);
        }
        StatusMemory::keep($s, (string) $request->bearerToken(), $mark, $t, $pace);

        return self::reply(StatusMemory::now($t, $pace));
    }

    private function answer(object $s, int $status = 200): JsonResponse
    {
        return self::reply($this->transactionOf($s), $status);
    }

    /** @param array<string, mixed>|null $t */
    private static function reply(?array $t, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $t], $status, ['X-Poll-After' => (string) ($t['poll_after'] ?? 5)]);
    }

    /** @return array<string, mixed>|null */
    private function transactionOf(object $s): ?array
    {
        [$t, $pace] = $this->read($s);

        return $t === null ? null : StatusMemory::now($t, $pace);
    }

    /** @return array{?array<string, mixed>, array{kind: string, state: string, changed: int, ends: ?int}} what is true now, and how fast it can change */
    private function read(object $s): array
    {
        $deposit = $s->direction === 'DEPOSIT';
        $x = T::q($deposit ? 'deposit_requests' : 'withdrawal_requests')->where('checkout_session_id', $s->id)->first();
        if ($x === null) {
            return [null, ['kind' => $s->direction, 'state' => '', 'changed' => time(), 'ends' => null]];
        }
        $pace = ['kind' => $s->direction, 'state' => $x->status, 'changed' => (int) strtotime($x->updated_at), 'ends' => $x->status === 'AWAITING_PAYMENT' ? (int) strtotime($x->expiry_at) : null];
        $m = Methods::byId((int) $x->payment_method_id);
        $cur = trim($x->currency);
        $state = $deposit ? PublicStatus::deposit($x->status) : PublicStatus::withdrawal($x->status);
        $out = ['reference' => $x->reference, 'status' => $state, 'amount' => Money::db($deposit ? $x->requested_amount : $x->amount, $cur)->wire(), 'method' => ['code' => $m->code, 'name' => Methods::name($m)], 'version' => (int) $x->version, 'created_at' => Ref::iso($x->created_at), 'updated_at' => Ref::iso($x->updated_at),
            'final' => $x->finalized_at !== null];
        if (! $deposit) {
            $d = T::q('withdrawal_payout_destination_snapshots')->where('withdrawal_id', $x->id)->first();

            return [$out + ['destination' => ['number' => $d->destination_masked, 'holder' => $d->holder_name], 'cancellable' => in_array($x->status, ['PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED'], true) && Features::on('player_withdrawal_cancel'),
                'ended_because' => match (true) {
                    $x->status === 'HOLD_FAILED' => 'HOLD_FAILED', $x->status !== 'CANCELLED' => null, $x->cancel_origin === 'PLAYER' => 'PLAYER',
                    default => T::q('withdrawal_reason_snapshots')->where('withdrawal_id', $x->id)->orderByDesc('id')->value('category') === 'PLAYER_DETAILS' ? 'DETAILS' : 'UNAVAILABLE'
                }], $pace];
        }
        $out['confirmed_amount'] = $x->confirmed_amount === null ? null : Money::db($x->confirmed_amount, $cur)->wire();
        $out['ended_because'] = match ($x->status) {
            'NO_AGENT_AVAILABLE' => 'NO_AGENT', 'FAILED_PROVIDER' => 'SITE_REFUSED', default => null
        };
        if ($x->status === 'AWAITING_PAYMENT') {
            $snap = T::q('deposit_payment_account_snapshots')->where('deposit_id', $x->id)->first();
            $out['pay_to'] = ['holder' => $snap->account_holder, 'number' => $snap->pii_vault_id === null ? $snap->account_number_masked : app(Vault::class)->get((int) $snap->pii_vault_id), 'expires_at' => Ref::iso($x->expiry_at), 'help' => $m->instructions];
        }

        return [$out, $pace];
    }

    private function method(object $s, string $code): object
    {
        $allowed = T::json($s->allowed_methods);
        if ($allowed !== [] && ! in_array($code, $allowed, true)) {
            T::q('checkout_sessions')->where('id', $s->id)->increment('tamper_count');
            throw DomainError::validation(['method' => 'UNKNOWN']);
        }

        return Methods::byCode($code);
    }

    private function side(Request $request, string $direction): object
    {
        $s = self::s($request);
        if ($s->direction !== $direction) {
            throw DomainError::notFound();
        }

        return $s;
    }

    private static function s(Request $request): object
    {
        return $request->attributes->get('checkout');
    }
}
