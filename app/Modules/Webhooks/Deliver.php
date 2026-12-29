<?php

declare(strict_types=1);

namespace App\Modules\Webhooks;

use App\Kernel\Tenancy\Ctx;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class Deliver implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(public int $tenantId, public int $deliveryId) {}

    public function handle(Webhooks $webhooks): void
    {
        Ctx::as($this->tenantId, fn () => $webhooks->deliver($this->deliveryId));
    }
}
