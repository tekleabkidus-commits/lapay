<?php

declare(strict_types=1);

namespace App\Http\Checkout;

use App\Kernel\Http\SecurityHeaders;
use App\Modules\Checkout\StatusMemory;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\ConfigurationUrlParser;

/**
 * Answers a waiting player's "how is my payment?" before the application starts. Most requests of the whole system are this one, and
 * starting everything for it costs many times more than the answer.
 *
 * It only repeats an answer the application gave a moment ago (see StatusMemory), with the same limits and headers. Whenever anything
 * is different from usual it does nothing, and the application answers as always.
 */
final class QuickStatus
{
    private const PATH = '/checkout/v1/transaction';

    /** The mark must still be the same; then this request is counted for its address and its session. */
    private const SCRIPT = <<<'LUA'
        if (redis.call('GET', KEYS[1]) or '0') ~= ARGV[1] then return false end
        local out = {}
        for i = 2, 3 do
          local n = tonumber(redis.call('GET', KEYS[i]) or '0')
          if n >= tonumber(ARGV[i]) then return false end
        end
        for i = 2, 3 do
          local n = redis.call('INCR', KEYS[i])
          local left = redis.call('TTL', KEYS[i])
          if left < 0 then redis.call('EXPIRE', KEYS[i], 60) left = 60 end
          out[#out + 1] = n
          out[#out + 1] = left
        end
        return out
        LUA;

    /** @param array<string, mixed> $server */
    public static function handle(array $server, string $configFile): bool
    {
        if (($server['REQUEST_METHOD'] ?? '') !== 'GET' || ($server['REQUEST_URI'] ?? '') !== self::PATH
            || preg_match('/^Bearer (cs_[0-9a-f]{64})$/', (string) ($server['HTTP_AUTHORIZATION'] ?? ''), $m) !== 1 || ! is_file($configFile)) {
            return false;
        }
        try {
            $answer = self::answer($m[1], $server, require $configFile);
        } catch (\Throwable $e) {
            // The application answers instead. The reason goes to the server's log, never the request.
            error_log('Quick status: '.$e::class.' '.$e->getMessage());

            return false;
        }
        if ($answer === null) {
            return false;
        }
        foreach ($answer['headers'] as $name => $value) {
            header("$name: $value");
        }
        echo $answer['body'];

        return true;
    }

    /**
     * @param  array<string, mixed>  $server
     * @param  array<string, mixed>  $config
     * @return array{headers: array<string, string>, body: string}|null
     */
    public static function answer(string $token, array $server, array $config): ?array
    {
        $store = $config['cache']['stores'][$config['cache']['default']] ?? [];
        $c = $config['database']['redis'][$store['connection'] ?? 'default'] ?? [];
        if (($store['driver'] ?? '') !== 'redis' || ($config['database']['redis']['client'] ?? '') !== 'phpredis') {
            return null;
        }
        $c = (new ConfigurationUrlParser)->parseConfiguration($c);
        $redis = self::redis($c);
        $prefix = ($config['database']['redis']['options']['prefix'] ?? '').$config['cache']['prefix'];
        $kept = $redis->get($prefix.StatusMemory::answerKey($token));
        $kept = is_string($kept) ? json_decode((string) unserialize($kept, ['allowed_classes' => false]), true) : null;
        if (! is_array($kept)) {
            return null;
        }
        $edge = (bool) ($config['lalapay']['trust_edge'] ?? false) || laravel_cloud();
        $rates = $config['lalapay']['rates'];
        $n = $redis->eval(self::SCRIPT, [$prefix.StatusMemory::markKey($kept['session']), $prefix.'rate:checkout-address:ip:'.self::address($server, $edge), $prefix.'rate:checkout:PLAYER:'.$kept['session'],
            (string) $kept['mark'], (string) $rates['checkout_address'], (string) $rates['checkout_session']], 3);
        if (! is_array($n)) {
            return null;
        }
        $key = (string) $config['app']['key'];
        $data = StatusMemory::open($kept, new Encrypter(str_starts_with($key, 'base64:') ? (string) base64_decode(substr($key, 7), true) : $key, $config['app']['cipher']));
        $given = (string) ($server['HTTP_X_CORRELATION_ID'] ?? '');
        $secure = in_array(strtolower((string) ($server['HTTPS'] ?? '')), ['on', '1'], true) || ($edge && strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');

        return ['headers' => ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store, private', 'X-Poll-After' => (string) $data['poll_after'],
            'X-Correlation-Id' => preg_match('/^[A-Za-z0-9\-_]{8,64}$/', $given) === 1 ? $given : bin2hex(random_bytes(16)),
            'RateLimit-Limit' => (string) $rates['checkout_address'], 'RateLimit-Remaining' => (string) ($rates['checkout_address'] - $n[0]), 'RateLimit-Reset' => (string) $n[1]] + SecurityHeaders::always($secure),
            'body' => json_encode(['data' => $data], JSON_THROW_ON_ERROR)];
    }

    /** @param array<string, mixed> $c */
    private static function redis(array $c): \Redis
    {
        $r = new \Redis;
        $tls = in_array('tls', [$c['scheme'] ?? '', strtolower((string) ($c['driver'] ?? ''))], true);
        $r->pconnect(($tls ? 'tls://' : '').$c['host'], (int) $c['port'], 0.5, 'quick-status', 0, 0.5);
        if (($c['password'] ?? null) !== null && $c['password'] !== '') {
            $r->auth(($c['username'] ?? null) === null || $c['username'] === '' ? $c['password'] : [$c['username'], $c['password']]);
        }
        $r->select((int) ($c['database'] ?? 0));

        return $r;
    }

    /**
     * The same address the application would count. See EdgeAddress.
     *
     * @param  array<string, mixed>  $server
     */
    private static function address(array $server, bool $edge): string
    {
        if ($edge) {
            $chain = array_map(trim(...), explode(',', (string) ($server['HTTP_X_FORWARDED_FOR'] ?? '')));
            $given = (string) ($server['HTTP_CF_CONNECTING_IP'] ?? end($chain));
            if (filter_var($given, FILTER_VALIDATE_IP) !== false) {
                return $given;
            }
        }

        return (string) ($server['REMOTE_ADDR'] ?? '');
    }
}
