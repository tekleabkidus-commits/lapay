<?php

declare(strict_types=1);

namespace App\Modules\Views;

/** What players and betting sites are told. Internal checks and disputes look like "being processed" to them. */
final class PublicStatus
{
    public static function deposit(string $s): string
    {
        return match ($s) {
            'CREATED', 'AWAITING_PAYMENT', 'PAYMENT_SUBMITTED', 'PAYMENT_NOT_FOUND', 'EXPIRED', 'CONFIRMED' => $s,
            'AGENT_ASSIGNED' => 'CREATED', 'NO_AGENT_AVAILABLE', 'FAILED_PROVIDER' => 'FAILED', default => 'PROCESSING',
        };
    }

    public static function withdrawal(string $s): string
    {
        return match ($s) {
            'CREATED', 'CONFIRMED', 'CANCELLED' => $s, 'HOLD_FAILED', 'EXCEPTION_RESOLVED_UNPAID' => 'FAILED', 'EXCEPTION_RESOLVED_CREDIT_AGENT' => 'CONFIRMED', default => 'PROCESSING',
        };
    }

    public static function finality(object $w): string
    {
        return $w->status === 'CONFIRMED' ? 'FINALIZED' : 'NONE';
    }
}
