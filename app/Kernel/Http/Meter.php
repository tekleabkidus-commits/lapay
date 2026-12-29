<?php

declare(strict_types=1);

namespace App\Kernel\Http;

use Illuminate\Cache\RedisStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/** Counts requests in a window. In Redis it is one question, however many there are to answer. */
final class Meter
{
    /** The window starts with the first request and is never made longer by later ones. */
    public const SCRIPT = <<<'LUA'
        local n = redis.call('INCR', KEYS[1])
        local left = redis.call('TTL', KEYS[1])
        if left < 0 then
          redis.call('EXPIRE', KEYS[1], ARGV[1])
          left = tonumber(ARGV[1])
        end
        return {n, left}
        LUA;

    /** @return array{int, int} how many so far, this one included, and the seconds until counting starts again */
    public static function hit(string $key, int $seconds): array
    {
        $store = Cache::getStore();
        if ($store instanceof RedisStore) {
            /** @var array{int, int} $r */
            $r = $store->connection()->command('eval', [self::SCRIPT, [$store->getPrefix().$key, $seconds], 1]);

            return [(int) $r[0], (int) $r[1]];
        }

        return [RateLimiter::hit($key, $seconds), RateLimiter::availableIn($key)];
    }
}
