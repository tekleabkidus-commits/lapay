<?php

declare(strict_types=1);

namespace App\Modules\Notify;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Security\SecretStore;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Features\Features;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** One bot per company. It only sends; writing to it can link or stop an account and nothing else. */
final class Telegram
{
    public function __construct(private SecretStore $secrets) {}

    public function configure(string $token): object
    {
        if (preg_match('/^\d{6,}:[A-Za-z0-9_-]{30,}$/', $token) !== 1) {
            throw DomainError::validation(['token' => 'FORMAT']);
        }
        $me = $this->call($token, 'getMe');
        $key = bin2hex(random_bytes(16));
        $secret = bin2hex(random_bytes(24));
        $this->call($token, 'setWebhook', ['url' => rtrim((string) config('lalapay.urls.app'), '/').'/internal/telegram/'.$key, 'secret_token' => $secret, 'allowed_updates' => ['message']]);

        return Tx::run(function () use ($token, $me, $key, $secret): object {
            T::q('tenant_settings')->update(['telegram_bot_username' => $me['username'], 'telegram_token_ref' => $this->secrets->put('telegram', $token), 'telegram_webhook_secret_ref' => $this->secrets->put('telegram-webhook', $secret), 'telegram_webhook_key' => $key]);
            Trail::audit('telegram.bot_configured', 'tenant_settings', null, null, ['bot' => $me['username']]);

            return Settings::row();
        });
    }

    public function linkFor(int $agentId, bool $primary): string
    {
        Features::need('telegram_notifications');
        $s = Settings::row();
        if ($s->telegram_token_ref === null) {
            throw DomainError::because('FEATURE_DISABLED', 'no telegram bot');
        }
        if (T::q('agent_telegram_connections')->where('agent_id', $agentId)->whereNull('disconnected_at')->count() >= (int) $s->telegram_max_identities && ! $primary) {
            throw DomainError::because('LIMIT_EXCEEDED', null, ['limit_key' => 'telegram_max_identities', 'bound' => (string) $s->telegram_max_identities]);
        }
        $token = bin2hex(random_bytes(16));
        T::q('telegram_link_tokens')->where('agent_id', $agentId)->whereNull('consumed_at')->update(['expires_at' => DB::raw('now()')]);
        T::put('telegram_link_tokens', ['agent_id' => $agentId, 'token_hash' => hash('sha256', $token), 'is_primary' => $primary ? 't' : 'f', 'expires_at' => DB::raw("now() + interval '10 minutes'")]);

        return 'https://t.me/'.$s->telegram_bot_username.'?start='.$token;
    }

    /** @param array<string, mixed> $update */
    public function incoming(array $update): void
    {
        $chat = $update['message']['chat'] ?? null;
        $text = trim((string) ($update['message']['text'] ?? ''));
        if (($chat['type'] ?? null) !== 'private') {
            return;
        }
        $id = (int) $chat['id'];
        if (preg_match('/^\/start ([0-9a-f]{32})$/', $text, $m) === 1) {
            $linked = Tx::run(static function () use ($m, $id): bool {
                $t = T::q('telegram_link_tokens')->where('token_hash', hash('sha256', $m[1]))->whereNull('consumed_at')->whereRaw('expires_at > now()')->lockForUpdate()->first();
                if ($t === null) {
                    return false;
                }
                T::q('telegram_link_tokens')->where('id', $t->id)->update(['consumed_at' => DB::raw('now()')]);
                if ($t->is_primary) {
                    T::q('agent_telegram_connections')->where('agent_id', $t->agent_id)->where('is_primary', true)->where('telegram_numeric_id', '<>', $id)->whereNull('disconnected_at')->update(['disconnected_at' => DB::raw('now()'), 'is_primary' => false]);
                }
                DB::insert('INSERT INTO agent_telegram_connections (tenant_id, agent_id, telegram_numeric_id, is_primary, linked_via_token_id) VALUES (?,?,?,?,?)
                    ON CONFLICT (tenant_id, agent_id, telegram_numeric_id) DO UPDATE SET disconnected_at = NULL, is_primary = excluded.is_primary, linked_at = now(), linked_via_token_id = excluded.linked_via_token_id',
                    [Ctx::tenant(), $t->agent_id, $id, $t->is_primary ? 't' : 'f', $t->id]);
                Trail::audit('telegram.linked', 'agents', (int) $t->agent_id);

                return true;
            });
            $this->send($id, $linked ? 'Connected. You will receive your work messages here. Send /stop to end this.' : 'This link is no longer valid. Please open a new one in your portal.');
        } elseif ($text === '/stop') {
            T::q('agent_telegram_connections')->where('telegram_numeric_id', $id)->whereNull('disconnected_at')->update(['disconnected_at' => DB::raw('now()')]);
            $this->send($id, 'Stopped. You can connect again in your portal.');
        }
    }

    public function send(int $chat, string $text): void
    {
        $ref = Settings::row()->telegram_token_ref;
        if ($ref !== null) {
            $this->call($this->secrets->get($ref), 'sendMessage', ['chat_id' => $chat, 'text' => $text, 'disable_web_page_preview' => true]);
        }
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function call(string $token, string $method, array $body = []): array
    {
        try {
            $r = Http::timeout(10)->post("https://api.telegram.org/bot$token/$method", $body);
        } catch (\Throwable) {
            // The address contains the token, so the original error must not reach a log.
            throw DomainError::because('SERVICE_UNAVAILABLE', 'telegram');
        }
        if ($r->status() === 429) {
            throw new RetryLater((int) $r->json('parameters.retry_after', 30));
        }
        if (! $r->ok()) {
            throw DomainError::validation(['telegram' => 'REFUSED_'.$r->status()]);
        }

        return (array) $r->json('result');
    }
}
