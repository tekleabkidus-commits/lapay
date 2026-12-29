<?php

declare(strict_types=1);

namespace App\Modules\Emergency;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Approvals\Approval;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;

/** Pulling and releasing the emergency brakes. */
final class Emergency
{
    /** @param array<string, mixed> $row columns of emergency_controls without the who and when */
    public function activate(array $row, ?Approval $approval = null): object
    {
        return Tx::run(static function () use ($row, $approval): object {
            $approval?->consume();
            $actor = Ctx::actor();
            $who = $approval === null ? [$actor->realm, $actor->id] : [$approval->row->initiated_by_realm, $approval->row->initiated_by];
            $id = (int) DB::table('emergency_controls')->insertGetId($row + ['tenant_id' => Ctx::tenantOrNull(), 'activated_by_realm' => $who[0], 'activated_by' => $who[1], 'dual_approval_request_id' => $approval?->row->id]);
            $saved = DB::table('emergency_controls')->where('id', $id)->first();
            self::history($saved, 'ACTIVATED');
            Trail::audit('emergency.activated', 'emergency_controls', $id, null, (array) $saved, $row['reason']);
            Outbox::emit('emergency.changed', 'EMERGENCY', $id, ['status' => 'ACTIVE']);

            return $saved;
        });
    }

    public function release(int $id, string $reason): object
    {
        return $this->close($id, 'DEACTIVATED', $reason);
    }

    public function expire(int $id): void
    {
        $this->close($id, 'EXPIRED', 'time ran out');
    }

    /**
     * Cancel withdrawals that nobody started to pay, and freeze those in progress. A separate, deliberate action:
     * a brake alone never touches existing withdrawals.
     *
     * @return array{cancelled: int, frozen: int}
     */
    public function stopWithdrawals(string $reason): array
    {
        $out = ['cancelled' => 0, 'frozen' => 0];
        $w = app(Withdrawals::class);
        foreach (DB::table('withdrawal_requests')->where('tenant_id', Ctx::tenant())->whereIn('status', ['PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED', 'PROCESSING'])->pluck('id') as $id) {
            if ($w->systemCancel((int) $id, 'ROUTING_EXHAUSTED')) {
                $out['cancelled']++;
            } elseif ($w->freeze((int) $id, 'EMERGENCY', $reason)) {
                $out['frozen']++;
            }
        }
        Trail::audit('emergency.withdrawals_stopped', 'tenants', Ctx::tenant(), null, $out, $reason);

        return $out;
    }

    private function close(int $id, string $status, string $reason): object
    {
        return Tx::run(static function () use ($id, $status, $reason): object {
            $row = DB::table('emergency_controls')->where('id', $id)->where(static fn ($q) => Ctx::tenantOrNull() === null ? $q->whereNull('tenant_id') : $q->where('tenant_id', Ctx::tenant()))->lockForUpdate()->first() ?? throw DomainError::notFound();
            if ($row->status !== 'ACTIVE') {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $row->status]);
            }
            $actor = Ctx::actor();
            DB::table('emergency_controls')->where('id', $id)->update(['status' => $status, 'deactivated_by_realm' => $actor->realm, 'deactivated_by' => $actor->id, 'deactivated_at' => DB::raw('now()')]);
            $saved = DB::table('emergency_controls')->where('id', $id)->first();
            self::history($saved, $status);
            Trail::audit('emergency.released', 'emergency_controls', $id, ['status' => 'ACTIVE'], ['status' => $status], $reason);
            Outbox::emit('emergency.changed', 'EMERGENCY', $id, ['status' => $status]);

            return $saved;
        });
    }

    private static function history(object $row, string $change): void
    {
        $actor = Ctx::actor();
        DB::table('emergency_controls_history')->insert(['control_id' => $row->id, 'change' => $change, 'row_image' => json_encode($row), 'actor_realm' => $actor->realm, 'actor_id' => $actor->id]);
    }
}
