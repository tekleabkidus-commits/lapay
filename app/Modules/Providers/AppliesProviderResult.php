<?php

declare(strict_types=1);

namespace App\Modules\Providers;

interface AppliesProviderResult
{
    /** The marker commit before the first call: move the business row if its machine has a "sent" state. */
    public function dispatched(object $op): void;

    /** The finality commit. Runs inside a transaction, may run more than once, and must then do nothing. */
    public function applied(object $op, ProviderResult $result): void;
}
