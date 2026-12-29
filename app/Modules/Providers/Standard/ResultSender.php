<?php

declare(strict_types=1);

namespace App\Modules\Providers\Standard;

use App\Kernel\Security\SecretStore;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Webhooks\SafeHttp;
use Illuminate\Support\Facades\DB;

/**
 * Signs one result message and hands it to the betting site. In a test connection without an address of its own, the built-in
 * test site gets it; it checks the signature like a real one.
 */
final class ResultSender
{
    public function __construct(private SecretStore $secrets) {}

    /**
     * @param  array<string, mixed>  $config  the integration's settings
     * @param  array<string, mixed>  $message
     * @return array{int, string} HTTP status (0 = no answer) and the body
     */
    public function send(int $integrationId, array $config, array $message, int $seconds, int $attempt = 1, bool $wrongSignature = false): array
    {
        $body = json_encode($message, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ts = (string) time();
        $secret = $this->secrets->get($config['result_secret_ref']);
        $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'LalaPay-Results/1', 'X-Timestamp' => $ts, 'X-Signature' => hash_hmac('sha256', $ts.'.'.$body, $wrongSignature ? 'not-'.$secret : $secret),
            'X-LalaPay-Message-Id' => (string) $message['message_id'], 'X-LalaPay-Attempt' => (string) $attempt];
        // For a day after a new secret was made, both sign, so the site can change it without losing a message.
        if (! $wrongSignature && isset($config['result_secret_old_ref']) && (int) ($config['result_secret_old_until'] ?? 0) > time()) {
            $headers['X-Signature-Previous'] = hash_hmac('sha256', $ts.'.'.$body, $this->secrets->get($config['result_secret_old_ref']));
        }
        $url = $config['result_url'] ?? null;
        $start = hrtime(true);
        [$status, $answer] = $url === null ? TestSite::receive($integrationId, $headers, $body, $secret) : SafeHttp::send($url, $headers, $body, $seconds);
        DB::table('api_logs')->insert(['tenant_id' => Ctx::tenant(), 'integration_id' => $integrationId, 'direction' => 'OUTBOUND', 'surface' => 'POST '.($url ?? '(built-in test site)'), 'status_code' => $status === 0 ? null : $status,
            'duration_ms' => (int) ((hrtime(true) - $start) / 1e6), 'request' => $body, 'response' => json_encode(json_decode($answer, true) ?? mb_substr($answer, 0, 500), JSON_INVALID_UTF8_SUBSTITUTE), 'correlation_id' => Ctx::correlation()]);

        return [$status, $answer];
    }
}
