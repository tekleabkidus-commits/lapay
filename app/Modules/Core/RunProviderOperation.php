<?php

declare(strict_types=1);

namespace App\Modules\Core;

use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Modules\Providers\Executor;

final class RunProviderOperation implements EventHandler
{
    public function __construct(private Executor $executor) {}

    public function handle(Event $event): void
    {
        $this->executor->run($event->resourceId);
    }
}
