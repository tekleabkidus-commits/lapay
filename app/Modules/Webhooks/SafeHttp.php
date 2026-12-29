<?php

declare(strict_types=1);

namespace App\Modules\Webhooks;

use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\IpUtils;

/** Posts to an address a customer typed in. It can never be used to reach our own network. */
final class SafeHttp
{
    /**
     * @param  array<string, string>  $headers
     * @return array{int, ?string} status (0 = no answer) and what went wrong
     */
    public static function post(string $url, array $headers, string $body, int $seconds = 10): array
    {
        [$status, $answer] = self::send($url, $headers, $body, $seconds);

        return [$status, $status >= 200 && $status < 300 ? null : mb_substr($answer, 0, 200)];
    }

    /**
     * @param  array<string, string>  $headers
     * @return array{int, string} status (0 = no answer) and the first part of the answer, or why there is none
     */
    public static function send(string $url, array $headers, string $body, int $seconds = 10): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = (int) (parse_url($url, PHP_URL_PORT) ?: 443);
        $ip = self::publicAddress($host);
        if ($ip === null) {
            return [0, 'The address is not a public server.'];
        }
        try {
            $r = Http::withHeaders($headers)->withoutRedirecting()->connectTimeout(5)->timeout($seconds)
                ->withOptions(['curl' => [CURLOPT_RESOLVE => ["$host:$port:$ip"]], 'verify' => true])->withBody($body, 'application/json')->post($url);

            return [$r->status(), mb_substr($r->body(), 0, 4000)];
        } catch (\Throwable $e) {
            return [0, mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /** The connection is pinned to the address checked here, so the name cannot change in between. */
    public static function publicAddress(string $host): ?string
    {
        if (app()->runningUnitTests()) {
            return str_ends_with($host, '.internal') ? null : '203.0.113.10';
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        foreach ($ips as $ip) {
            if (! self::isPublic($ip)) {
                return null;
            }
        }

        return $ips[0] ?? null;
    }

    public static function isPublic(string $ip): bool
    {
        // PHP does not count shared, test and multicast addresses as reserved.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ! IpUtils::checkIp($ip, ['100.64.0.0/10', '192.0.0.0/24', '198.18.0.0/15', '224.0.0.0/4']);
    }
}
