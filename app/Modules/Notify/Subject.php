<?php

declare(strict_types=1);

namespace App\Modules\Notify;

use App\Kernel\Events\Event;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

/** Which agent an event is about. */
final class Subject
{
    public static function agentId(Event $e): ?int
    {
        $given = $e->payload['agent_id'] ?? null;
        if ($given !== null) {
            return (int) $given;
        }
        $id = match ($e->resourceType) {
            'AGENT' => $e->resourceId,
            'DEPOSIT' => T::q('deposit_assignments')->where('deposit_id', $e->resourceId)->value('agent_id'),
            'WITHDRAWAL' => T::q('withdrawal_assignments')->where('withdrawal_id', $e->resourceId)->orderByDesc('assignment_version')->value('agent_id'),
            'MANUAL_DEPOSIT' => T::q('manual_deposits')->where('id', $e->resourceId)->value('agent_id'),
            'FUNDING_REQUEST' => T::q('float_funding_requests')->where('id', $e->resourceId)->value('agent_id'),
            'PAYMENT_ACCOUNT' => T::q('agent_payment_accounts')->where('id', $e->resourceId)->value('agent_id'),
            default => null,
        };

        return $id === null ? null : (int) $id;
    }

    /** @return list<int> everyone whose screen shows this resource, including the agent it was just taken from */
    public static function agentIds(Event $e): array
    {
        if ($e->resourceType === 'WITHDRAWAL') {
            return array_map(intval(...), DB::table('withdrawal_assignments')->where('tenant_id', Ctx::tenant())->where('withdrawal_id', $e->resourceId)->orderByDesc('assignment_version')->limit(2)->pluck('agent_id')->all());
        }
        $id = self::agentId($e);

        return $id === null ? [] : [$id];
    }
}
