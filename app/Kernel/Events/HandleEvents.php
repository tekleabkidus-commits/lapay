<?php

declare(strict_types=1);

namespace App\Kernel\Events;

use App\Kernel\Tenancy\Ctx;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * All handlers of one queue for some events of one company that were written at about the same time. In a busy hour this is one job
 * where there would be a dozen. A handler that fails gets a job of its own for its event, so it never holds up the others.
 */
final class HandleEvents implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public int $timeout = 50;

    /** @param non-empty-list<int> $outboxIds */
    public function __construct(public array $outboxIds, public ?int $tenantId, public string $for) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [2, 10, 30, 120, 600];
    }

    public function handle(EventMap $map): void
    {
        /** @var array<class-string<EventHandler>, non-empty-array<int, Event>> $work */
        $work = [];
        foreach (DB::table('outbox_messages')->whereIn('id', $this->outboxIds)->orderBy('id')->get() as $row) {
            foreach ($map->handlersFor($row->event_type) as [$handler, $queue]) {
                if ($queue === $this->for) {
                    $work[$handler][(int) $row->id] = Event::fromRow($row);
                }
            }
        }
        foreach ($work as $handler => $events) {
            $h = app($handler);
            if ($h instanceof HandlesMany) {
                $this->attempt($handler, $events, static fn () => $h->handleMany(array_values($events)));

                continue;
            }
            foreach ($events as $id => $event) {
                $this->attempt($handler, [$id => $event], static fn () => $h->handle($event));
            }
        }
    }

    /**
     * @param  class-string<EventHandler>  $handler
     * @param  non-empty-array<int, Event>  $events
     * @param  callable(): void  $do
     */
    private function attempt(string $handler, array $events, callable $do): void
    {
        try {
            Ctx::as($this->tenantId, $do, null, reset($events)->correlation());
        } catch (\Throwable $e) {
            report($e);
            foreach (array_keys($events) as $id) {
                HandleEvent::dispatch($handler, $id, $this->tenantId)->onQueue($this->for)->delay(2);
            }
        }
    }
}
