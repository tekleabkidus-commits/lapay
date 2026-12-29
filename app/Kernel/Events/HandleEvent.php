<?php

declare(strict_types=1);

namespace App\Kernel\Events;

use App\Kernel\Tenancy\Ctx;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** One handler for one event. Payload is identifiers only; the handler reads current rows. */
final class HandleEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public int $timeout = 50;

    /** @param class-string<EventHandler> $handler */
    public function __construct(public string $handler, public int $outboxId, public ?int $tenantId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [2, 10, 30, 120, 600];
    }

    public function handle(): void
    {
        $row = DB::table('outbox_messages')->where('id', $this->outboxId)->first();
        if ($row === null) {
            return;
        }
        /** @var array<string, mixed> $payload */
        $payload = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);
        $event = new Event($row->event_id, $row->event_type, $row->resource_type, (int) $row->resource_id,
            $row->resource_version === null ? null : (int) $row->resource_version, $payload, $row->created_at);
        Ctx::as($this->tenantId, fn () => app($this->handler)->handle($event), null, (string) ($payload['correlation_id'] ?? Ctx::correlation()));
    }
}
