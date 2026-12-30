<?php

declare(strict_types=1);

namespace App\Kernel\Events;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Moves committed events to their handlers. At least once: a crash between lease and mark repeats the event. */
final class RelayOutbox implements ShouldQueue
{
    use Queueable;

    private const BATCH = 50;

    /** While this mark stands, a relay waits in the queue and has not looked yet. See Outbox::nudge. */
    public const WAITING = 'outbox:relay-waiting';

    public int $tries = 1;

    public int $timeout = 60;

    public function handle(EventMap $map): void
    {
        Cache::forget(self::WAITING); // First, so that whatever is written from now on wakes the next relay.
        for ($round = 0; $round < 20; $round++) {
            $rows = DB::select(<<<'SQL'
                UPDATE outbox_messages SET available_at = now() + interval '60 seconds', attempt_count = attempt_count + 1
                WHERE id IN (SELECT id FROM outbox_messages WHERE status IN ('PENDING','FAILED') AND available_at <= now()
                             ORDER BY id LIMIT ? FOR UPDATE SKIP LOCKED)
                RETURNING *
                SQL, [self::BATCH]);
            if ($rows === []) {
                return;
            }
            usort($rows, static fn (object $a, object $b): int => $a->id <=> $b->id);
            $done = [];
            $together = [];
            foreach ($rows as $row) {
                try {
                    foreach ($map->handlersFor($row->event_type) as [$handler, $queue]) {
                        if ($queue === 'fanout') {
                            $together[(int) $row->tenant_id][(int) $row->id] = (int) $row->id;
                        } else {
                            HandleEvent::dispatch($handler, (int) $row->id, $row->tenant_id === null ? null : (int) $row->tenant_id)->onQueue($queue);
                        }
                    }
                    $done[] = $row->id;
                } catch (\Throwable $e) {
                    report($e);
                    DB::table('outbox_messages')->where('id', $row->id)->update(['status' => $row->attempt_count >= 10 ? 'DEAD' : 'FAILED']);
                }
            }
            foreach ($together as $tenant => $ids) {
                foreach (array_chunk(array_values($ids), 25) as $some) {
                    HandleEvents::dispatch($some, $tenant === 0 ? null : $tenant, 'fanout')->onQueue('fanout');
                }
            }
            if ($done !== []) {
                DB::table('outbox_messages')->whereIn('id', $done)->update(['status' => 'PUBLISHED', 'published_at' => DB::raw('now()')]);
            }
            if (count($rows) < self::BATCH) {
                return; // Whatever is written from now on wakes a relay of its own.
            }
        }
    }
}
