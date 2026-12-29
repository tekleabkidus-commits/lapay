<?php

declare(strict_types=1);

namespace App\Modules\Limits;

use App\Kernel\Errors\DomainError;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Limits: agent value, else company value, else platform default; a value for one method beats a general one.
 * null = unlimited. Always computed from rows inside the deciding transaction, never from a counter that could drift.
 */
final class Limits
{
    public const COUNT_KEYS = ['daily_transaction_count', 'max_concurrent_requests', 'unpaid_request_capacity', 'manual_deposit_daily_count'];

    public const AMOUNT_KEYS = ['deposit_min', 'deposit_max', 'withdrawal_min', 'withdrawal_max', 'deposit_daily_amount', 'withdrawal_daily_amount', 'manual_deposit_max', 'manual_deposit_daily_amount'];

    /** @return string|int|null money string for amount keys, integer for count keys */
    public static function value(string $key, ?int $agentId = null, ?int $methodId = null): string|int|null
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT value, value_int FROM (
              SELECT value, value_int, 1 AS lvl, payment_method_id FROM agent_limit_overrides
                WHERE tenant_id = ? AND agent_id = ? AND limit_key = ? AND active AND (payment_method_id IS NULL OR payment_method_id = ?)
              UNION ALL
              SELECT value, value_int, 2, payment_method_id FROM tenant_limits
                WHERE tenant_id = ? AND limit_key = ? AND (payment_method_id IS NULL OR payment_method_id = ?)
            ) l ORDER BY lvl, payment_method_id NULLS LAST LIMIT 1
            SQL, [Ctx::tenant(), $agentId, $key, $methodId, Ctx::tenant(), $key, $methodId]);
        if (in_array($key, self::COUNT_KEYS, true)) {
            return $row?->value_int === null ? null : (int) $row->value_int;
        }

        return $row !== null ? $row->value : config("lalapay.limits.$key");
    }

    /**
     * The smallest and largest amount a player may ask for with this method.
     *
     * @return array{?Money, ?Money}
     */
    public static function bounds(string $direction, object $method, string $currency): array
    {
        return self::boundsOf($direction, [$method], $currency)[(int) $method->id];
    }

    /**
     * The same for many methods, with one question to the database.
     *
     * @param  iterable<object>  $methods
     * @return array<int, array{?Money, ?Money}> by method id
     */
    public static function boundsOf(string $direction, iterable $methods, string $currency): array
    {
        $prefix = strtolower($direction);
        $set = [];
        foreach (T::q('tenant_limits')->whereIn('limit_key', [$prefix.'_min', $prefix.'_max'])->get(['limit_key', 'value', 'payment_method_id']) as $l) {
            $set[$l->limit_key][$l->payment_method_id === null ? 0 : (int) $l->payment_method_id] = $l->value;
        }
        $out = [];
        foreach ($methods as $m) {
            // A value for one method comes before the value for all, and that before the platform's own.
            $of = static fn (string $key): mixed => array_key_exists((int) $m->id, $set[$key] ?? []) ? $set[$key][(int) $m->id] : (array_key_exists(0, $set[$key] ?? []) ? $set[$key][0] : config("lalapay.limits.$key"));
            $out[(int) $m->id] = self::strictest([$of($prefix.'_min'), $m->min_amount, $m->catalog_min ?? null], [$of($prefix.'_max'), $m->max_amount, $m->catalog_max ?? null], $currency);
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $min
     * @param  list<mixed>  $max
     * @return array{?Money, ?Money}
     */
    private static function strictest(array $min, array $max, string $currency): array
    {
        $pick = static function (array $values, int $sign) use ($currency): ?Money {
            $best = null;
            foreach ($values as $v) {
                if ($v !== null) {
                    $m = Money::db((string) $v, $currency);
                    $best = $best === null || $m->cmp($best) === $sign ? $m : $best;
                }
            }

            return $best;
        };

        return [$pick($min, 1), $pick($max, -1)];
    }

    public static function assertBounds(string $direction, object $method, Money $amount): void
    {
        self::assertWithin($direction, self::bounds($direction, $method, $amount->currency), $amount);
    }

    /** @param array{?Money, ?Money} $bounds */
    public static function assertWithin(string $direction, array $bounds, Money $amount): void
    {
        [$min, $max] = $bounds;
        if ($min !== null && $amount->lt($min)) {
            throw self::exceeded(strtolower($direction).'_min', $min->amount);
        }
        if ($max !== null && $amount->gt($max)) {
            throw self::exceeded(strtolower($direction).'_max', $max->amount);
        }
    }

    /** Agent limits for a new routed request. The caller holds the agent's account lock. Returns the key that refuses, or null. */
    public static function agentRefusal(string $direction, int $agentId, int $methodId, Money $amount, string $capDay): ?string
    {
        $prefix = strtolower($direction);
        $min = self::value($prefix.'_min', $agentId, $methodId);
        $max = self::value($prefix.'_max', $agentId, $methodId);
        if ($min !== null && $amount->lt(Money::db((string) $min, $amount->currency))) {
            return $prefix.'_min';
        }
        if ($max !== null && $amount->gt(Money::db((string) $max, $amount->currency))) {
            return $prefix.'_max';
        }
        $daily = self::value($prefix.'_daily_amount', $agentId, $methodId);
        if ($daily !== null && self::used($direction, $agentId, $capDay, $amount->currency)->plus($amount)->gt(Money::db((string) $daily, $amount->currency))) {
            return $prefix.'_daily_amount';
        }
        $count = self::value('daily_transaction_count', $agentId);
        if ($count !== null && self::countToday($agentId, $capDay) >= $count) {
            return 'daily_transaction_count';
        }
        $open = self::value('max_concurrent_requests', $agentId);
        if ($open !== null && self::openRequests($agentId) >= $open) {
            return 'max_concurrent_requests';
        }
        $unpaid = $direction === 'DEPOSIT' ? self::value('unpaid_request_capacity', $agentId) : null;
        if ($unpaid !== null && self::unpaid($agentId) >= $unpaid) {
            return 'unpaid_request_capacity';
        }

        return null;
    }

    public static function used(string $direction, int $agentId, string $capDay, string $currency): Money
    {
        $sql = $direction === 'DEPOSIT'
            ? "SELECT coalesce(sum(coalesce(h.amount, d.requested_amount)), 0) AS total FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id
                 LEFT JOIN float_holds h ON h.source_type = 'DEPOSIT' AND h.source_id = d.id AND h.tenant_id = d.tenant_id
                 WHERE a.tenant_id = ? AND a.agent_id = ? AND a.cap_day = ? AND d.status NOT IN ('EXPIRED','PAYMENT_NOT_FOUND','FAILED_PROVIDER')"
            : "SELECT coalesce(sum(w.amount), 0) AS total FROM withdrawal_assignments a JOIN withdrawal_requests w ON w.id = a.withdrawal_id
                 WHERE a.tenant_id = ? AND a.agent_id = ? AND a.cap_day = ? AND a.revoked_at IS NULL AND w.status NOT IN ('CANCELLED','EXCEPTION_RESOLVED_UNPAID')";

        return Money::db(DB::selectOne($sql, [Ctx::tenant(), $agentId, $capDay])->total, $currency);
    }

    public static function countToday(int $agentId, string $capDay): int
    {
        return (int) DB::selectOne('SELECT (SELECT count(*) FROM deposit_assignments WHERE tenant_id = ? AND agent_id = ? AND cap_day = ?)
            + (SELECT count(*) FROM withdrawal_assignments WHERE tenant_id = ? AND agent_id = ? AND cap_day = ?) AS n',
            [Ctx::tenant(), $agentId, $capDay, Ctx::tenant(), $agentId, $capDay])->n;
    }

    public static function openRequests(int $agentId): int
    {
        return (int) DB::selectOne("SELECT (SELECT count(*) FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id
              WHERE a.tenant_id = ? AND d.tenant_id = a.tenant_id AND a.agent_id = ? AND d.status IN ('AWAITING_PAYMENT','PAYMENT_SUBMITTED','PROVIDER_CREDIT_PENDING','RECOVERY_PENDING'))
            + (SELECT count(*) FROM withdrawal_assignments a JOIN withdrawal_requests w ON w.id = a.withdrawal_id
              WHERE a.tenant_id = ? AND w.tenant_id = a.tenant_id AND a.agent_id = ? AND a.revoked_at IS NULL AND w.status IN ('AGENT_ASSIGNED','PROCESSING')) AS n",
            [Ctx::tenant(), $agentId, Ctx::tenant(), $agentId])->n;
    }

    public static function unpaid(int $agentId): int
    {
        return (int) DB::selectOne("SELECT count(*) AS n FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id
            WHERE a.tenant_id = ? AND d.tenant_id = a.tenant_id AND a.agent_id = ? AND d.status = 'AWAITING_PAYMENT'", [Ctx::tenant(), $agentId])->n;
    }

    /** Manual deposit limits; the caller holds the account lock. */
    public static function assertManual(int $agentId, int $methodId, Money $amount, string $capDay): void
    {
        $max = self::value('manual_deposit_max', $agentId, $methodId);
        if ($max !== null && $amount->gt(Money::db((string) $max, $amount->currency))) {
            throw self::exceeded('manual_deposit_max', (string) $max);
        }
        $today = DB::selectOne("SELECT coalesce(sum(amount) FILTER (WHERE status <> 'FAILED_PROVIDER'), 0) AS total, count(*) AS n FROM manual_deposits
            WHERE tenant_id = ? AND agent_id = ? AND cap_day = ? AND status <> 'DRAFT'", [Ctx::tenant(), $agentId, $capDay]);
        $daily = self::value('manual_deposit_daily_amount', $agentId, $methodId);
        if ($daily !== null && Money::db($today->total, $amount->currency)->plus($amount)->gt(Money::db((string) $daily, $amount->currency))) {
            throw self::capped('manual_deposit_daily_amount', (string) $daily);
        }
        $count = self::value('manual_deposit_daily_count', $agentId);
        if ($count !== null && (int) $today->n >= $count) {
            throw self::capped('manual_deposit_daily_count', (string) $count);
        }
    }

    /** Player limits, serialised per player. Must be the first statement of the creating transaction. */
    public static function assertPlayer(string $direction, int $playerRefId, string $capDay): void
    {
        Tx::advisory(Ctx::tenant().':player:'.$playerRefId);
        $s = Settings::row();
        $n = static fn (string $sql, array $extra = []): int => (int) DB::selectOne($sql, [Ctx::tenant(), $playerRefId, ...$extra])->n;
        if ($direction === 'DEPOSIT') {
            // "Unpaid" = the player was given an account and has not paid, now or before the request ran out.
            $base = 'SELECT count(*) AS n FROM deposit_requests WHERE tenant_id = ? AND player_ref_id = ? AND status IN ';
            if ($s->player_max_concurrent_unpaid_deposits !== null && $n($base."('CREATED','AGENT_ASSIGNED','AWAITING_PAYMENT')") >= $s->player_max_concurrent_unpaid_deposits) {
                throw self::exceeded('player_max_concurrent_unpaid_deposits', (string) $s->player_max_concurrent_unpaid_deposits);
            }
            if ($s->player_unpaid_deposits_per_hour !== null && $n($base."('CREATED','AGENT_ASSIGNED','AWAITING_PAYMENT','EXPIRED') AND created_at > now() - interval '60 minutes'") >= $s->player_unpaid_deposits_per_hour) {
                throw self::exceeded('player_unpaid_deposits_per_hour', (string) $s->player_unpaid_deposits_per_hour);
            }
            if ($s->player_unpaid_deposits_per_day !== null && $n($base."('CREATED','AGENT_ASSIGNED','AWAITING_PAYMENT','EXPIRED') AND cap_day = ?", [$capDay]) >= $s->player_unpaid_deposits_per_day) {
                throw self::capped('player_unpaid_deposits_per_day', (string) $s->player_unpaid_deposits_per_day);
            }

            return;
        }
        if ($s->player_max_concurrent_withdrawals !== null && $n("SELECT count(*) AS n FROM withdrawal_requests WHERE tenant_id = ? AND player_ref_id = ?
                AND status NOT IN ('HOLD_FAILED','CANCELLED','CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT','EXCEPTION_RESOLVED_UNPAID')") >= $s->player_max_concurrent_withdrawals) {
            throw self::exceeded('player_max_concurrent_withdrawals', (string) $s->player_max_concurrent_withdrawals);
        }
    }

    public static function exceeded(string $key, string $bound): DomainError
    {
        return DomainError::because('LIMIT_EXCEEDED', null, ['limit_key' => $key, 'bound' => $bound]);
    }

    public static function capped(string $key, string $bound): DomainError
    {
        $end = DB::selectOne('SELECT ((((now() AT TIME ZONE timezone)::date + 1)::timestamp) AT TIME ZONE timezone) AS t FROM tenants WHERE id = ?', [Ctx::tenant()])->t;

        return DomainError::because('CAP_EXCEEDED', null, ['limit_key' => $key, 'bound' => $bound, 'window_kind' => 'TENANT_DAY', 'window_ends_at' => Ref::iso($end)]);
    }
}
