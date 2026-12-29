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
use Illuminate\Support\Facades\DB;

/** The betting site opens a session server-to-server; the player gets only its secret token inside the checkout link. */
final class CheckoutSessions
{
    public function __construct(private Integrations $integrations) {}

    /**
     * @param  array{direction: string, player_id: string, player_name: ?string, amount_policy: array<string, mixed>, currency: string, allowed_methods: ?list<string>, return_context: ?array<string, mixed>, payout_destination: ?array<string, mixed>, locale: ?string}  $in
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
        $this->integrations->assertOpen($this->integrations->get((int) $credential->integration_id), $in['direction']);
        if ($in['currency'] !== trim($tenant->operating_currency)) {
            throw DomainError::validation(['currency' => 'NOT_SUPPORTED']);
        }
        $policy = $this->policy($in['amount_policy'], $in['currency']);
        $codes = $in['allowed_methods'];
        $usable = Methods::query()->when($codes !== null, static fn ($q) => $q->whereIn('c.code', $codes))->get()->filter(static fn (object $m): bool => Methods::usable($m, $in['direction']));
        if ($usable->isEmpty()) {
            throw DomainError::validation(['allowed_methods' => 'NONE_AVAILABLE']);
        }
        if ($policy['type'] === 'FIXED') {
            $fits = false;
            $last = null;
            foreach ($usable as $m) {
                try {
                    Limits::assertBounds($in['direction'], $m, Money::parse($policy['amount'], $in['currency']));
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

        return Tx::run(static function () use ($credential, $in, $policy, $codes, $token): array {
            $id = T::insert('checkout_sessions', ['integration_id' => $credential->integration_id, 'api_credential_id' => $credential->id, 'session_token_hash' => hash('sha256', $token),
                'token_ref' => Ref::make('CS'), 'direction' => $in['direction'], 'player_ref_id' => Players::ref((int) $credential->integration_id, $in['player_id'], $in['player_name']),
                'amount_policy' => $policy, 'currency' => $in['currency'], 'allowed_methods' => $codes, 'locale' => 'en',
                'return_context' => ['client' => $in['return_context'] ?? [], 'payout_destination' => $in['payout_destination']],
                'expires_at' => DB::raw("now() + interval '".(int) config('lalapay.checkout_ttl_seconds')." seconds'")]);
            self::event($id, 'SESSION_CREATED', ['correlation_id' => Ctx::correlation()]);

            return ['session' => T::find('checkout_sessions', $id), 'token' => $token];
        });
    }

    /** Outside any company: the token itself says which company this is. */
    public static function byToken(string $token): object
    {
        if (preg_match('/^cs_[0-9a-f]{64}$/', $token) !== 1) {
            throw new DomainError('SESSION_INVALID');
        }

        return DB::table('checkout_sessions')->where('session_token_hash', hash('sha256', $token))->whereIn('status', ['ACTIVE', 'CONSUMED'])
            ->whereRaw("(expires_at > now() OR status = 'CONSUMED') AND created_at > now() - interval '2 days'")->first() ?? throw new DomainError('SESSION_INVALID');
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
