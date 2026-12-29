<?php

declare(strict_types=1);

namespace App\Modules\Core;

use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Modules\Withdrawals\Withdrawals;

final class RouteWithdrawal implements EventHandler
{
    public function __construct(private Withdrawals $withdrawals) {}

    public function handle(Event $event): void
    {
        $this->withdrawals->route($event->resourceId);
    }
}
