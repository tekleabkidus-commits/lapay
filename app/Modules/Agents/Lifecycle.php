<?php

declare(strict_types=1);

namespace App\Modules\Agents;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Alerts;
use App\Kernel\Events\Event;
use App\Kernel\Events\EventHandler;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Deposits\Deposits;
use App\Modules\Identity\Realm;
use App\Modules\Identity\Sessions;
use App\Modules\Presence\Presence;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;

/** PENDING → ACTIVE ⇄ SUSPENDED; anything → BLOCKED or RISK_FROZEN. Leaving BLOCKED is a platform decision (decision 17). */
final class Lifecycle implements EventHandler
{
    private const MOVES = [
        'PENDING' => ['ACTIVE', 'BLOCKED', 'RISK_FROZEN'],
        'ACTIVE' => ['SUSPENDED', 'BLOCKED', 'RISK_FROZEN'],
        'SUSPENDED' => ['ACTIVE', 'BLOCKED', 'RISK_FROZEN'],
        'BLOCKED' => ['RISK_FROZEN'],
        'RISK_FROZEN' => ['BLOCKED'],
    ];

    public function change(string $agentRef, string $to, string $reason): object
    {
        $id = (int) T::byRef('agents', $agentRef, 'public_ref')->id;

        return Tx::run(function () use ($id, $to, $reason): object {
            $agent = T::lock('agents', $id);
            if (! in_array($to, self::MOVES[$agent->status], true)) {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $agent->status, 'resource_version' => (int) $agent->version]);
            }
            $this->set($agent, $to, $reason);

            return T::find('agents', $id);
        });
    }

    /** The caller holds the agent row. */
    public function set(object $agent, string $to, string $reason, ?Actor $actor = null, ?string $prior = null): void
    {
        $from = $agent->status;
        T::q('agents')->where('id', $agent->id)->update(['status' => $to, 'prior_status' => $prior ?? ($to === 'RISK_FROZEN' ? $from : null), 'updated_at' => DB::raw('now()')]);
        Trail::audit('agent.status_changed', 'agents', (int) $agent->id, ['status' => $from], ['status' => $to], $reason);
        Outbox::emit('agent.status_changed', 'AGENT', (int) $agent->id, ['from' => $from, 'to' => $to], (int) $agent->version + 1);
    }

    /** Only by hand, only without any debt left. */
    public function releaseRiskFreeze(string $agentRef, string $reason): object
    {
        $id = (int) T::byRef('agents', $agentRef, 'public_ref')->id;

        return Tx::run(function () use ($id, $reason): object {
            $agent = T::lock('agents', $id);
            if ($agent->status !== 'RISK_FROZEN') {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $agent->status]);
            }
            $open = self::debts($id);
            if ($open > 0) {
                throw DomainError::because('INVALID_STATE_TRANSITION', 'This agent still owes money.', ['outstanding' => $open]);
            }
            $this->set($agent, $agent->prior_status ?? 'SUSPENDED', $reason);

            return T::find('agents', $id);
        });
    }

    private static function debts(int $agentId): int
    {
        return DB::table('pending_reversals as p')->join('agent_float_accounts as a', 'a.id', '=', 'p.float_account_id')->where('p.tenant_id', Ctx::tenant())->where('a.agent_id', $agentId)->where('p.status', 'OUTSTANDING')->count();
    }

    /** Platform admins only. The agent comes back as SUSPENDED; the company decides about ACTIVE. */
    public function unblock(string $agentRef, string $reason): object
    {
        $id = (int) T::byRef('agents', $agentRef, 'public_ref')->id;

        return Tx::run(function () use ($id, $reason): object {
            $agent = T::lock('agents', $id);
            if ($agent->status !== 'BLOCKED' || Ctx::actor()->realm !== 'SAAS') {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $agent->status]);
            }
            // Who still owes money stays frozen, so that the next credit pays the debt first.
            self::debts($id) > 0 ? $this->set($agent, 'RISK_FROZEN', $reason, null, 'SUSPENDED') : $this->set($agent, 'SUSPENDED', $reason);

            return T::find('agents', $id);
        });
    }

    /** After the commit: what a new status means for work in progress. Safe to run twice. */
    public function handle(Event $event): void
    {
        $agent = T::find('agents', $event->resourceId);
        if (! in_array($agent->status, ['BLOCKED', 'RISK_FROZEN'], true)) {
            if ($agent->status !== 'ACTIVE') {
                app(Presence::class)->forget((int) $agent->id);
            }

            return;
        }
        app(Presence::class)->forget((int) $agent->id);
        app(Sessions::class)->revokeAll(Realm::Agent, (int) $agent->id);
        $cause = 'AGENT_'.$agent->status;
        foreach (T::q('withdrawal_assignments as a')->join('withdrawal_requests as w', 'w.id', '=', 'a.withdrawal_id')->where('a.agent_id', $agent->id)->whereNull('a.revoked_at')
            ->whereIn('w.status', ['AGENT_ASSIGNED', 'PROCESSING'])->get(['w.id', 'w.status']) as $w) {
            $w->status === 'PROCESSING' ? app(Withdrawals::class)->freeze((int) $w->id, $cause) : app(Withdrawals::class)->systemRedirect((int) $w->id, $cause);
        }
        foreach (T::q('deposit_assignments as a')->join('deposit_requests as d', 'd.id', '=', 'a.deposit_id')->where('a.agent_id', $agent->id)->where('d.status', 'AWAITING_PAYMENT')->pluck('d.id') as $id) {
            app(Deposits::class)->expire((int) $id, 'the agent became unavailable', true);
        }
        if ($agent->status === 'RISK_FROZEN') {
            Alerts::raise('P1', 'agent_risk_frozen', $agent->public_ref, 'An agent was frozen for risk.', ['agent' => $agent->public_ref]);
        }
    }
}
