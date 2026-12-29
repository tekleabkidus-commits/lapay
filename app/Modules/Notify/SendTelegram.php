<?php

declare(strict_types=1);

namespace App\Modules\Notify;

use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class SendTelegram implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 20;

    /** @param array{type: string, title: string, body: string, link: string} $message */
    public function __construct(public int $tenantId, public int $agentId, public int $chat, public array $message, public string $eventId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    public function handle(Telegram $telegram): void
    {
        Ctx::as($this->tenantId, function () use ($telegram): void {
            $log = fn (string $status, array $meta = []) => T::put('notification_deliveries', ['channel' => 'TELEGRAM', 'agent_id' => $this->agentId, 'notification_type' => $this->message['type'], 'outbox_event_id' => $this->eventId, 'attempt_no' => max(1, $this->attempts()), 'status' => $status, 'provider_response_meta' => $meta]);
            try {
                $telegram->send($this->chat, $this->message['title']."\n".$this->message['body']);
                $log('SENT');
            } catch (RetryLater $e) {
                $this->release($e->seconds + 1);
            } catch (\Throwable $e) {
                $last = $this->attempts() >= $this->tries;
                $log($last ? 'EXHAUSTED' : 'FAILED', ['error' => mb_substr($e->getMessage(), 0, 200)]);
                if (str_contains((string) json_encode(method_exists($e, 'envelope') ? $e->envelope('') : []), 'REFUSED_403')) {
                    // The person blocked the bot.
                    T::q('agent_telegram_connections')->where('telegram_numeric_id', $this->chat)->update(['disconnected_at' => now()]);

                    return;
                }
                if (! $last) {
                    throw $e;
                }
            }
        });
    }
}
