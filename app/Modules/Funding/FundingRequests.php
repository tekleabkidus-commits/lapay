<?php

declare(strict_types=1);

namespace App\Modules\Funding;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Financial\Machine;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Capability;
use App\Modules\Approvals\Approval;
use App\Modules\Approvals\Approvals;
use App\Modules\Emergency\EmergencyGate;
use App\Modules\Features\Features;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\Limits\Limits;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;

/** An agent asks for more balance (TOPUP) or to take balance out (CASHOUT). Asking never moves money; approval does. */
final class FundingRequests
{
    public function __construct(private FloatLedger $ledger, private Approvals $approvals, private EmergencyGate $emergency) {}

    public function submit(int $agentId, string $kind, Money $amount, ?string $bankRef, ?int $proofFileId): object
    {
        Features::need($kind === 'TOPUP' ? 'agent_topup_requests' : 'agent_cashout_requests', $agentId);
        Capability::need($agentId, $kind === 'TOPUP' ? 'request_topup' : 'request_cashout');
        if ($this->emergency->agentStopped($agentId)) {
            throw DomainError::because('SERVICE_UNAVAILABLE', 'agent_stopped');
        }
        if (! $amount->isPositive()) {
            throw DomainError::validation(['amount' => 'POSITIVE']);
        }
        if ($kind === 'CASHOUT' && $this->ledger->summary($agentId)['available']->lt($amount)) {
            throw DomainError::because('INSUFFICIENT_AVAILABLE_FLOAT');
        }

        return Tx::run(static function () use ($agentId, $kind, $amount, $bankRef, $proofFileId): object {
            Tx::advisory(Ctx::tenant().':funding:'.$agentId);
            if (T::q('float_funding_requests')->where(['agent_id' => $agentId, 'kind' => $kind])->whereIn('status', ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'])->exists()) {
                throw DomainError::because('INVALID_STATE_TRANSITION', 'You already have an open request of this kind.');
            }
            $digest = $kind === 'TOPUP' ? preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $bankRef)) : '';
            if ($digest !== '') {
                Tx::advisory(Ctx::tenant().':topup-ref:'.$digest);
                $used = T::q('float_funding_requests')->where('kind', 'TOPUP')->whereIn('status', ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED', 'EXECUTED'])
                    ->whereRaw("regexp_replace(upper(agent_bank_ref), '[^A-Z0-9]', '', 'g') = ?", [$digest])->exists();
                if ($used) {
                    throw DomainError::validation(['bank_reference' => 'TAKEN']);
                }
            }
            $sla = (int) Settings::row()->funding_request_review_sla_seconds;
            $id = T::insert('float_funding_requests', ['reference' => Ref::make('FR'), 'agent_id' => $agentId, 'kind' => $kind, 'amount' => $amount->amount, 'currency' => $amount->currency,
                'agent_bank_ref' => $bankRef, 'proof_file_id' => $proofFileId, 'payload_hash' => self::hash($agentId, $kind, $amount), 'review_sla_at' => DB::raw("now() + interval '$sla seconds'")]);
            $row = T::find('float_funding_requests', $id);
            Machine::created('FUNDING_REQUEST', $row);
            Outbox::emit('funding_request.submitted', 'FUNDING_REQUEST', $id, ['reference' => $row->reference, 'agent_id' => $agentId, 'kind' => $kind], 1);

            return $row;
        });
    }

    public function withdraw(int $agentId, string $reference): object
    {
        return Tx::run(function () use ($agentId, $reference): object {
            $r = $this->lock($reference);
            if ((int) $r->agent_id !== $agentId) {
                throw DomainError::notFound();
            }
            Machine::move('FUNDING_REQUEST', $r, 'WITHDRAWN', [], null, ['agent_id' => $agentId]);

            return $r;
        });
    }

    public function review(string $reference): object
    {
        return Tx::run(function () use ($reference): object {
            $r = $this->lock($reference);
            Machine::move('FUNDING_REQUEST', $r, 'UNDER_REVIEW', ['reviewer_id' => Ctx::actor()->id], null, ['agent_id' => (int) $r->agent_id]);

            return $r;
        });
    }

    public function reject(string $reference, string $reason, bool $resubmittable): object
    {
        return Tx::run(function () use ($reference, $reason, $resubmittable): object {
            $r = $this->lock($reference);
            if ($r->status === 'APPROVED') {
                DB::table('dual_approval_requests')->where('id', $r->dual_approval_request_id)->where('status', 'PENDING')->update(['status' => 'REJECTED', 'decided_at' => DB::raw('now()')]);
            }
            Machine::move('FUNDING_REQUEST', $r, 'REJECTED', ['decided_by' => Ctx::actor()->id, 'decided_at' => DB::raw('now()'), 'decision_reason' => $reason, 'rejection_resubmittable' => $resubmittable], $reason, ['agent_id' => (int) $r->agent_id]);

            return $r;
        });
    }

    /**
     * A cash-out always needs two different approvers; a top-up needs one unless it is above the company's threshold.
     *
     * @return array{request: object, approval?: object}
     */
    public function approve(string $reference, string $reason): array
    {
        return Tx::run(function () use ($reference, $reason): array {
            $r = $this->lock($reference);
            if (! in_array($r->status, ['SUBMITTED', 'UNDER_REVIEW'], true)) {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $r->status]);
            }
            $me = Ctx::actor()->id;
            if ($r->kind === 'CASHOUT' && (int) $r->reviewer_id === $me) {
                throw DomainError::because('DUAL_APPROVAL_INVALID', 'The person who reviewed a cash-out cannot approve it.');
            }
            $amount = Money::db($r->amount, trim($r->currency));
            $threshold = Settings::row()->dual_credit_threshold;
            $two = $r->kind === 'CASHOUT' || ($threshold !== null && $amount->gt(Money::db($threshold, $amount->currency)));
            $decided = ['decided_by' => $me, 'decided_at' => DB::raw('now()'), 'decision_reason' => $reason];
            if ($two) {
                $approval = $this->approvals->request('FUNDING_REQUEST_APPROVE', 'funding_requests.approve', 'float_funding_request', (int) $r->id, $r->reference,
                    ['request_id' => (int) $r->id, 'reference' => $r->reference, 'agent_id' => (int) $r->agent_id, 'kind' => $r->kind, 'amount' => $r->amount, 'currency' => trim($r->currency)], $reason);
                Machine::move('FUNDING_REQUEST', $r, 'APPROVED', $decided + ['dual_approval_request_id' => $approval->id], $reason, ['agent_id' => (int) $r->agent_id]);

                return ['request' => $r, 'approval' => $approval];
            }
            Machine::move('FUNDING_REQUEST', $r, 'APPROVED', $decided, $reason, ['agent_id' => (int) $r->agent_id]);
            $this->post($r, $reason);

            return ['request' => $r];
        });
    }

    /** @param array<string, mixed> $p */
    public function executeApproved(array $p, Approval $approval): void
    {
        $r = T::lock('float_funding_requests', (int) $p['request_id']);
        if ($r->status !== 'APPROVED' || (int) $r->dual_approval_request_id !== (int) $approval->row->id) {
            throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $r->status]);
        }
        if ($r->kind === 'CASHOUT' && (int) $r->reviewer_id === Ctx::actor()->id) {
            throw DomainError::because('DUAL_APPROVAL_INVALID', 'The person who reviewed a cash-out cannot approve it.');
        }
        $approval->consume();
        $this->post($r, (string) $approval->row->reason);
    }

    /** When the second approval was refused, ran out or failed, the request goes back to review. */
    public function reopen(int $approvalId): void
    {
        Tx::run(static function () use ($approvalId): void {
            $r = T::q('float_funding_requests')->where('dual_approval_request_id', $approvalId)->lockForUpdate()->first();
            if ($r !== null && $r->status === 'APPROVED') {
                Machine::move('FUNDING_REQUEST', $r, 'UNDER_REVIEW', ['decided_by' => null, 'decided_at' => null, 'dual_approval_request_id' => null], 'second approval did not happen', ['agent_id' => (int) $r->agent_id]);
            }
        });
    }

    private function post(object $r, string $reason): void
    {
        $amount = Money::db($r->amount, trim($r->currency));
        if (! hash_equals($r->payload_hash, self::hash((int) $r->agent_id, $r->kind, $amount))) {
            throw new \LogicException('A funding request changed after it was written.');
        }
        $account = $this->ledger->lock((int) $r->agent_id);
        $agent = T::find('agents', (int) $r->agent_id);
        if ($r->kind === 'CASHOUT') {
            if (in_array($agent->status, ['BLOCKED', 'RISK_FROZEN'], true) || T::q('pending_reversals')->where('float_account_id', $account->id)->where('status', 'OUTSTANDING')->exists()) {
                throw DomainError::because('INVALID_STATE_TRANSITION', 'This agent may not take money out now.');
            }
            if (Settings::row()->funding_full_cashout_only) {
                $s = $this->ledger->summary((int) $r->agent_id);
                if (! $s['reserved']->isZero() || ! $s['locked']->isZero() || ! $s['ledger_balance']->equals($amount)) {
                    throw Limits::exceeded('funding_full_cashout_only', $s['ledger_balance']->amount);
                }
            }
            $this->ledger->needAvailable($account, $amount);
        }
        $entry = $this->ledger->append($account, $r->kind === 'TOPUP' ? 'ADMIN_TOPUP' : 'ADMIN_DEDUCTION', $r->kind === 'TOPUP' ? $amount : $amount->negate(),
            ['operation_reference' => 'FFR-'.$r->reference, 'reason' => $reason, 'bank_ref' => $r->agent_bank_ref]);
        Machine::move('FUNDING_REQUEST', $r, 'EXECUTED', ['executed_ledger_entry_id' => $entry, 'executed_at' => DB::raw('now()')], null, ['agent_id' => (int) $r->agent_id]);
    }

    private function lock(string $reference): object
    {
        return T::q('float_funding_requests')->where('reference', $reference)->lockForUpdate()->first() ?? throw DomainError::notFound();
    }

    private static function hash(int $agentId, string $kind, Money $amount): string
    {
        return Ref::hash(['agent_id' => $agentId, 'kind' => $kind, 'amount' => $amount->amount, 'currency' => $amount->currency]);
    }
}
