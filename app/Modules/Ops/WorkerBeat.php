<?php

declare(strict_types=1);

namespace App\Modules\Ops;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Goes through each queue once a minute. If it does not arrive, no worker is listening there. */
final class WorkerBeat implements ShouldQueue
{
    use Queueable;

    public const QUEUES = ['financial', 'fanout', 'background', 'notifications'];

    public int $tries = 1;

    public function __construct(public string $name) {}

    public static function sendToAll(): void
    {
        foreach (self::QUEUES as $q) {
            self::dispatch($q)->onQueue($q);
        }
    }

    public function handle(): void
    {
        Health::beat('queue-'.$this->name, 60);
    }
}
