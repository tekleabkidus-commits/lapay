<?php

declare(strict_types=1);

namespace App\Modules\Withdrawals;

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;

/** Why a withdrawal stopped or moved. The exact text at that moment is copied and never changes afterwards. */
final class Reasons
{
    /** Only the system (or, for the last two, a player or staff) may use these. */
    public const SYSTEM_ONLY = ['ROUTING_EXHAUSTED', 'HOLD_HORIZON_SYSTEM', 'PROVIDER_HOLD_REVOKED_SYSTEM', 'PLAYER_CANCELLED_SYSTEM', 'AGENT_UNAVAILABLE_SYSTEM'];

    public const PROTECTED = [
        ['ACCOUNT_NAME_MISMATCH_WITH_DEPOSIT', 'The account name does not match', 'PLAYER_DETAILS', 'CANCEL'],
        ['INVALID_ACCOUNT_NUMBER', 'The account number is not valid', 'PLAYER_DETAILS', 'CANCEL'],
        ['ACCOUNT_NOT_FOUND', 'The account was not found', 'PLAYER_DETAILS', 'CANCEL'],
        ['ROUTING_EXHAUSTED', 'No agent is available', 'SYSTEM', 'CANCEL'],
        ['HOLD_HORIZON_SYSTEM', 'The request took too long', 'SYSTEM', 'CANCEL'],
        ['PROVIDER_HOLD_REVOKED_SYSTEM', 'Cancelled by the betting site', 'SYSTEM', 'CANCEL'],
        ['PLAYER_CANCELLED_SYSTEM', 'Cancelled by the player', 'PLAYER_DETAILS', 'CANCEL'],
        ['AGENT_UNAVAILABLE_SYSTEM', 'The agent became unavailable', 'SYSTEM', 'REDIRECT'],
    ];

    /** Ready-made examples each company may edit. */
    public const TEMPLATES = [
        ['AGENT_UNABLE_TO_PROCESS', 'I cannot process this now', 'AGENT', 'REDIRECT', 'NEGATIVE'],
        ['METHOD_TEMPORARILY_UNAVAILABLE', 'My account for this method is not working', 'AGENT', 'REDIRECT', 'NONE'],
        ['BANK_NETWORK_OUTAGE', 'The bank or network is down', 'NETWORK', 'REDIRECT', 'NONE'],
    ];

    public static function current(string $code): object
    {
        return T::q('tenant_withdrawal_reasons')->where('code', $code)->first() ?? throw new \LogicException("Reason $code was not seeded.");
    }

    /** The agent picked a reason and saw one exact version of it; anything else means the list must be read again. */
    public static function picked(int $id, int $version): object
    {
        $r = T::q('tenant_withdrawal_reasons')->where('id', $id)->first();
        if ($r === null || ! $r->active || in_array($r->code, self::SYSTEM_ONLY, true)) {
            throw new DomainError('REASON_CONFIGURATION_CHANGED');
        }
        if ((int) $r->version !== $version) {
            throw new DomainError('REASON_CONFIGURATION_CHANGED');
        }

        return $r;
    }

    public static function snapshot(object $w, object $r, ?bool $unpaid, string $actorType, ?int $actorId): void
    {
        T::put('withdrawal_reason_snapshots', ['withdrawal_id' => $w->id, 'assignment_version' => $w->assignment_version, 'reason_id' => $r->id, 'code' => $r->code, 'version' => $r->version,
            'label' => $r->display_label, 'category' => $r->category, 'action' => $r->action, 'performance_impact' => $r->performance_impact, 'agent_confirmed_unpaid' => $unpaid,
            'actor_type' => $actorType, 'actor_id' => $actorType === 'SYSTEM' || $actorType === 'PLAYER' ? null : ($actorId ?? Ctx::actor()->id)]);
    }
}
