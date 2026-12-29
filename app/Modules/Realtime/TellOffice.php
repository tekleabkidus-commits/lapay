<?php

declare(strict_types=1);

namespace App\Modules\Realtime;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** One message for everything that changed in a company while its office had just been told. See Realtime::office. */
final class TellOffice implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public int $tenantId) {}

    public function handle(): void
    {
        Realtime::send(['private-tenant.'.$this->tenantId], ['type' => 'several']);
    }
}
