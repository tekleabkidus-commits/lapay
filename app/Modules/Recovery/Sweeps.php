<?php

declare(strict_types=1);

namespace App\Modules\Recovery;

use App\Kernel\Events\Alerts;
use App\Kernel\Events\Outbox;
use App\Kernel\Financial\Tx;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Deposits\Deposits;
use App\Modules\Emergency\Emergency;
use App\Modules\Providers\Executor;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;

/** Every minute: everything that must happen because time passed or a process died. Each row is handled on its own. */
final class Sweeps
{
    public function __construct(private Executor $executor, private Deposits $deposits, private Withdrawals $withdrawals, private CheckoutSessions $sessions) {}

    /** @return array<string, int> */
    public function minute(): array
    {
        return [
            'deposits_expired' => $this->each("SELECT id, tenant_id FROM deposit_requests WHERE status = 'AWAITING_PAYMENT' AND expiry_at <= now() ORDER BY expiry_at LIMIT 500", fn (int $id) => $this->deposits->expire($id)),
            'deposits_unrouted' => $this->each("SELECT id, tenant_id FROM deposit_requests WHERE status = 'CREATED' AND created_at < now() - interval '30 seconds' LIMIT 200", fn (int $id) => $this->deposits->route($id)),
            'deposits_late_agent' => $this->each("SELECT d.id, d.tenant_id FROM deposit_requests d JOIN tenant_settings s ON s.tenant_id = d.tenant_id WHERE d.status = 'PAYMENT_SUBMITTED' AND d.sla_alerted_at IS NULL
                AND d.submitted_at < now() - make_interval(secs => s.agent_action_sla_seconds) LIMIT 500", fn (int $id) => $this->deposits->alertSlaBreach($id)),
            'stale_calls' => $this->staleCalls(),
            'undispatched' => $this->calls("status = 'PENDING' AND created_at < now() - interval '30 seconds'", fn (int $id) => $this->executor->run($id)),
            'recovered' => $this->calls("status = 'AMBIGUOUS' AND coalesce(next_attempt_at, now()) <= now()", fn (int $id) => $this->executor->recover($id)),
            'withdrawals_routed' => $this->each("SELECT w.id, w.tenant_id FROM withdrawal_requests w JOIN tenant_settings s ON s.tenant_id = w.tenant_id WHERE w.status = 'PLAYER_BALANCE_HELD'
                AND w.updated_at < now() - make_interval(secs => least(s.withdrawal_routing_retry_seconds, 60)) LIMIT 200", fn (int $id) => $this->withdrawals->route($id)),
            'withdrawals_not_accepted' => $this->each("SELECT w.id, w.tenant_id FROM withdrawal_requests w JOIN withdrawal_assignments a ON a.withdrawal_id = w.id AND a.revoked_at IS NULL
                WHERE w.status = 'AGENT_ASSIGNED' AND a.assigned_at < now() - make_interval(secs => w.accept_sla_seconds) LIMIT 200", fn (int $id) => $this->withdrawals->systemRedirect($id, 'ACCEPT_TIMEOUT')),
            'withdrawals_slow' => $this->each("SELECT id, tenant_id FROM withdrawal_requests WHERE status = 'PROCESSING' AND sla_alerted_at IS NULL AND processing_started_at < now() - make_interval(secs => processing_sla_seconds) LIMIT 200", $this->slowWithdrawal(...)),
            'holds_ending' => $this->each("SELECT w.id, w.tenant_id FROM withdrawal_requests w JOIN tenant_settings s ON s.tenant_id = w.tenant_id WHERE w.status IN ('PLAYER_BALANCE_HELD','AGENT_ASSIGNED','PROCESSING')
                AND w.hold_expires_at < now() + make_interval(secs => s.min_hold_headroom_seconds) LIMIT 200",
                fn (int $id) => $this->withdrawals->systemCancel($id, 'HOLD_HORIZON_SYSTEM') || $this->withdrawals->freeze($id, 'HOLD_HORIZON')),
            'frozen_too_long' => $this->each("SELECT w.id, w.tenant_id FROM withdrawal_requests w JOIN tenant_settings s ON s.tenant_id = w.tenant_id WHERE w.status IN ('FROZEN_FOR_REVIEW','EXCEPTION_REVIEW')
                AND w.frozen_escalated_at IS NULL AND w.updated_at < now() - make_interval(secs => s.frozen_escalation_seconds) LIMIT 200", $this->escalateFrozen(...)),
            'debts_old' => $this->each("SELECT p.id, p.tenant_id FROM pending_reversals p JOIN tenant_settings s ON s.tenant_id = p.tenant_id WHERE p.status = 'OUTSTANDING'
                AND p.created_at < now() - make_interval(secs => s.obligation_escalation_seconds) LIMIT 200", static fn (int $id) => Alerts::raise('P1', 'debt_unpaid', (string) $id, 'An agent still owes money after the allowed time.', ['pending_reversal_id' => $id])),
            'funding_late' => $this->each("SELECT id, tenant_id FROM float_funding_requests WHERE status IN ('SUBMITTED','UNDER_REVIEW','APPROVED') AND sla_alerted_at IS NULL AND review_sla_at < now() LIMIT 200", $this->fundingLate(...)),
            'searches_old' => $this->each("SELECT id, tenant_id FROM payment_searches WHERE closed_at IS NULL AND created_at < now() - interval '24 hours' LIMIT 200", static function (int $id): void {
                $p = T::find('payment_searches', $id);
                Alerts::raise('P2', 'payment_search_waiting', $p->reference, 'A player waits for a missing payment since one day. Please decide.', ['reference' => $p->reference]);
            }),
            'approvals_expired' => $this->expireApprovals(),
            // A betting site that changes the balance itself is told about each page nobody used; the others need no message.
            'sessions_reported' => $this->each("SELECT s.id, s.tenant_id FROM checkout_sessions s JOIN tenant_provider_integrations i ON i.id = s.integration_id JOIN provider_definitions p ON p.id = i.provider_id
                WHERE s.status = 'ACTIVE' AND s.expires_at <= now() AND p.integration_pattern = 'PSP_CALLBACK' ORDER BY s.expires_at LIMIT 1000", fn (int $id) => $this->sessions->close($id, 'TIME')),
            'sessions_expired' => DB::update("UPDATE checkout_sessions s SET status = 'EXPIRED' FROM tenant_provider_integrations i JOIN provider_definitions p ON p.id = i.provider_id
                WHERE i.id = s.integration_id AND p.integration_pattern <> 'PSP_CALLBACK' AND s.status = 'ACTIVE' AND s.expires_at < now()"),
            'brakes_released' => $this->each("SELECT id, tenant_id FROM emergency_controls WHERE status = 'ACTIVE' AND auto_expires_at <= now() LIMIT 100", static fn (int $id) => app(Emergency::class)->expire($id)),
        ];
    }

    /** A process died in the middle of a wallet call: we do not know what happened, so we say exactly that. */
    private function staleCalls(): int
    {
        $max = max((array) config('lalapay.provider.timeouts')) + 30;

        return $this->each("SELECT id, tenant_id FROM provider_operations WHERE status = 'IN_FLIGHT' AND last_attempt_at < now() - interval '$max seconds' LIMIT 200",
            static fn (int $id) => T::q('provider_operations')->where('id', $id)->where('status', 'IN_FLIGHT')->update(['status' => 'AMBIGUOUS', 'failure_code' => 'PROCESS_LOST', 'next_attempt_at' => DB::raw('now()'), 'updated_at' => DB::raw('now()')]));
    }

    private function expireApprovals(): int
    {
        return $this->each("SELECT id, tenant_id FROM dual_approval_requests WHERE status = 'PENDING' AND expires_at < now() LIMIT 500", static fn (int $id) => Tx::run(static function () use ($id): void {
            if (DB::table('dual_approval_requests')->where('id', $id)->where('status', 'PENDING')->update(['status' => 'EXPIRED', 'decided_at' => DB::raw('now()')]) === 1) {
                Outbox::emit('approval.closed', 'APPROVAL', $id, ['status' => 'EXPIRED']);
            }
        }));
    }

    private function slowWithdrawal(int $id): void
    {
        Tx::run(function () use ($id): void {
            $w = T::lock('withdrawal_requests', $id);
            if ($w->status === 'PROCESSING' && $w->sla_alerted_at === null) {
                T::q('withdrawal_requests')->where('id', $id)->update(['sla_alerted_at' => DB::raw('now()')]);
                Outbox::emit('withdrawal.sla_missed', 'WITHDRAWAL', $id, ['reference' => $w->reference, 'agent_id' => $this->withdrawals->agentOf($w)], (int) $w->version + 1);
            }
        });
    }

    private function escalateFrozen(int $id): void
    {
        $w = T::find('withdrawal_requests', $id);
        T::q('withdrawal_requests')->where('id', $id)->update(['frozen_escalated_at' => DB::raw('now()')]);
        Alerts::raise('P1', 'withdrawal_waiting_for_decision', $w->reference, 'A frozen or disputed withdrawal waits too long for a decision.', ['reference' => $w->reference, 'status' => $w->status]);
    }

    private function fundingLate(int $id): void
    {
        Tx::run(static function () use ($id): void {
            $r = T::lock('float_funding_requests', $id);
            T::q('float_funding_requests')->where('id', $id)->update(['sla_alerted_at' => DB::raw('now()')]);
            Outbox::emit('funding_request.sla_missed', 'FUNDING_REQUEST', $id, ['reference' => $r->reference]);
        });
    }

    /**
     * Calls to betting sites. Each connection gets its turn, oldest first, and one that is slow or down waits for the next minute,
     * so it can never hold up the others or the steps after this one.
     *
     * @param  callable(int): mixed  $do
     */
    private function calls(string $where, callable $do): int
    {
        $rows = DB::select("SELECT id, tenant_id, integration_id FROM (SELECT id, tenant_id, integration_id, coalesce(next_attempt_at, created_at) AS due,
            row_number() OVER (PARTITION BY integration_id ORDER BY coalesce(next_attempt_at, created_at), id) AS turn FROM provider_operations WHERE $where) q ORDER BY turn, due LIMIT 200");
        $n = 0;
        $began = microtime(true);
        $used = [];
        foreach ($rows as $row) {
            if (microtime(true) - $began > 25) {
                break;
            }
            if (($used[$row->integration_id] ?? 0.0) > 10) {
                continue;
            }
            $t = microtime(true);
            $n += $this->one($row, $do);
            $used[$row->integration_id] = ($used[$row->integration_id] ?? 0.0) + microtime(true) - $t;
        }

        return $n;
    }

    /** @param callable(int): mixed $do */
    private function each(string $sql, callable $do): int
    {
        $n = 0;
        foreach (DB::select($sql) as $row) {
            $n += $this->one($row, $do);
        }

        return $n;
    }

    /** @param callable(int): mixed $do */
    private function one(object $row, callable $do): int
    {
        try {
            Ctx::as($row->tenant_id === null ? null : (int) $row->tenant_id, static fn () => $do((int) $row->id), Actor::system());

            return 1;
        } catch (\Throwable $e) {
            // One bad row must not stop the others.
            report($e);

            return 0;
        }
    }
}
