<?php

declare(strict_types=1);

namespace App\Modules\Approvals;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Authorization\Access;
use Illuminate\Support\Facades\DB;

/** Two different people for one action. The second person approves exactly what the first one wrote, and it runs in that same commit. */
final class Approvals
{
    /** @var array<string, \Closure(array<string, mixed>, Approval): mixed> */
    private array $executors = [];

    public function __construct(private Access $access) {}

    /** @param \Closure(array<string, mixed>, Approval): mixed $run must call $approval->consume() after locking its own rows */
    public function register(string $actionType, \Closure $run): void
    {
        $this->executors[$actionType] = $run;
    }

    /**
     * @param  array<string, mixed>  $payload  everything needed to run the action later
     * @param  list<string>  $evidence
     */
    public function request(string $action, string $permission, string $resourceType, int $resourceId, ?string $resourceRef, array $payload, string $reason, array $evidence = []): object
    {
        if (! isset($this->executors[$action])) {
            throw new \LogicException("Nothing can run $action.");
        }

        return Tx::run(function () use ($action, $permission, $resourceType, $resourceId, $resourceRef, $payload, $reason, $evidence): object {
            $actor = Ctx::actor();
            $row = DB::selectOne("INSERT INTO dual_approval_requests (tenant_id, action_type, resource_type, resource_id, resource_ref, permission, payload, payload_hash, initiated_by_realm, initiated_by, evidence_refs, reason, expires_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?, now() + make_interval(hours => ?)) ON CONFLICT (resource_type, resource_id, action_type) WHERE status = 'PENDING' DO NOTHING RETURNING *",
                [Ctx::tenantOrNull(), $action, $resourceType, $resourceId, $resourceRef, $permission, json_encode($payload), Ref::hash($payload), $actor->realm, $actor->id, json_encode($evidence), $reason, (int) config('lalapay.approval_hours')]);
            if ($row === null) {
                throw DomainError::because('DUAL_APPROVAL_INVALID', 'An approval for this is already waiting.');
            }
            Trail::audit('approval.requested', 'dual_approval_requests', (int) $row->id, null, ['action' => $action, 'resource' => $resourceRef, 'payload' => $payload], $reason);
            Outbox::emit('approval.requested', 'APPROVAL', (int) $row->id, ['action_type' => $action, 'permission' => $permission]);

            return $row;
        });
    }

    public function approve(int $id): object
    {
        $row = $this->visible($id);
        $this->access->need($row->permission);
        if ($row->initiated_by_realm === Ctx::actor()->realm && (int) $row->initiated_by === Ctx::actor()->id) {
            throw DomainError::because('DUAL_APPROVAL_INVALID', 'You cannot approve your own request.');
        }
        try {
            Tx::run(function () use ($row): void {
                $approval = new Approval($row);
                ($this->executors[$row->action_type])(json_decode($row->payload, true), $approval);
                if (! $approval->consumed) {
                    throw new \LogicException('The action ran without using its approval.');
                }
            });
        } catch (DomainError $e) {
            // Something that waiting could fix leaves the request open; anything else closes it.
            if (! in_array($e->errorCode, ['INSUFFICIENT_AVAILABLE_FLOAT', 'PROCESSING_IN_PROGRESS', 'DUAL_APPROVAL_INVALID', 'FORBIDDEN'], true)) {
                Tx::run(static function () use ($row, $e): void {
                    if (DB::table('dual_approval_requests')->where('id', $row->id)->where('status', 'PENDING')->update(['status' => 'FAILED', 'failure_code' => $e->errorCode, 'decided_at' => DB::raw('now()')]) === 1) {
                        Trail::audit('approval.failed', 'dual_approval_requests', (int) $row->id, null, ['code' => $e->errorCode]);
                        Outbox::emit('approval.closed', 'APPROVAL', (int) $row->id, ['status' => 'FAILED', 'action_type' => $row->action_type]);
                    }
                });
            }
            throw $e;
        }

        return $this->visible($id);
    }

    public function reject(int $id, string $reason): object
    {
        $row = $this->visible($id);
        // The person who asked may take the request back; anyone else needs the same right as an approver.
        if (! ($row->initiated_by_realm === Ctx::actor()->realm && (int) $row->initiated_by === Ctx::actor()->id)) {
            $this->access->need($row->permission);
        }
        Tx::run(static function () use ($row, $reason): void {
            if (DB::table('dual_approval_requests')->where('id', $row->id)->where('status', 'PENDING')->update(['status' => 'REJECTED', 'decided_at' => DB::raw('now()')]) !== 1) {
                throw new DomainError('DUAL_APPROVAL_INVALID');
            }
            Trail::audit('approval.rejected', 'dual_approval_requests', (int) $row->id, null, ['action' => $row->action_type], $reason);
            Outbox::emit('approval.closed', 'APPROVAL', (int) $row->id, ['status' => 'REJECTED', 'action_type' => $row->action_type]);
        });

        return $this->visible($id);
    }

    public function expireDue(): int
    {
        return DB::table('dual_approval_requests')->where('status', 'PENDING')->whereRaw('expires_at < now()')->update(['status' => 'EXPIRED', 'decided_at' => DB::raw('now()')]);
    }

    public function visible(int $id): object
    {
        return DB::table('dual_approval_requests')->where('id', $id)
            ->when(Ctx::tenantOrNull() !== null, static fn ($q) => $q->where('tenant_id', Ctx::tenant()), static fn ($q) => $q->whereNull('tenant_id'))
            ->first() ?? throw DomainError::notFound();
    }

    /** @return array<string, mixed> */
    public static function wire(object $r): array
    {
        return ['id' => (int) $r->id, 'action_type' => $r->action_type, 'resource_type' => $r->resource_type, 'resource_ref' => $r->resource_ref,
            'payload_summary' => T::json($r->payload), 'payload_hash' => $r->payload_hash, 'status' => $r->status, 'reason' => $r->reason,
            'evidence' => T::json($r->evidence_refs), 'initiated_by' => (int) $r->initiated_by, 'approved_by' => $r->approved_by === null ? null : (int) $r->approved_by,
            'mine' => $r->initiated_by_realm === Ctx::actor()->realm && (int) $r->initiated_by === Ctx::actor()->id,
            'permission' => $r->permission, 'failure_code' => $r->failure_code,
            'expires_at' => Ref::iso($r->expires_at), 'created_at' => Ref::iso($r->created_at), 'decided_at' => Ref::iso($r->decided_at)];
    }
}
