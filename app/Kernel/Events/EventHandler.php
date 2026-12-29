<?php

declare(strict_types=1);

namespace App\Kernel\Events;

interface EventHandler
{
    public function handle(Event $event): void;
}
