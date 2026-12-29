<?php

declare(strict_types=1);

namespace App\Kernel\Events;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Moves committed events to their handlers. At least once: a crash between lease and mark repeats the event. */
final class RelayOutbox implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function handle(EventMap $map): void
    {
        for ($round = 0; $round < 20; $round++) {
            $rows = DB::select(<<<'SQL'
                UPDATE outbox_messages SET available_at = now() + interval '60 seconds', attempt_count = attempt_count + 1
                WHERE id IN (SELECT id FROM outbox_messages WHERE status IN ('PENDING','FAILED') AND available_at <= now()
                             ORDER BY id LIMIT 50 FOR UPDATE SKIP LOCKED)
                RETURNING *
                SQL);
            if ($rows === []) {
                return;
            }
            usort($rows, static fn (object $a, object $b): int => $a->id <=> $b->id);
            foreach ($rows as $row) {
                try {
                    foreach ($map->handlersFor($row->event_type) as [$handler, $queue]) {
                        HandleEvent::dispatch($handler, (int) $row->id, $row->tenant_id === null ? null : (int) $row->tenant_id)->onQueue($queue);
                    }
                    DB::table('outbox_messages')->where('id', $row->id)->update(['status' => 'PUBLISHED', 'published_at' => DB::raw('now()')]);
                } catch (\Throwable $e) {
                    report($e);
                    DB::table('outbox_messages')->where('id', $row->id)->update(['status' => $row->attempt_count >= 10 ? 'DEAD' : 'FAILED']);
                }
            }
        }
    }
}
