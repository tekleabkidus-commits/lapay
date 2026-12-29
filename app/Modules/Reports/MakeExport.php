<?php

declare(strict_types=1);

namespace App\Modules\Reports;

use App\Kernel\Tenancy\Ctx;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class MakeExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $tenantId, public int $jobId) {}

    public function handle(Reports $reports): void
    {
        Ctx::as($this->tenantId, fn () => $reports->make($this->jobId));
    }
}
