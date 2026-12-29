<?php

declare(strict_types=1);

namespace App\Modules\Withdrawals;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Alerts;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Machine;
use App\Kernel\Financial\Tx;
use App\Kernel\Money\Money;
use App\Kernel\Security\Vault;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Capability;
use App\Modules\Approvals\Approval;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Deposits\Deposits;
use App\Modules\Emergency\EmergencyGate;
use App\Modules\Features\Features;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\Limits\Limits;
use App\Modules\Providers\AppliesProviderResult;
use App\Modules\Providers\Executor;
use App\Modules\Providers\Integrations;
use App\Modules\Providers\Journal;
use App\Modules\Providers\ProviderResult;
use App\Modules\Registry\ExternalRefs;
use App\Modules\Routing\Routing;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Facades\DB;

/**
 * Player withdrawals, flows 7 to 16 and 24. The player's money is taken or held at the betting site first; an agent pays from
 * their own bank account; only then does the agent's balance grow. After an agent says "I paid", nothing cancels it automatically.
 */
final class Withdrawals implements AppliesProviderResult
{
    public function __construct(private FloatLedger $ledger, private Routing $routing, private ExternalRefs $refs, private EmergencyGate $emergency,
        private Integrations $integrations, private Vault $vault) {}

    /** @param array{number: string, holder: ?string, source: string} $destination */
    public function create(object $session, Money $amount, object $method, array $destination): object
    {
        $i = $this->integrations->get((int) $session->integration_id);
        $this->integrations->assertOpen($i, 'WITHDRAWAL');
        Methods::assertAccountNumber($method, $destination['number'], 'destination.account_number');

        return Tx::run(function () use ($session, $amount, $method, $destination): object {
            $day = Settings::capDay();
            Limits::assertPlayer('WITHDRAWAL', (int) $session->player_ref_id, $day);
            Methods::assertUsable($method, 'WITHDRAWAL');
            Limits::assertBounds('WITHDRAWAL', $method, $amount);
            $this->emergency->assertOpen('WITHDRAWAL', (int) $method->id, (int) $session->integration_id, $amount);
            CheckoutSessions::consume($session);
            $s = Settings::row();
            $id = T::insert('withdrawal_requests', ['reference' => Ref::make('WD'), 'player_ref_id' => $session->player_ref_id, 'integration_id' => $session->integration_id,
                'checkout_session_id' => $session->id, 'payment_method_id' => $method->id, 'amount' => $amount->amount, 'currency' => $amount->currency, 'cap_day' => $day,
                'max_reassignments' => $s->max_reassignments, 'accept_sla_seconds' => $s->withdrawal_accept_sla_seconds, 'processing_sla_seconds' => $s->withdrawal_processing_sla_seconds]);
            $number = trim($destination['number']);
            T::put('withdrawal_payout_destination_snapshots', ['withdrawal_id' => $id, 'payment_method_id' => $method->id, 'destination_masked' => Vault::mask($number),
                'holder_name' => $destination['holder'], 'pii_vault_id' => $this->vault->put('PAYOUT_DESTINATION', $number), 'destination_source' => $destination['source']]);
            $w = T::find('withdrawal_requests', $id);
            Machine::created('WITHDRAWAL', $w);
            Outbox::emit('withdrawal.created', 'WITHDRAWAL', $id, ['reference' => $w->reference], 1);
            Journal::intend((int) $w->integration_id, $w->reference, 'holdWithdrawal', '', $this->request($w));
            Machine::move('WITHDRAWAL', $w, 'HOLD_PENDING');

            return $w;
        });
    }

    /** Flow 8. Finds the first agent. Without one it is tried again until the window ends, then cancelled with the money given back. */
    public function route(int $id): void
    {
        $w = T::find('withdrawal_requests', $id);
        if ($w->status !== 'PLAYER_BALANCE_HELD') {
            return;
        }
        foreach ($this->routing->candidates('WITHDRAWAL', (int) $w->payment_method_id, $w->reference) as $agentId) {
            $over = Tx::run(function () use ($id, $agentId): bool {
                $w = T::lock('withdrawal_requests', $id);
                if ($w->status !== 'PLAYER_BALANCE_HELD') {
                    return true;
                }

                return $this->assign($w, $agentId, 'AGENT_ASSIGNED', null);
            });
            if ($over) {
                return;
            }
        }
        $window = (int) Settings::row()->withdrawal_routing_max_window_seconds;
        if (DB::selectOne('SELECT ?::timestamptz < now() - make_interval(secs => ?) AS late', [$w->routing_started_at ?? $w->updated_at, $window])->late) {
            Tx::run(function () use ($id): void {
                $w = T::lock('withdrawal_requests', $id);
                if ($w->status === 'PLAYER_BALANCE_HELD') {
                    $this->beginCancel($w, Reasons::current('ROUTING_EXHAUSTED'), 'SYSTEM', null, Actor::system());
                }
            });
        }
    }

    public function startProcessing(int $agentId, string $reference, int $version): object
    {
        return Tx::run(function () use ($agentId, $reference, $version): object {
            $w = $this->lockOwn($agentId, $reference, $version);
            Capability::need($agentId, 'handle_withdrawal');
            if ($w->status !== 'AGENT_ASSIGNED') {
                throw $this->wrongState($w);
            }
            Machine::move('WITHDRAWAL', $w, 'PROCESSING', ['processing_started_at' => DB::raw('now()')], null, ['agent_id' => $agentId]);

            return $w;
        });
    }

    /** Flows 9 and 10, chosen by the reason. */
    public function reportIssue(int $agentId, string $reference, int $version, int $reasonId, int $reasonVersion, bool $confirmedUnpaid): object
    {
        return Tx::run(function () use ($agentId, $reference, $version, $reasonId, $reasonVersion, $confirmedUnpaid): object {
            $w = $this->lockOwn($agentId, $reference, $version);
            Capability::need($agentId, 'handle_withdrawal');
            if (! in_array($w->status, ['AGENT_ASSIGNED', 'PROCESSING'], true)) {
                throw $this->wrongState($w);
            }
            $r = Reasons::picked($reasonId, $reasonVersion);
            if ($w->status === 'PROCESSING' && ! $confirmedUnpaid) {
                throw new DomainError('UNPAID_CONFIRMATION_REQUIRED');
            }
            $unpaid = $w->status === 'PROCESSING' ? true : null;
            if ($r->action === 'CANCEL') {
                $this->beginCancel($w, $r, 'AGENT', $unpaid);
            } else {
                $this->redirect($w, $r, 'AGENT', $unpaid, 'REASON:'.$r->code);
            }

            return $w;
        });
    }

    /** Flow 11: the agent paid and gives the bank reference. From here on only proof can change the outcome. */
    /** A company can ask for a payment proof always, or only from a certain amount on. */
    public static function proofRequired(object $w): bool
    {
        $from = Settings::row()->payout_proof_threshold;

        return $from === null ? Features::on('withdrawal_payout_proof_required') : ! Money::db($w->amount, trim($w->currency))->lt(Money::db($from, trim($w->currency)));
    }

    public function claimPayout(int $agentId, string $reference, int $version, string $payoutRef, ?int $proofFileId): object
    {
        $id = (int) T::byRef('withdrawal_requests', $reference)->id;
        try {
            return Tx::run(function () use ($agentId, $reference, $version, $payoutRef, $proofFileId): object {
                $w = $this->lockOwn($agentId, $reference, $version);
                Capability::need($agentId, 'handle_withdrawal');
                if ($w->status !== 'PROCESSING') {
                    throw $this->wrongState($w);
                }
                if ($proofFileId === null && self::proofRequired($w)) {
                    throw DomainError::validation(['proof_upload_id' => 'REQUIRED']);
                }
                $this->claim($w, $payoutRef, ['payout_proof_file_id' => $proofFileId], ['agent_id' => $agentId]);

                return $w;
            });
        } catch (DomainError $e) {
            app(Deposits::class)->reportDuplicate($e, 'WITHDRAWAL', $id);
            throw $e;
        }
    }

    /** The player, or the betting site for its player. Possible until an agent starts to pay. */
    public function cancelByPlayer(object $session, bool $site = false): object
    {
        if (! $site) {
            Features::need('player_withdrawal_cancel');
        }
        $id = (int) (T::q('withdrawal_requests')->where('checkout_session_id', $session->id)->value('id') ?? throw DomainError::notFound());

        return Tx::run(function () use ($id, $session, $site): object {
            $cap = $site ? null : Settings::row()->player_withdrawal_cancels_per_day;
            Tx::advisory(Ctx::tenant().':player:'.$session->player_ref_id);
            $w = T::lock('withdrawal_requests', $id);
            if (! in_array($w->status, ['PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED'], true)) {
                throw $this->wrongState($w);
            }
            if ($cap !== null) {
                $n = DB::selectOne("SELECT count(*) AS n FROM withdrawal_requests WHERE tenant_id = ? AND player_ref_id = ? AND cancel_origin = 'PLAYER' AND cap_day = ?", [Ctx::tenant(), $w->player_ref_id, Settings::capDay()])->n;
                if ($n >= $cap) {
                    throw Limits::capped('player_withdrawal_cancels_per_day', (string) $cap);
                }
            }
            $this->beginCancel($w, Reasons::current('PLAYER_CANCELLED_SYSTEM'), 'PLAYER', null);

            return $w;
        });
    }

    /** Staff cancel, before anyone started paying. A withdrawal in PROCESSING must be frozen first. */
    public function cancelByStaff(string $reference, string $note): object
    {
        $id = (int) T::byRef('withdrawal_requests', $reference)->id;

        return Tx::run(function () use ($id, $note): object {
            $w = T::lock('withdrawal_requests', $id);
            if (! in_array($w->status, ['PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED'], true)) {
                throw $this->wrongState($w);
            }
            $this->beginCancel($w, Reasons::current('ROUTING_EXHAUSTED'), 'STAFF', null, null, $note);

            return $w;
        });
    }

    /** Take the work away from an agent who has not started. */
    public function reassignByStaff(string $reference, string $note): object
    {
        $id = (int) T::byRef('withdrawal_requests', $reference)->id;

        return Tx::run(function () use ($id, $note): object {
            $w = T::lock('withdrawal_requests', $id);
            if ($w->status !== 'AGENT_ASSIGNED') {
                throw $this->wrongState($w);
            }
            $this->redirect($w, Reasons::current('AGENT_UNAVAILABLE_SYSTEM'), 'STAFF', null, 'STAFF');
            Trail::audit('withdrawal.reassigned_by_staff', 'withdrawal_requests', $id, null, ['reference' => $w->reference], $note);

            return $w;
        });
    }

    /** The system takes over: the agent did not accept in time, was blocked, or the hold is close to its end. */
    public function systemRedirect(int $id, string $cause): void
    {
        Tx::run(function () use ($id, $cause): void {
            $w = T::lock('withdrawal_requests', $id);
            if ($w->status === 'AGENT_ASSIGNED') {
                $this->redirect($w, Reasons::current('AGENT_UNAVAILABLE_SYSTEM'), 'SYSTEM', null, $cause, Actor::system());
            }
        });
    }

    public function systemCancel(int $id, string $reasonCode): bool
    {
        return Tx::run(function () use ($id, $reasonCode): bool {
            $w = T::lock('withdrawal_requests', $id);
            if (! in_array($w->status, ['PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED'], true)) {
                return false;
            }
            $this->beginCancel($w, Reasons::current($reasonCode), 'SYSTEM', null, Actor::system());

            return true;
        });
    }

    /** Flow 13. */
    public function freeze(int $id, string $cause, ?string $note = null): bool
    {
        return Tx::run(function () use ($id, $cause, $note): bool {
            $w = T::lock('withdrawal_requests', $id);
            if ($w->status !== 'PROCESSING') {
                if ($cause === 'STAFF') {
                    throw $this->wrongState($w);
                }

                return false;
            }
            Machine::move('WITHDRAWAL', $w, 'FROZEN_FOR_REVIEW', ['frozen_at' => DB::raw('now()'), 'freeze_cause' => $cause], $note ?? $cause,
                ['agent_id' => $this->agentOf($w), 'cause' => $cause], $cause === 'STAFF' ? null : Actor::system());

            return true;
        });
    }

    /** Flows 14, 15, 16: the only three ways out of a frozen withdrawal, always two people. */
    public function resolveFrozen(int $id, string $verdict, ?string $payoutRef, Approval $approval): object
    {
        $w = T::lock('withdrawal_requests', $id);
        if ($w->status !== 'FROZEN_FOR_REVIEW') {
            throw $this->wrongState($w);
        }
        $gone = $w->freeze_cause === 'PROVIDER_HOLD_REVOKED';
        if ($gone && $verdict === 'UNPAID_REDIRECT') {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'The betting site took the balance back, so no other agent may pay. Cancel it.', ['status' => $w->status]);
        }
        $approval->consume();
        if ($verdict === 'PAID') {
            $this->claim($w, (string) $payoutRef, ['resolved_by_staff' => true], ['agent_id' => $this->agentOf($w)]);
        } elseif ($verdict === 'UNPAID_REDIRECT') {
            $this->redirect($w, Reasons::current('AGENT_UNAVAILABLE_SYSTEM'), 'STAFF', true, 'VERIFIED_UNPAID', null, ['resolved_by_staff' => true]);
        } else {
            $this->beginCancel($w, Reasons::current('ROUTING_EXHAUSTED'), 'STAFF', true, null, 'verified unpaid', ['resolved_by_staff' => true], ! $gone);
            if ($gone) {
                Machine::move('WITHDRAWAL', $w, 'CANCELLED', [], 'hold revoked by the betting site');
            }
        }

        return $w;
    }

    /** Flow 24, both exits. A hold that is still alive is first confirmed again (A) or released (B) at the betting site. */
    public function resolveException(int $id, string $verdict, Approval $approval): object
    {
        $w = T::lock('withdrawal_requests', $id);
        if ($w->status !== 'EXCEPTION_REVIEW') {
            throw $this->wrongState($w);
        }
        if (T::q('provider_operations')->where('transaction_ref', $w->reference)->whereIn('status', ['PENDING', 'IN_FLIGHT', 'AMBIGUOUS'])->exists()) {
            throw DomainError::because('PROCESSING_IN_PROGRESS', 'the betting site is still being asked');
        }
        $approval->consume();
        $live = $w->hold_disposition === 'LIVE_CONFIRM_REJECTED';
        $suffix = 'exception:'.$approval->row->id;
        if ($verdict === 'CREDIT_AGENT') {
            if ($live) {
                Journal::intend((int) $w->integration_id, $w->reference, 'confirmWithdrawal', $suffix, $this->request($w) + ['purpose' => 'EXCEPTION_CREDIT']);
            } else {
                $this->exceptionCredit($w, null);
            }
        } elseif ($live) {
            $op = $this->integrations->releaseOperation($this->integrations->get((int) $w->integration_id));
            Journal::intend((int) $w->integration_id, $w->reference, $op, $suffix, $this->request($w) + ['purpose' => 'EXCEPTION_RELEASE']);
        } else {
            Machine::move('WITHDRAWAL', $w, 'EXCEPTION_RESOLVED_UNPAID', ['resolved_by_staff' => true]);
        }

        return $w;
    }

    /** A release the betting site refused can be asked again after someone looked at it there. */
    public function retryRelease(string $reference): object
    {
        $id = (int) T::byRef('withdrawal_requests', $reference)->id;

        return Tx::run(function () use ($id): object {
            $w = T::lock('withdrawal_requests', $id);
            $ops = T::q('provider_operations')->where('transaction_ref', $w->reference)->whereIn('operation_type', ['releaseWithdrawal', 'refundWithdrawal'])->get();
            if ($w->status !== 'PROVIDER_RELEASE_PENDING' || $ops->contains(static fn (object $o): bool => $o->status !== 'FAILED')) {
                throw $this->wrongState($w);
            }
            Journal::intend((int) $w->integration_id, $w->reference, $ops->last()->operation_type, 'retry:'.$ops->count(), $this->request($w));
            Trail::audit('withdrawal.release_retried', 'withdrawal_requests', $id, null, ['reference' => $w->reference]);

            return $w;
        });
    }

    /** The betting site itself proved that the hold is gone. */
    public function holdRevoked(int $id, string $eventRef): void
    {
        Tx::run(function () use ($id, $eventRef): void {
            $w = T::lock('withdrawal_requests', $id);
            $system = Actor::system();
            if ($w->status === 'HOLD_PENDING') {
                Machine::move('WITHDRAWAL', $w, 'HOLD_FAILED', ['failure_code' => 'HOLD_REVOKED', 'provider_finality_ref' => $eventRef], 'hold revoked', [], $system);
            } elseif (in_array($w->status, ['PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED'], true)) {
                $this->beginCancel($w, Reasons::current('PROVIDER_HOLD_REVOKED_SYSTEM'), 'SYSTEM', null, $system, null, [], false);
                Machine::move('WITHDRAWAL', $w, 'CANCELLED', ['provider_finality_ref' => $eventRef], 'hold revoked by the betting site', [], $system);
            } elseif ($w->status === 'PROCESSING') {
                $this->freeze($id, 'PROVIDER_HOLD_REVOKED');
            } elseif ($w->status === 'FROZEN_FOR_REVIEW') {
                T::q('withdrawal_requests')->where('id', $id)->update(['freeze_cause' => 'PROVIDER_HOLD_REVOKED', 'updated_at' => DB::raw('now()')]);
                Trail::audit('withdrawal.hold_revoked', 'withdrawal_requests', $id, ['freeze_cause' => $w->freeze_cause], ['event' => $eventRef]);
                Alerts::raise('P1', 'hold_revoked_while_frozen', $w->reference, 'The betting site took back a hold while people check the payment.', ['reference' => $w->reference]);
            } elseif (in_array($w->status, ['PAYOUT_CLAIMED', 'PROVIDER_CONFIRM_PENDING', 'RECOVERY_PENDING'], true)) {
                Alerts::raise('P1', 'hold_revoked_after_payout', $w->reference, 'The betting site took back a hold after the agent paid.', ['reference' => $w->reference]);
            }
        });
    }

    // ----- betting-site results ----------------------------------------------------------------------------------

    /** Runs in the marker commit: the business row shows that the question was really sent. */
    public function dispatched(object $op): void
    {
        if (isset(T::json($op->request)['purpose'])) {
            return;
        }
        $to = match ($op->operation_type) {
            'confirmWithdrawal' => ['PAYOUT_CLAIMED', 'PROVIDER_CONFIRM_PENDING'],
            'releaseWithdrawal', 'refundWithdrawal' => ['CANCEL_PENDING', 'PROVIDER_RELEASE_PENDING'],
            default => null,
        };
        if ($to === null) {
            return;
        }
        $w = T::q('withdrawal_requests')->where('reference', $op->transaction_ref)->lockForUpdate()->first();
        if ($w->status === $to[0]) {
            Machine::move('WITHDRAWAL', $w, $to[1], [], null, [], Actor::system());
        }
    }

    public function applied(object $op, ProviderResult $r): void
    {
        $w = T::q('withdrawal_requests')->where('reference', $op->transaction_ref)->lockForUpdate()->first();
        $purpose = T::json($op->request)['purpose'] ?? null;
        match (true) {
            $op->operation_type === 'holdWithdrawal' => $this->holdApplied($w, $r),
            $purpose !== null => $this->exceptionApplied($w, $op, $r, $purpose),
            $op->operation_type === 'confirmWithdrawal' => $this->confirmApplied($w, $op, $r),
            default => $this->releaseApplied($w, $r),
        };
    }

    private function holdApplied(object $w, ProviderResult $r): void
    {
        if ($w->status !== 'HOLD_PENDING') {
            return;
        }
        $system = Actor::system();
        if ($r->kind === 'SUCCESS') {
            $life = $this->integrations->get((int) $w->integration_id)->hold_lifetime_seconds;
            Machine::move('WITHDRAWAL', $w, 'PLAYER_BALANCE_HELD', ['provider_hold_ref' => $r->ref, 'routing_started_at' => DB::raw('now()'),
                'hold_expires_at' => $r->holdExpiresAt ?? ($life === null ? null : DB::raw("now() + interval '".(int) $life." seconds'"))], null, [], $system);
        } elseif ($r->kind === 'FAILED') {
            Machine::move('WITHDRAWAL', $w, 'HOLD_FAILED', ['failure_code' => $r->code], $r->code, [], $system);
        }
        // Unclear: stays HOLD_PENDING. No agent ever sees a withdrawal without a proven hold.
    }

    private function confirmApplied(object $w, object $op, ProviderResult $r): void
    {
        if (! in_array($w->status, ['PAYOUT_CLAIMED', 'PROVIDER_CONFIRM_PENDING', 'RECOVERY_PENDING'], true)) {
            return;
        }
        $system = Actor::system();
        $facts = ['agent_id' => $this->agentOf($w)];
        if ($r->kind === 'SUCCESS') {
            $this->credit($w, $op, $r, $facts);
        } elseif ($r->kind === 'FAILED') {
            $gone = in_array($r->code, ['HOLD_NOT_FOUND', 'HOLD_EXPIRED', 'HOLD_REVOKED'], true);
            Machine::move('WITHDRAWAL', $w, 'EXCEPTION_REVIEW', ['hold_disposition' => $gone ? 'LAPSED_OR_NOT_FOUND' : 'LIVE_CONFIRM_REJECTED', 'failure_code' => $r->code], $r->code, $facts, $system);
        } elseif ($w->status !== 'RECOVERY_PENDING') {
            Machine::move('WITHDRAWAL', $w, 'RECOVERY_PENDING', [], $r->code, $facts, $system);
        }
    }

    private function releaseApplied(object $w, ProviderResult $r): void
    {
        if (! in_array($w->status, ['CANCEL_PENDING', 'PROVIDER_RELEASE_PENDING'], true)) {
            return;
        }
        if ($r->kind === 'SUCCESS') {
            Machine::move('WITHDRAWAL', $w, 'CANCELLED', ['provider_finality_ref' => $r->ref], null, [], Actor::system());
        } elseif ($r->kind === 'FAILED') {
            Alerts::raise('P1', 'release_refused', $w->reference, 'The betting site refused to give the held money back to a player.', ['reference' => $w->reference, 'code' => $r->code]);
        }
    }

    private function exceptionApplied(object $w, object $op, ProviderResult $r, string $purpose): void
    {
        if ($w->status !== 'EXCEPTION_REVIEW' || $r->kind === 'AMBIGUOUS') {
            return;
        }
        if ($purpose === 'EXCEPTION_CREDIT') {
            $r->kind === 'SUCCESS'
                ? $this->credit($w, $op, $r, ['agent_id' => $this->agentOf($w)], ['resolved_by_staff' => true])
                : $this->exceptionCredit($w, (int) $op->id);
        } elseif ($r->kind === 'SUCCESS') {
            Machine::move('WITHDRAWAL', $w, 'EXCEPTION_RESOLVED_UNPAID', ['provider_finality_ref' => $r->ref, 'resolved_by_staff' => true], null, [], Actor::system());
        } else {
            Alerts::raise('P1', 'exception_release_refused', $w->reference, 'The betting site refused to release a disputed hold.', ['reference' => $w->reference, 'code' => $r->code]);
        }
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $set
     */
    private function credit(object $w, object $op, ProviderResult $r, array $facts, array $set = []): void
    {
        $account = $this->ledger->lock($facts['agent_id']);
        $this->assertNotCredited($w->reference);
        $this->ledger->append($account, 'WITHDRAWAL_CREDIT', Money::db($w->amount, trim($w->currency)), ['transaction_reference' => $w->reference, 'provider_operation_id' => (int) $op->id], Actor::system());
        Machine::move('WITHDRAWAL', $w, 'CONFIRMED', $set + ['provider_finality_ref' => $r->ref], null, $facts, Actor::system());
        $this->refs->settle((int) $w->payout_external_ref_id, 'SUCCESSFUL');
    }

    private function exceptionCredit(object $w, ?int $operationId): void
    {
        $agentId = $this->agentOf($w);
        $account = $this->ledger->lock($agentId);
        $this->assertNotCredited($w->reference);
        $this->ledger->append($account, 'WITHDRAWAL_EXCEPTION_CREDIT', Money::db($w->amount, trim($w->currency)),
            ['transaction_reference' => $w->reference, 'provider_operation_id' => $operationId, 'reason' => 'Paid by the agent; the betting site no longer held the money']);
        Machine::move('WITHDRAWAL', $w, 'EXCEPTION_RESOLVED_CREDIT_AGENT', ['resolved_by_staff' => true], null, ['agent_id' => $agentId]);
        $this->refs->settle((int) $w->payout_external_ref_id, 'SUCCESSFUL');
    }

    /** The two credit types exclude each other; the caller holds the account lock. */
    private function assertNotCredited(string $reference): void
    {
        if (T::q('agent_float_ledger_entries')->where('transaction_reference', $reference)->whereIn('entry_type', ['WITHDRAWAL_CREDIT', 'WITHDRAWAL_EXCEPTION_CREDIT'])->exists()) {
            throw new \LogicException('This withdrawal was already credited.');
        }
    }

    // ----- building blocks ---------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $set
     * @param  array<string, mixed>  $facts
     */
    private function claim(object $w, string $payoutRef, array $set, array $facts): void
    {
        $ref = $this->refs->claim((int) $w->payment_method_id, $payoutRef, 'WITHDRAWAL_PAYOUT', (int) $w->id);
        Journal::intend((int) $w->integration_id, $w->reference, 'confirmWithdrawal', '', $this->request($w));
        Machine::move('WITHDRAWAL', $w, 'PAYOUT_CLAIMED', $set + ['payout_external_ref_id' => $ref], null, $facts);
    }

    /** @param array<string, mixed> $set */
    private function beginCancel(object $w, object $reason, string $origin, ?bool $unpaid, ?Actor $actor = null, ?string $note = null, array $set = [], bool $askProvider = true): void
    {
        if ($askProvider) {
            $i = $this->integrations->get((int) $w->integration_id);
            if (! $this->integrations->withdrawalsPossible($i)) {
                throw DomainError::because('PROVIDER_UNAVAILABLE', 'release');
            }
            Journal::intend((int) $w->integration_id, $w->reference, $this->integrations->releaseOperation($i), '', $this->request($w));
        }
        Reasons::snapshot($w, $reason, $unpaid, $origin, null);
        $cause = match ($origin) {
            'PLAYER' => 'PLAYER_CANCELLED', 'STAFF' => 'STAFF_CANCELLED', default => 'CANCELLED:'.$reason->code
        };
        $agentId = $this->revoke($w, $cause);
        Machine::move('WITHDRAWAL', $w, 'CANCEL_PENDING', $set + ['cancel_origin' => $origin, 'agent_confirmed_unpaid' => $unpaid], $note ?? $reason->code, ['agent_id' => $agentId, 'reason' => $reason->code], $actor);
    }

    /**
     * Same hold, same destination, same reference; a different agent who never had it before.
     *
     * @param  array<string, mixed>  $set
     */
    private function redirect(object $w, object $reason, string $by, ?bool $unpaid, string $cause, ?Actor $actor = null, array $set = []): void
    {
        Reasons::snapshot($w, $reason, $unpaid, $by, null);
        $prior = T::q('withdrawal_assignments')->where('withdrawal_id', $w->id)->pluck('agent_id')->map(static fn ($v): int => (int) $v)->all();
        $from = $this->revoke($w, $cause);
        // The version moves now, so a late action by the previous agent can never match again.
        T::q('withdrawal_requests')->where('id', $w->id)->update(['assignment_version' => $w->assignment_version + 1]);
        $w->assignment_version++;
        if ($w->redirect_count < $w->max_reassignments) {
            foreach ($this->routing->candidates('WITHDRAWAL', (int) $w->payment_method_id, $w->reference, $prior) as $agentId) {
                if ($this->assign($w, $agentId, 'withdrawal.redirected', $actor, $set + ['redirect_count' => $w->redirect_count + 1], $from)) {
                    return;
                }
            }
        }
        $this->beginCancel($w, Reasons::current('ROUTING_EXHAUSTED'), 'SYSTEM', $unpaid, Actor::system(), null, $set);
    }

    /** @param array<string, mixed> $set */
    private function assign(object $w, int $agentId, string $event, ?Actor $actor, array $set = [], ?int $from = null): bool
    {
        $agent = T::find('agents', $agentId);
        $amount = Money::db($w->amount, trim($w->currency));
        $day = Settings::capDay();
        // Only to serialise the limits; a withdrawal reserves nothing from the agent.
        $this->ledger->lock($agentId);
        if (! $this->routing->stillEligible($agent, 'WITHDRAWAL', (int) $w->payment_method_id) || Limits::agentRefusal('WITHDRAWAL', $agentId, (int) $w->payment_method_id, $amount, $day) !== null) {
            return false;
        }
        $first = $event === 'AGENT_ASSIGNED';
        $version = $first ? (int) $w->assignment_version + 1 : (int) $w->assignment_version;
        T::put('withdrawal_assignments', ['withdrawal_id' => $w->id, 'agent_id' => $agentId, 'assignment_version' => $version, 'cap_day' => $day,
            'effective_parent_agent_id' => T::q('agent_hierarchy_current')->where('agent_id', $agentId)->value('parent_agent_id')]);
        Machine::move('WITHDRAWAL', $w, 'AGENT_ASSIGNED', $set + ['assignment_version' => $version, 'processing_started_at' => null, 'sla_alerted_at' => null], null,
            ['agent_id' => $agentId, 'previous_agent_id' => $from], $actor ?? ($first ? Actor::system() : null), $first ? null : $event);

        return true;
    }

    private function revoke(object $w, string $cause): ?int
    {
        $a = T::q('withdrawal_assignments')->where('withdrawal_id', $w->id)->whereNull('revoked_at')->first();
        if ($a === null) {
            return null;
        }
        T::q('withdrawal_assignments')->where('id', $a->id)->update(['revoked_at' => DB::raw('now()'), 'revoke_cause' => $cause]);

        return (int) $a->agent_id;
    }

    public function agentOf(object $w): int
    {
        return (int) (T::q('withdrawal_assignments')->where('withdrawal_id', $w->id)->whereNull('revoked_at')->value('agent_id') ?? throw new DomainError('INVALID_STATE_TRANSITION'));
    }

    private function lockOwn(int $agentId, string $reference, int $version): object
    {
        $w = T::q('withdrawal_requests')->where('reference', $reference)->lockForUpdate()->first();
        // A stranger learns nothing; a former assignee learns that the work moved on.
        if ($w === null || ! T::q('withdrawal_assignments')->where(['withdrawal_id' => $w->id, 'agent_id' => $agentId])->exists()) {
            throw DomainError::notFound();
        }
        if ((int) $w->assignment_version !== $version || ! T::q('withdrawal_assignments')->where(['withdrawal_id' => $w->id, 'agent_id' => $agentId])->whereNull('revoked_at')->exists()) {
            throw new DomainError('STALE_ASSIGNMENT_VERSION');
        }

        return $w;
    }

    /** @return array<string, mixed> */
    private function request(object $w): array
    {
        return Executor::amountRequest(T::find('player_refs', (int) $w->player_ref_id), Money::db($w->amount, trim($w->currency))) + ['provider_ref' => $w->provider_hold_ref];
    }

    private function wrongState(object $w): DomainError
    {
        return DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $w->status, 'resource_version' => (int) $w->version]);
    }
}
