<?php

declare(strict_types=1);

namespace App\Modules\Approvals;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use Illuminate\Support\Facades\DB;

/** Proof that a second person agreed. Each flow uses it up at its own place in the lock order. */
final class Approval
{
    public bool $consumed = false;

    public function __construct(public readonly object $row) {}

    public function consume(): void
    {
        $now = DB::table('dual_approval_requests')->where('id', $this->row->id)->whereRaw('expires_at > now()')->lockForUpdate()->first();
        $actor = Ctx::actor();
        $live = $now !== null && $now->status === 'PENDING'
            && hash_equals($now->payload_hash, Ref::hash(json_decode($now->payload, true)))
            && ! ($now->initiated_by_realm === $actor->realm && (int) $now->initiated_by === $actor->id);
        if (! $live) {
            throw new DomainError('DUAL_APPROVAL_INVALID');
        }
        DB::table('dual_approval_requests')->where('id', $now->id)->update(['status' => 'EXECUTED', 'approved_by_realm' => $actor->realm, 'approved_by' => $actor->id,
            'decided_at' => DB::raw('now()'), 'executed_at' => DB::raw('now()')]);
        Trail::audit('approval.executed', 'dual_approval_requests', (int) $now->id, null, ['action' => $now->action_type, 'resource' => $now->resource_ref], $now->reason);
        Outbox::emit('approval.closed', 'APPROVAL', (int) $now->id, ['status' => 'EXECUTED', 'action_type' => $now->action_type]);
        $this->consumed = true;
    }

    /** @return array<array-key, mixed> */
    public function evidence(): array
    {
        return (array) json_decode($this->row->evidence_refs ?? '[]', true);
    }
}
