<?php

declare(strict_types=1);

namespace App\Modules\Notify;

use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Webhooks\SafeHttp;
use GuzzleHttp\Client;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/** A message on a phone whose browser is closed. Works only when the VAPID keys are set. */
final class SendPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 20;

    /** @param array{type: string, title: string, body: string, link: string} $message */
    public function __construct(public int $tenantId, public int $subscriptionId, public array $message, public string $eventId) {}

    public function handle(): void
    {
        $k = config('lalapay.push');
        if (! is_string($k['public'] ?? null) || $k['public'] === '') {
            return;
        }
        Ctx::as($this->tenantId, function () use ($k): void {
            $s = T::q('push_subscriptions')->where('id', $this->subscriptionId)->first();
            if ($s === null) {
                return;
            }
            // The phone gave this address, so it may only lead to a public server.
            $host = (string) parse_url($s->endpoint, PHP_URL_HOST);
            $port = (int) (parse_url($s->endpoint, PHP_URL_PORT) ?: 443);
            $ip = SafeHttp::publicAddress($host);
            if ($ip === null) {
                Log::warning('A phone address does not lead to a public server.', ['subscription' => $s->id]);

                return;
            }
            $push = new WebPush(['VAPID' => ['subject' => $k['subject'], 'publicKey' => $k['public'], 'privateKey' => $k['private']]], [], app(Client::class, ['config' => ['timeout' => 10, 'allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ["$host:$port:$ip"]]]]), logger: Log::getLogger());
            $report = $push->sendOneNotification(Subscription::create(['endpoint' => $s->endpoint, 'keys' => ['p256dh' => $s->p256dh, 'auth' => $s->auth_token]]),
                (string) json_encode(['title' => $this->message['title'], 'body' => $this->message['body'], 'link' => $this->message['link'], 'tag' => $this->eventId]), ['TTL' => 600, 'urgency' => 'high']);
            if ($report->isSubscriptionExpired()) {
                T::q('push_subscriptions')->where('id', $s->id)->delete();
            }
            T::put('notification_deliveries', ['channel' => 'PUSH', 'agent_id' => $s->agent_id, 'notification_type' => $this->message['type'], 'outbox_event_id' => $this->eventId, 'attempt_no' => max(1, $this->attempts()),
                'status' => $report->isSuccess() ? 'SENT' : 'FAILED', 'provider_response_meta' => ['reason' => mb_substr($report->getReason(), 0, 200)]]);
        });
    }
}
