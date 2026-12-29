<?php

declare(strict_types=1);

namespace App\Http\Office;

use App\Kernel\Errors\DomainError;
use App\Kernel\Http\In;
use App\Kernel\Http\Page;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Approvals\Approvals;
use App\Modules\Authorization\Access;
use App\Modules\Deposits\Deposits;
use App\Modules\Files\Files;
use App\Modules\FloatLedger\LedgerCommands;
use App\Modules\PaymentSearches\PaymentSearches;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\Lookup;
use App\Modules\Views\Show;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Deposits, withdrawals, manual deposits and the support search. */
final class OfficeWork
{
    private const DEPOSIT_GROUPS = [
        'open' => ['CREATED', 'AGENT_ASSIGNED', 'AWAITING_PAYMENT', 'PAYMENT_SUBMITTED', 'PROVIDER_CREDIT_PENDING', 'RECOVERY_PENDING'],
        'waiting_for_agent' => ['PAYMENT_SUBMITTED'], 'stuck' => ['RECOVERY_PENDING'], 'confirmed' => ['CONFIRMED'],
        'not_paid' => ['EXPIRED', 'PAYMENT_NOT_FOUND', 'NO_AGENT_AVAILABLE', 'FAILED_PROVIDER'],
    ];

    private const WITHDRAWAL_GROUPS = [
        'open' => ['CREATED', 'HOLD_PENDING', 'PLAYER_BALANCE_HELD', 'AGENT_ASSIGNED', 'PROCESSING', 'PAYOUT_CLAIMED', 'PROVIDER_CONFIRM_PENDING', 'CANCEL_PENDING', 'PROVIDER_RELEASE_PENDING'],
        'frozen' => ['FROZEN_FOR_REVIEW'], 'problem' => ['EXCEPTION_REVIEW', 'RECOVERY_PENDING'], 'confirmed' => ['CONFIRMED', 'EXCEPTION_RESOLVED_CREDIT_AGENT'],
        'cancelled' => ['CANCELLED', 'HOLD_FAILED', 'EXCEPTION_RESOLVED_UNPAID'],
    ];

    public function __construct(private Access $access) {}

    public function deposits(Request $request): JsonResponse
    {
        return $this->page($request, Show::deposits(), 'd', self::DEPOSIT_GROUPS, static fn (object $d): array => Show::deposit($d, true), ['customized' => static fn (Builder $q) => $q->where('d.customization_type', '<>', 'NONE'), 'reversed' => static fn (Builder $q) => $q->where('d.provider_reversal_status', 'REPORTED')]);
    }

    public function deposit(string $ref): JsonResponse
    {
        $d = Show::deposits()->where('d.reference', $ref)->first() ?? throw DomainError::notFound();
        $x = Show::depositDetail($d, true);
        if (! $this->access->has('deposits.view_payment_proof')) {
            unset($x['proof']);
        }

        return response()->json(['data' => $x + ['operations' => Show::operations($ref), 'notes' => app(Lookup::class)->notes('DEPOSIT', (int) $d->id), 'approvals' => $this->approvals($ref),
            'ledger_entry_id' => T::q('agent_float_ledger_entries')->where('transaction_reference', $ref)->where('entry_type', 'DEPOSIT_DEBIT')->value('id')]]);
    }

    /** Yes needs a second person; no does not move money and needs one. */
    public function answerDeposit(Request $request, Deposits $deposits, Approvals $approvals, string $ref): JsonResponse
    {
        $in = In::take($request, ['answer' => 'required|in:CONFIRM,NOT_FOUND', 'amount' => 'nullable|array', 'reason' => 'required|string|min:5|max:500', 'bank_reference' => 'nullable|string|min:4|max:100', 'evidence' => 'nullable|array|max:10', 'evidence.*' => 'string|max:60']);
        if ($in['answer'] === 'NOT_FOUND') {
            $this->access->need('deposits.resolve_on_behalf_pnf');
            $deposits->paymentNotFound($ref, null, $in['reason'], true);

            return $this->deposit($ref);
        }
        $this->access->need('deposits.resolve_on_behalf_confirm');
        $d = T::byRef('deposit_requests', $ref);
        if ($d->status !== 'PAYMENT_SUBMITTED') {
            throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $d->status]);
        }
        if ($in['bank_reference'] === null && T::q('deposit_payment_submissions')->where('deposit_id', $d->id)->value('external_ref_id') === null) {
            throw DomainError::validation(['bank_reference' => 'REQUIRED']);
        }
        $amount = $in['amount'] === null ? null : Money::parse($in['amount'], trim($d->currency));
        $cap = Settings::row()->on_behalf_max;
        $confirmed = $amount ?? Money::db($d->requested_amount, trim($d->currency));
        if ($cap === null || $confirmed->gt(Money::db($cap, $confirmed->currency))) {
            throw DomainError::because('LIMIT_EXCEEDED', $cap === null ? 'Set a limit for confirming on behalf of agents first.' : null, ['limit_key' => 'on_behalf_max', 'bound' => $cap ?? '0.00']);
        }
        $a = $approvals->request('DEPOSIT_CONFIRM_ON_BEHALF', 'deposits.resolve_on_behalf_confirm', 'deposit_request', (int) $d->id, $ref, ['reference' => $ref, 'amount' => $amount?->amount, 'currency' => trim($d->currency), 'bank_reference' => $in['bank_reference']], $in['reason'], Files::evidence($in['evidence']));

        return response()->json(['data' => ['approval' => Approvals::wire($a)]], 202);
    }

    public function searches(Request $request): JsonResponse
    {
        $in = In::take($request, ['status' => 'nullable|in:open,closed']);
        $q = PaymentSearches::query()->when($in['status'] === 'open', static fn ($q) => $q->whereNull('p.closed_at'))->when($in['status'] === 'closed', static fn ($q) => $q->whereNotNull('p.closed_at'));
        $pictures = $this->access->has('deposits.view_payment_proof');

        return response()->json(Page::of($q, $request, static fn (object $p): array => ($pictures ? [] : ['pictures' => []]) + PaymentSearches::wire($p, true), 'p.id'));
    }

    /** Only staff may tell a player that the money is really not there. */
    public function searchNotFound(Request $request, PaymentSearches $searches, string $ref): JsonResponse
    {
        $searches->notFound($ref, $this->reason($request));

        return response()->json(['data' => PaymentSearches::wire(PaymentSearches::query()->where('p.reference', $ref)->first() ?? throw DomainError::notFound(), true)]);
    }

    /** The betting site took a credit back. Either the agent gets the money again (two people), or not. */
    public function answerReversal(Request $request, LedgerCommands $ledger, string $ref): JsonResponse
    {
        $in = In::take($request, ['outcome' => 'required|in:AGENT_RECREDITED,NO_RECREDIT', 'reason' => 'required|string|min:5|max:500', 'evidence' => 'nullable|array|max:10', 'evidence.*' => 'string|max:60']);
        if ($in['outcome'] === 'NO_RECREDIT') {
            $ledger->refuseRecredit($ref, $in['reason']);

            return response()->json(['data' => ['done' => true]]);
        }
        $entry = T::q('agent_float_ledger_entries')->where('transaction_reference', $ref)->whereIn('entry_type', ['DEPOSIT_DEBIT', 'MANUAL_DEPOSIT_DEBIT'])->value('id') ?? throw DomainError::notFound();
        $r = $ledger->reverse((int) $entry, 'recredit:'.$ref, $in['reason'], Files::evidence($in['evidence']));

        return response()->json(['data' => ['approval' => Approvals::wire($r['approval'])]], 202);
    }

    public function manuals(Request $request): JsonResponse
    {
        return $this->page($request, Show::manuals()->where('d.status', '<>', 'DRAFT'), 'd', ['open' => ['PROVIDER_CREDIT_PENDING', 'RECOVERY_PENDING'], 'confirmed' => ['CONFIRMED'], 'not_paid' => ['FAILED_PROVIDER']], static fn (object $d): array => Show::manual($d, true), []);
    }

    public function manual(string $ref): JsonResponse
    {
        $d = Show::manuals()->where('d.reference', $ref)->first() ?? throw DomainError::notFound();

        return response()->json(['data' => Show::manual($d, true) + ['timeline' => Show::timeline('MANUAL_DEPOSIT', (int) $d->id, true), 'operations' => Show::operations($ref), 'notes' => app(Lookup::class)->notes('MANUAL_DEPOSIT', (int) $d->id), 'approvals' => $this->approvals($ref), 'provider_reversal' => $d->provider_reversal_status]]);
    }

    public function withdrawals(Request $request): JsonResponse
    {
        return $this->page($request, Show::withdrawals(), 'w', self::WITHDRAWAL_GROUPS, static fn (object $w): array => Show::withdrawal($w, true), []);
    }

    public function withdrawal(string $ref): JsonResponse
    {
        $w = $this->row($ref);

        return response()->json(['data' => Show::withdrawalDetail($w, true) + ['notes' => app(Lookup::class)->notes('WITHDRAWAL', (int) $w->id), 'approvals' => $this->approvals($ref)]]);
    }

    public function revealDestination(string $ref): JsonResponse
    {
        return response()->json(['data' => Show::withdrawalDetail($this->row($ref), true, true)['destination']]);
    }

    public function cancelWithdrawal(Request $request, Withdrawals $withdrawals, string $ref): JsonResponse
    {
        $withdrawals->cancelByStaff($ref, $this->reason($request));

        return $this->withdrawal($ref);
    }

    public function reassignWithdrawal(Request $request, Withdrawals $withdrawals, string $ref): JsonResponse
    {
        $withdrawals->reassignByStaff($ref, $this->reason($request));

        return $this->withdrawal($ref);
    }

    public function freezeWithdrawal(Request $request, Withdrawals $withdrawals, string $ref): JsonResponse
    {
        $withdrawals->freeze((int) T::byRef('withdrawal_requests', $ref)->id, 'STAFF', $this->reason($request));

        return $this->withdrawal($ref);
    }

    /** Was the player paid or not? The answer needs proof and a second person. */
    public function resolveFrozen(Request $request, Approvals $approvals, string $ref): JsonResponse
    {
        $in = In::take($request, ['verdict' => 'required|in:PAID,UNPAID_REDIRECT,UNPAID_CANCEL', 'payout_reference' => 'nullable|required_if:verdict,PAID|string|min:4|max:100', 'reason' => 'required|string|min:5|max:500', 'evidence' => 'nullable|array|max:10', 'evidence.*' => 'string|max:60']);
        $permission = 'withdrawals.resolve_frozen_'.strtolower($in['verdict']);
        $this->access->need($permission);
        $w = T::byRef('withdrawal_requests', $ref);
        if ($w->status !== 'FROZEN_FOR_REVIEW') {
            throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $w->status]);
        }
        if ($in['verdict'] === 'UNPAID_REDIRECT' && $w->freeze_cause === 'PROVIDER_HOLD_REVOKED') {
            throw DomainError::because('INVALID_STATE_TRANSITION', 'The betting site took the balance back, so no other agent may pay. Cancel it.', ['status' => $w->status]);
        }
        $a = $approvals->request('FROZEN_EXIT', $permission, 'withdrawal_request', (int) $w->id, $ref, ['withdrawal_id' => (int) $w->id, 'verdict' => $in['verdict'], 'payout_reference' => $in['payout_reference']], $in['reason'], Files::evidence($in['evidence']));

        return response()->json(['data' => ['approval' => Approvals::wire($a)]], 202);
    }

    public function resolveException(Request $request, Approvals $approvals, string $ref): JsonResponse
    {
        $in = In::take($request, ['verdict' => 'required|in:CREDIT_AGENT,CONFIRM_UNPAID', 'reason' => 'required|string|min:5|max:500', 'evidence' => 'nullable|array|max:10', 'evidence.*' => 'string|max:60']);
        $w = T::byRef('withdrawal_requests', $ref);
        if ($w->status !== 'EXCEPTION_REVIEW') {
            throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $w->status]);
        }
        $a = $approvals->request('POST_PAYOUT_EXCEPTION', 'withdrawals.resolve_post_payout_exception', 'withdrawal_request', (int) $w->id, $ref, ['withdrawal_id' => (int) $w->id, 'verdict' => $in['verdict']], $in['reason'], Files::evidence($in['evidence']));

        return response()->json(['data' => ['approval' => Approvals::wire($a)]], 202);
    }

    public function retryRelease(Withdrawals $withdrawals, string $ref): JsonResponse
    {
        $withdrawals->retryRelease($ref);

        return $this->withdrawal($ref);
    }

    public function search(Request $request, Lookup $lookup): JsonResponse
    {
        return response()->json(['data' => $lookup->search(In::take($request, ['q' => 'required|string|max:100'])['q'])]);
    }

    public function history(Lookup $lookup, string $ref): JsonResponse
    {
        return response()->json(['data' => $lookup->history($ref)]);
    }

    public function note(Request $request, Lookup $lookup, string $ref): JsonResponse
    {
        $lookup->note($ref, In::take($request, ['text' => 'required|string|min:2|max:2000'])['text']);

        return $this->history($lookup, $ref);
    }

    public function upload(Request $request, Files $files): JsonResponse
    {
        $in = In::take($request, ['file' => 'required|file', 'purpose' => 'nullable|in:EVIDENCE,BRANDING']);
        $purpose = $in['purpose'] ?? 'EVIDENCE';
        if ($purpose === 'BRANDING') {
            $this->access->need('settings.branding.edit');
        }
        $f = $files->store($in['file'], $purpose, 'TENANT', (int) Ctx::actor()->id);

        return response()->json(['data' => Files::wire((int) $f->id)], 201);
    }

    public function file(Files $files, string $ref): Response
    {
        $f = T::byRef('files', $ref, 'public_ref');
        match ($f->class) {
            'DEPOSIT_PROOF', 'PAYOUT_PROOF' => $this->access->need('deposits.view_payment_proof'), 'FUNDING_PROOF' => $this->access->needAny('funding_requests.review', 'funding_requests.approve'),
            'EXPORT' => (int) $f->owner_id === Ctx::actor()->id || throw DomainError::notFound(), default => null
        };

        return $files->show($ref);
    }

    private function row(string $ref): object
    {
        return Show::withdrawals()->where('w.reference', $ref)->first() ?? throw DomainError::notFound();
    }

    private function reason(Request $request): string
    {
        return In::take($request, ['reason' => 'required|string|min:5|max:500'])['reason'];
    }

    /** @return list<array<string, mixed>> */
    private function approvals(string $ref): array
    {
        return T::q('dual_approval_requests')->where('resource_ref', $ref)->orderByDesc('id')->limit(10)->get()->map(static fn (object $a): array => Approvals::wire($a))->all();
    }

    /**
     * @param  array<string, list<string>>  $groups
     * @param  callable(object): array<string, mixed>  $map
     * @param  array<string, callable(Builder): mixed>  $extra
     */
    private function page(Request $request, Builder $q, string $t, array $groups, callable $map, array $extra): JsonResponse
    {
        $in = In::take($request, ['show' => 'nullable|in:'.implode(',', [...array_keys($groups), ...array_keys($extra), 'all']), 'status' => 'nullable|string|max:40', 'agent' => 'nullable|string|max:40', 'player' => 'nullable|string|max:100',
            'method' => 'nullable|string|max:40', 'q' => 'nullable|string|max:60', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $tz = Settings::tenant()->timezone;
        if (isset($extra[$in['show']])) {
            $extra[$in['show']]($q);
        }
        $q->when(isset($groups[$in['show']]), static fn ($q) => $q->whereIn("$t.status", $groups[$in['show']]))->when($in['status'] !== null, static fn ($q) => $q->where("$t.status", $in['status']))
            ->when($in['agent'] !== null, static fn ($q) => $q->where('g.public_ref', $in['agent']))->when($in['player'] !== null, static fn ($q) => $q->where('p.provider_player_id', $in['player']))
            ->when($in['method'] !== null, static fn ($q) => $q->where('c.code', $in['method']))->when($in['q'] !== null, static fn ($q) => $q->where("$t.reference", strtoupper(trim($in['q']))))
            ->when($in['from'] !== null, static fn ($q) => $q->whereRaw("$t.created_at >= ?::date::timestamp AT TIME ZONE ?", [$in['from'], $tz]))->when($in['to'] !== null, static fn ($q) => $q->whereRaw("$t.created_at < (?::date + 1)::timestamp AT TIME ZONE ?", [$in['to'], $tz]));

        return response()->json(Page::of($q, $request, $map, "$t.id"));
    }
}
