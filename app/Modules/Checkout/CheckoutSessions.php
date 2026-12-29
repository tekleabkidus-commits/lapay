<?php

declare(strict_types=1);

namespace App\Modules\Checkout;

use App\Kernel\Errors\DomainError;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Limits\Limits;
use App\Modules\Providers\Integrations;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** The betting site opens a session server-to-server; the player gets only its secret token inside the checkout link. */
final class CheckoutSessions
{
    public function __construct(private Integrations $integrations) {}

    /**
     * One order number of the betting site, one session, for ever. The same request again gets the same session back.
     *
     * @param  array{direction: string, player_id: string, player_name: ?string, amount_policy: array<string, mixed>, currency: string, allowed_methods: ?list<string>, return_context: ?array<string, mixed>, payout_destination: ?array<string, mixed>, locale: ?string, return_url?: ?string}  $in
     * @return array{session: object, token: ?string, again: bool} the token is null when the page can no longer be opened
     */
    public function open(object $credential, array $in, ?string $order): array
    {
        if ($order === null && Integrations::tellsResults($this->integrations->get((int) $credential->integration_id))) {
            throw DomainError::validation(['provider_intent_reference' => 'REQUIRED']);
        }
        $hash = Ref::hash($in);

        return Tx::run(function () use ($credential, $in, $order, $hash): array {
            if ($order !== null) {
                Tx::advisory('intent:'.$credential->integration_id.':'.$order);
                $old = $this->ofOrder((int) $credential->integration_id, $order);
                if ($old !== null) {
                    if ($old->request_hash !== $hash) {
                        throw DomainError::because('EXTERNAL_REFERENCE_ALREADY_USED', 'provider_intent_reference was used with other values');
                    }

                    return ['session' => $old, 'token' => $old->status === 'ACTIVE' && strtotime($old->expires_at) > time() ? Crypt::decryptString(T::json($old->return_context)['sealed_token']) : null, 'again' => true];
                }
            }
            $new = $this->create($credential, $in);
            $id = (int) $new['session']->id;
            $set = ['request_hash' => $hash];
            if ($order !== null) {
                $set['provider_intent_id'] = T::insert('provider_intents', ['integration_id' => $credential->integration_id, 'provider_intent_reference' => $order, 'bound_resource_type' => 'CHECKOUT_SESSION', 'bound_resource_id' => $id]);
                // Kept sealed only so that the identical request can be answered with the same address again.
                $set['return_context'] = json_encode(T::json($new['session']->return_context) + ['sealed_token' => Crypt::encryptString($new['token'])]);
            }
            T::q('checkout_sessions')->where('id', $id)->update($set);

            return ['session' => T::find('checkout_sessions', $id), 'token' => $new['token'], 'again' => false];
        });
    }

    /** The session behind an order number of the betting site. */
    public function ofOrder(int $integrationId, string $order): ?object
    {
        $intent = T::q('provider_intents')->where(['integration_id' => $integrationId, 'provider_intent_reference' => $order])->first();

        return $intent === null ? null : T::find('checkout_sessions', (int) $intent->bound_resource_id);
    }

    /**
     * Ends a page that nobody used. In the standard connection the betting site gets the result, so it closes its order and gives
     * a taken balance back.
     *
     * @param  'PLAYER'|'SITE'|'TIME'|'KEY'  $by
     */
    public function close(int $sessionId, string $by): bool
    {
        return Tx::run(function () use ($sessionId, $by): bool {
            $q = T::q('checkout_sessions')->where('id', $sessionId)->where('status', 'ACTIVE');
            if ($by === 'TIME') {
                $q->whereRaw('expires_at <= now()');
            }
            if ($q->update(['status' => $by === 'TIME' ? 'EXPIRED' : 'REVOKED']) !== 1) {
                return false;
            }
            $s = T::find('checkout_sessions', $sessionId);
            if ($this->integrations->report((int) $s->integration_id, $s->token_ref, (int) $s->player_ref_id, T::json($s->amount_policy)['amount'] ?? null, trim($s->currency))) {
                T::q('checkout_sessions')->where('id', $sessionId)->update(['closed_by' => $by]);
            }

            return true;
        });
    }

    /**
     * @param  array{direction: string, player_id: string, player_name: ?string, amount_policy: array<string, mixed>, currency: string, allowed_methods: ?list<string>, return_context: ?array<string, mixed>, payout_destination: ?array<string, mixed>, locale: ?string, return_url?: ?string}  $in
     * @return array{session: object, token: string}
     */
    public function create(object $credential, array $in): array
    {
        $tenant = Settings::tenant();
        if ($tenant->status !== 'ACTIVE') {
            throw DomainError::because('SERVICE_UNAVAILABLE', 'company not active');
        }
        if ($tenant->limits_confirmed_at === null) {
            throw new DomainError('LIMITS_NOT_CONFIRMED');
        }
        $integration = $this->integrations->get((int) $credential->integration_id);
        $this->integrations->assertOpen($integration, $in['direction']);
        if ($in['currency'] !== trim($tenant->operating_currency)) {
            throw DomainError::validation(['currency' => 'NOT_SUPPORTED']);
        }
        $policy = $this->policy($in['amount_policy'], $in['currency']);
        $standardOut = Integrations::tellsResults($integration) && $in['direction'] === 'WITHDRAWAL';
        if ($standardOut && $policy['type'] !== 'FIXED') {
            // The betting site has already taken this money, so the amount cannot be open.
            throw DomainError::validation(['amount_policy.type' => 'FIXED_FOR_WITHDRAWAL']);
        }
        $return = self::returnAddress($in['return_url'] ?? null);
        $codes = $in['allowed_methods'];
        $usable = Methods::query()->when($codes !== null, static fn ($q) => $q->whereIn('c.code', $codes))->get()->filter(static fn (object $m): bool => Methods::usable($m, $in['direction']));
        if ($usable->isEmpty()) {
            throw DomainError::validation(['allowed_methods' => 'NONE_AVAILABLE']);
        }
        if ($policy['type'] === 'FIXED') {
            $fits = false;
            $last = null;
            $amount = Money::parse($policy['amount'], $in['currency']);
            foreach (Limits::boundsOf($in['direction'], $usable, $in['currency']) as $bounds) {
                try {
                    Limits::assertWithin($in['direction'], $bounds, $amount);
                    $fits = true;
                } catch (DomainError $e) {
                    $last = $e;
                }
            }
            if (! $fits && $last !== null) {
                throw $last;
            }
        }
        $token = 'cs_'.bin2hex(random_bytes(32));

        $seconds = (int) config($standardOut ? 'lalapay.withdrawal_page_seconds' : 'lalapay.checkout_ttl_seconds');

        return Tx::run(static function () use ($credential, $in, $policy, $codes, $token, $return, $seconds): array {
            $id = T::insert('checkout_sessions', ['integration_id' => $credential->integration_id, 'api_credential_id' => $credential->id, 'session_token_hash' => hash('sha256', $token),
                'token_ref' => Ref::make('CS'), 'direction' => $in['direction'], 'player_ref_id' => Players::ref((int) $credential->integration_id, $in['player_id'], $in['player_name']),
                'amount_policy' => $policy, 'currency' => $in['currency'], 'allowed_methods' => $codes, 'locale' => 'en',
                'return_context' => ['client' => $in['return_context'] ?? [], 'payout_destination' => $in['payout_destination']],
                'return_url' => $return, 'expires_at' => DB::raw("now() + interval '$seconds seconds'")]);
            self::event($id, 'SESSION_CREATED', ['correlation_id' => Ctx::correlation()]);

            return ['session' => T::find('checkout_sessions', $id), 'token' => $token];
        });
    }

    /**
     * Outside any company: the token itself says which company this is. For reading only, a page that has ended can still be opened
     * for two days, so a player who reloads sees what happened.
     */
    public static function byToken(string $token, bool $read = false): object
    {
        if (preg_match('/^cs_[0-9a-f]{64}$/', $token) !== 1) {
            throw new DomainError('SESSION_INVALID');
        }
        $s = DB::table('checkout_sessions')->where('session_token_hash', hash('sha256', $token))->whereRaw("created_at > now() - interval '2 days'")->selectRaw('*, expires_at > now() AS open')->first();
        $ok = $s !== null && ($s->status === 'CONSUMED' || ($s->status === 'ACTIVE' && $s->open) || ($read && ($s->status === 'ACTIVE' ? self::standard((int) $s->integration_id) : in_array($s->closed_by, ['PLAYER', 'SITE', 'TIME'], true))));

        return $ok ? $s : throw new DomainError('SESSION_INVALID');
    }

    private static function standard(int $integrationId): bool
    {
        return DB::table('tenant_provider_integrations as i')->join('provider_definitions as p', 'p.id', '=', 'i.provider_id')->where(['i.id' => $integrationId, 'p.integration_pattern' => 'PSP_CALLBACK'])->exists();
    }

    /** Only a page of a website that Lala Pay saved for this company, so a stolen key cannot send players somewhere else. */
    private static function returnAddress(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $p = parse_url($url);
        if (strlen($url) > 2000 || filter_var($url, FILTER_VALIDATE_URL) === false || ! isset($p['scheme'], $p['host']) || isset($p['user']) || isset($p['pass'])) {
            throw DomainError::validation(['return_url' => 'FORMAT']);
        }
        $origin = strtolower($p['scheme'].'://'.$p['host']).(isset($p['port']) ? ':'.$p['port'] : '');
        if (! T::q('iframe_allowed_origins')->where('origin', $origin)->exists()) {
            throw DomainError::validation(['return_url' => 'WEBSITE_NOT_SAVED']);
        }

        return $url;
    }

    /** One session, one request. Called inside the creating transaction. */
    public static function consume(object $session): void
    {
        if (T::q('checkout_sessions')->where('id', $session->id)->where('status', 'ACTIVE')->whereRaw('expires_at > now()')->update(['status' => 'CONSUMED']) !== 1) {
            throw new DomainError('SESSION_INVALID');
        }
    }

    /** The amount a player may use under this session's rules; tampering is counted and refused. */
    public static function amount(object $session, mixed $given): Money
    {
        $p = T::json($session->amount_policy);
        $currency = trim($session->currency);
        if ($p['type'] === 'FIXED') {
            $fixed = Money::parse($p['amount'], $currency);
            if ($given !== null && ! Money::parse($given, $currency)->equals($fixed)) {
                T::q('checkout_sessions')->where('id', $session->id)->increment('tamper_count');
                throw DomainError::validation(['amount' => 'FIXED']);
            }

            return $fixed;
        }
        $m = Money::parse($given, $currency);
        if ($m->lt(Money::parse($p['min'], $currency)) || $m->gt(Money::parse($p['max'], $currency))) {
            throw DomainError::because('LIMIT_EXCEEDED', null, ['limit_key' => 'session_range', 'bound' => $m->lt(Money::parse($p['min'], $currency)) ? $p['min'] : $p['max']]);
        }

        return $m;
    }

    /** @param array<string, mixed> $meta */
    public static function event(int $sessionId, string $type, array $meta = []): void
    {
        T::put('checkout_events', ['session_id' => $sessionId, 'event_type' => $type, 'metadata' => $meta]);
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, string>
     */
    private function policy(array $p, string $currency): array
    {
        if (($p['type'] ?? null) === 'FIXED') {
            $m = Money::parse($p['amount'] ?? null, $currency);
            if (! $m->isPositive()) {
                throw DomainError::validation(['amount_policy.amount' => 'POSITIVE']);
            }

            return ['type' => 'FIXED', 'amount' => $m->amount];
        }
        $min = Money::parse($p['min'] ?? null, $currency);
        $max = Money::parse($p['max'] ?? null, $currency);
        if (! $min->isPositive() || $max->lt($min)) {
            throw DomainError::validation(['amount_policy' => 'RANGE']);
        }

        return ['type' => 'RANGE', 'min' => $min->amount, 'max' => $max->amount];
    }
}
