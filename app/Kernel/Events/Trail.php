<?php

declare(strict_types=1);

namespace App\Kernel\Events;

use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use Illuminate\Support\Facades\DB;

/** Permanent evidence: audit events and state events, written in the same commit as the change. */
final class Trail
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function audit(string $action, string $entityType, ?int $entityId, ?array $before = null, ?array $after = null, ?string $reason = null): void
    {
        $actor = Ctx::actor();
        if ($actor->impersonatedBy !== null) {
            $after = ($after ?? []) + ['impersonated_by_saas_user' => $actor->impersonatedBy];
        }
        DB::table('audit_events')->insert([
            'tenant_id' => Ctx::tenantOrNull(),
            'actor_type' => $actor->auditType(),
            'actor_id' => $actor->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'before_value' => $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
            'after_value' => $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR),
            'reason' => $reason,
            'ip' => Ctx::get()->ip,
            'device_session' => $actor->sessionId === null ? null : (string) $actor->sessionId,
            'correlation_id' => Ctx::correlation(),
        ]);
    }

    /** @param array<string, mixed> $detail */
    public static function security(string $what, string $entityType = 'security', ?int $entityId = null, array $detail = []): void
    {
        self::audit('security.'.$what, $entityType, $entityId, null, $detail);
    }

    public static function state(string $resourceType, int $id, ?string $from, string $to, ?string $detail = null, ?int $assignmentVersion = null, ?Actor $actor = null): void
    {
        $actor ??= Ctx::actor();
        T::put('transaction_state_events', [
            'resource_type' => $resourceType,
            'resource_id' => $id,
            'from_status' => $from,
            'to_status' => $to,
            'assignment_version' => $assignmentVersion,
            'cause' => $actor->cause(),
            'cause_detail' => $detail,
            'actor_id' => $actor->id,
            'correlation_id' => Ctx::correlation(),
        ]);
    }
}
