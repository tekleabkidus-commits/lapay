<?php

declare(strict_types=1);

namespace App\Modules\Demo;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** One pretend payment. A class and not a closure: two closures on one line can be mixed up when they are packed for the queue. */
final class DemoTraffic implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    public function handle(): void
    {
        DemoWorld::traffic();
    }
}
