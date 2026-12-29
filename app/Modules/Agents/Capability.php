<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\T;

/** What each lifecycle state lets an agent do. The one table; nobody else compares agent statuses. */
final class Capability
{
    private const ALLOWED = [
        'receive_new_work' => ['ACTIVE'],
        'resolve_deposit' => ['ACTIVE', 'SUSPENDED'],
        'handle_withdrawal' => ['ACTIVE', 'SUSPENDED'],
        'create_manual_deposit' => ['ACTIVE'],
        'request_topup' => ['ACTIVE'],
        'request_cashout' => ['ACTIVE', 'SUSPENDED'],
        'manage_payment_accounts' => ['PENDING', 'ACTIVE'],
        'sign_in' => ['PENDING', 'ACTIVE', 'SUSPENDED'],
    ];

    public static function can(string $status, string $capability): bool
    {
        return in_array($status, self::ALLOWED[$capability], true);
    }

    public static function need(int $agentId, string $capability): object
    {
        $agent = T::find('agents', $agentId);
        if (! self::can($agent->status, $capability)) {
            throw DomainError::because('FORBIDDEN', 'agent_status_'.strtolower($agent->status));
        }

        return $agent;
    }

    /** @return array<string, bool> */
    public static function all(string $status): array
    {
        return array_map(static fn (array $s): bool => in_array($status, $s, true), self::ALLOWED);
    }
}
