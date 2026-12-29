<?php

declare(strict_types=1);

namespace App\Modules\Providers\Standard;

use App\Kernel\Events\Alerts;
use App\Modules\Providers\AppliesProviderResult;
use App\Modules\Providers\ProviderResult;

/** Results that change nothing here: a page nobody used, or a payment nobody found. Only the delivery matters. */
final class ReportOnly implements AppliesProviderResult
{
    public function dispatched(object $op): void {}

    public function applied(object $op, ProviderResult $result): void
    {
        if ($result->kind === 'FAILED') {
            Alerts::raise('P1', 'result_refused', $op->transaction_ref, 'The betting site did not accept the result of an order.', ['reference' => $op->transaction_ref, 'code' => $result->code]);
        }
    }
}
