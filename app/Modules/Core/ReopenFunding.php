<?php

declare(strict_types=1);

namespace App\Modules\Core;

use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Modules\Funding\FundingRequests;

final class ReopenFunding implements EventHandler
{
    public function __construct(private FundingRequests $funding) {}

    public function handle(Event $event): void
    {
        if (($event->payload['status'] ?? '') !== 'EXECUTED') {
            $this->funding->reopen($event->resourceId);
        }
    }
}
