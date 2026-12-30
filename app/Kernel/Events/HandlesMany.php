<?php

declare(strict_types=1);

namespace App\Kernel\Events;

/** A handler that needs only one piece of work for several events of one company that arrive together. */
interface HandlesMany extends EventHandler
{
    /** @param non-empty-list<Event> $events */
    public function handleMany(array $events): void;
}
