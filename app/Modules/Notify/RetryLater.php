<?php

declare(strict_types=1);

namespace App\Modules\Notify;

final class RetryLater extends \RuntimeException
{
    public function __construct(public readonly int $seconds)
    {
        parent::__construct('Asked to wait '.$seconds.' seconds.');
    }
}
