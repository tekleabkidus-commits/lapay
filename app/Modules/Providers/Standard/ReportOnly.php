<?php

declare(strict_types=1);

namespace App\Modules\Providers\Standard;

use App\Modules\Providers\AppliesProviderResult;
use App\Modules\Providers\ProviderResult;

/** Results that change nothing here: a page nobody used, or a payment nobody found. Only the delivery matters; the executor warns when it is refused. */
final class ReportOnly implements AppliesProviderResult
{
    public function dispatched(object $op): void {}

    public function applied(object $op, ProviderResult $result): void {}
}
