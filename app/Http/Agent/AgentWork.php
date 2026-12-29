<?php

declare(strict_types=1);

namespace App\Http\Agent;

use App\Kernel\Errors\DomainError;
use App\Kernel\Http\In;
use App\Kernel\Http\Page;
use App\Kernel\Money\Money;
use App\Kernel\Security\Vault;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Capability;
use App\Modules\Authorization\Access;
use App\Modules\Deposits\Deposits;
use App\Modules\Emergency\EmergencyGate;
use App\Modules\Files\Files;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\Limits\Limits;
use App\Modules\ManualDeposits\ManualDeposits;
use App\Modules\PaymentSearches\PaymentSearches;
use App\Modules\Presence\Presence;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\Show;
use App\Modules\Withdrawals\Reasons;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** What an agent works on: deposits, withdrawals and manual deposits. An agent only ever sees their own. */
final class AgentWork
{
    private const OPEN_DEPOSITS = ['AWAITING_PAYMENT', 'PAYMENT_SUBMITTED', 'PROVIDER_CREDIT_PENDING', 'RECOVERY_PENDING'];

    private const OPEN_WITHDRAWALS = ['AGENT_ASSIGNED', 'PROCESSING', 'FROZEN_FOR_REVIEW', 'PAYOUT_CLAIMED', 'PROVIDER_CONFIRM_PENDING', 'RECOVERY_PENDING'];

    public function home(FloatLedger $ledger): JsonResponse
    {
        $me = self::me();
        $day = Settings::capDay();
        $today = DB::selectOne("SELECT count(*) FILTER (WHERE d.status = 'CONFIRMED') AS deposits, coalesce(sum(d.confirmed_amount), 0) AS deposit_amount, count(*) AS given FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id WHERE a.tenant_id = ? AND a.agent_id = ? AND a.cap_day = ?", [Ctx::tenant(), $me, $day]);
        $paid = DB::selectOne("SELECT count(*) AS n, coalesce(sum(w.amount), 0) AS amount FROM withdrawal_assignments a JOIN withdrawal_requests w ON w.id = a.withdrawal_id WHERE a.tenant_id = ? AND a.agent_id = ? AND a.revoked_at IS NULL AND a.cap_day = ? AND w.status IN ('CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT')", [Ctx::tenant(), $me, $day]);
        $cur = trim(Settings::currency());

        return response()->json(['data' => [
            'balance' => $ledger->wire($me), 'today' => ['deposits' => (int) $today->deposits, 'deposit_amount' => Money::db($today->deposit_amount, $cur)->wire(), 'withdrawals' => (int) $paid->n, 'withdrawal_amount' => Money::db($paid->amount, $cur)->wire()],
            'deposits' => $this->mineDeposits()->whereIn('d.status', self::OPEN_DEPOSITS)->orderByRaw("d.status = 'PAYMENT_SUBMITTED' DESC, d.id DESC")->limit(20)->get()->map(static fn (object $d): array => Show::deposit($d))->all(),
            'withdrawals' => $this->mineWithdrawals()->whereIn('w.status', self::OPEN_WITHDRAWALS)->orderBy('w.id')->limit(20)->get()->map(static fn (object $w): array => Show::withdrawal($w))->all(),
            'state' => $this->state()]]);
    }

    /** Cheap: asked every few seconds when the live connection is down. */
    public function sync(): JsonResponse
    {
        return response()->json(['data' => $this->state()]);
    }

    public function deposits(Request $request): JsonResponse
    {
        $in = In::take($request, ['show' => 'nullable|in:open,done,all', 'q' => 'nullable|string|max:60', 'method' => 'nullable|string|max:40']);
        $q = $this->mineDeposits()->when($in['show'] === 'open', static fn ($q) => $q->whereIn('d.status', self::OPEN_DEPOSITS))->when($in['show'] === 'done', static fn ($q) => $q->whereNotNull('d.finalized_at'))
            ->when($in['method'] !== null, static fn ($q) => $q->where('c.code', $in['method']))->when($in['q'] !== null, static fn ($q) => $q->where(static fn ($x) => $x->where('d.reference', strtoupper($in['q']))->orWhere('s.external_ref_submitted', $in['q'])->orWhere('d.typed_ref', $in['q'])));

        return response()->json(Page::of($q, $request, static fn (object $d): array => Show::deposit($d), 'd.id'));
    }

    public function deposit(string $ref): JsonResponse
    {
        return response()->json(['data' => $this->showDeposit($ref)]);
    }

    public function confirm(Request $request, Deposits $deposits, string $ref): JsonResponse
    {
        $in = In::take($request, ['amount' => 'nullable|array', 'verified' => 'required|accepted', 'bank_reference' => 'nullable|string|min:4|max:100']);
        $deposits->confirm($ref, $in['amount'] === null ? null : Money::parse($in['amount'], trim(Settings::currency())), self::me(), bankRef: $in['bank_reference']);

        return response()->json(['data' => $this->showDeposit($ref)]);
    }

    public function notFound(Request $request, Deposits $deposits, string $ref): JsonResponse
    {
        $in = In::take($request, ['note' => 'nullable|string|max:300']);
        $deposits->paymentNotFound($ref, self::me(), $in['note']);

        return response()->json(['data' => $this->showDeposit($ref)]);
    }

    public function withdrawals(Request $request): JsonResponse
    {
        $in = In::take($request, ['show' => 'nullable|in:open,done,all', 'q' => 'nullable|string|max:60']);
        $q = $this->mineWithdrawals()->when($in['show'] === 'open', static fn ($q) => $q->whereIn('w.status', self::OPEN_WITHDRAWALS))->when($in['show'] === 'done', static fn ($q) => $q->whereNotNull('w.finalized_at'))
            ->when($in['q'] !== null, static fn ($q) => $q->where('w.reference', strtoupper($in['q'])));

        return response()->json(Page::of($q, $request, static fn (object $w): array => Show::withdrawal($w), 'w.id'));
    }

    public function withdrawal(string $ref): JsonResponse
    {
        return response()->json(['data' => $this->showWithdrawal($ref)]);
    }

    public function start(Request $request, Withdrawals $withdrawals, string $ref): JsonResponse
    {
        $in = In::take($request, ['assignment_version' => 'required|integer']);
        $withdrawals->startProcessing(self::me(), $ref, (int) $in['assignment_version']);

        return response()->json(['data' => $this->showWithdrawal($ref)]);
    }

    public function report(Request $request, Withdrawals $withdrawals, string $ref): JsonResponse
    {
        $in = In::take($request, ['assignment_version' => 'required|integer', 'reason_id' => 'required|integer', 'reason_version' => 'required|integer', 'not_paid' => 'nullable|boolean']);
        $w = $withdrawals->reportIssue(self::me(), $ref, (int) $in['assignment_version'], (int) $in['reason_id'], (int) $in['reason_version'], (bool) $in['not_paid']);

        return response()->json(['data' => ['reference' => $w->reference, 'gone' => true]]);
    }

    public function claim(Request $request, Withdrawals $withdrawals, string $ref): JsonResponse
    {
        $in = In::take($request, ['assignment_version' => 'required|integer', 'payout_reference' => 'required|string|max:100', 'proof_upload_id' => 'nullable|string|max:60']);
        $proof = Files::owned($in['proof_upload_id'], 'PAYOUT_PROOF', 'AGENT', self::me());
        $withdrawals->claimPayout(self::me(), $ref, (int) $in['assignment_version'], $in['payout_reference'], $proof);

        return response()->json(['data' => $this->showWithdrawal($ref)]);
    }

    public function reasons(): JsonResponse
    {
        $rows = T::q('tenant_withdrawal_reasons as r')->where('r.active', true)->whereNotIn('r.code', Reasons::SYSTEM_ONLY)->orderBy('r.sort_order')->get();

        return response()->json(['data' => $rows->map(static fn (object $r): array => ['id' => (int) $r->id, 'version' => (int) $r->version, 'code' => $r->code, 'label' => $r->display_label, 'category' => $r->category, 'action' => $r->action, 'help' => $r->description])]);
    }

    public function upload(Request $request, Files $files): JsonResponse
    {
        $in = In::take($request, ['purpose' => 'required|in:PAYOUT_PROOF,FUNDING_PROOF', 'file' => 'required|file']);
        $f = $files->store($in['file'], $in['purpose'], 'AGENT', self::me());

        return response()->json(['data' => Files::wire((int) $f->id)], 201);
    }

    public function file(Files $files, string $ref): Response
    {
        $f = T::byRef('files', $ref, 'public_ref');
        $mine = $f->owner_realm === 'AGENT' && (int) $f->owner_id === self::me();
        if (! $mine && ! $this->mineDeposits()->where('s.proof_file_id', $f->id)->exists() && ! PaymentSearches::hasPicture(self::me(), (int) $f->id)) {
            throw DomainError::notFound();
        }

        return $files->show($ref);
    }

    // ----- payments that did not arrive -----------------------------------------------------------------------------

    /** Payments a player says they sent for one of my deposits. */
    public function searches(Request $request): JsonResponse
    {
        $in = In::take($request, ['show' => 'nullable|in:open,all']);

        return response()->json(Page::of(PaymentSearches::query()->where('a.agent_id', self::me())->when($in['show'] !== 'all', static fn ($q) => $q->where('p.status', 'OPEN')), $request, static fn (object $p): array => PaymentSearches::wire($p), 'p.id'));
    }

    public function searchNo(Request $request, PaymentSearches $searches, string $ref): JsonResponse
    {
        $searches->agentSaysNo(self::me(), $ref, In::take($request, ['note' => 'nullable|string|max:300'])['note']);

        return response()->json(['data' => ['reference' => $ref]]);
    }

    // ----- manual deposits ---------------------------------------------------------------------------------------

    public function manuals(Request $request): JsonResponse
    {
        return response()->json(Page::of(Show::manuals()->where('d.agent_id', self::me())->where('d.status', '<>', 'DRAFT'), $request, static fn (object $d): array => Show::manual($d), 'd.id'));
    }

    public function manualForm(ManualDeposits $manual): JsonResponse
    {
        $manual->assertAllowed(self::me());
        $me = self::me();

        return response()->json(['data' => ['reasons' => $manual->reasons(), 'methods' => self::methods('DEPOSIT'), 'limits' => array_map(static fn (string $k): string|int|null => Limits::value($k, $me), ['per_deposit' => 'manual_deposit_max', 'per_day' => 'manual_deposit_daily_amount', 'count_per_day' => 'manual_deposit_daily_count']),
            'earlier' => $this->mineDeposits()->whereIn('d.status', ['EXPIRED', 'PAYMENT_NOT_FOUND', 'FAILED_PROVIDER'])->orderByDesc('d.id')->limit(30)->get()->map(static fn (object $d): array => Show::deposit($d))->all()]]);
    }

    public function manualLookup(Request $request, ManualDeposits $manual): JsonResponse
    {
        $in = In::take($request, ['player_id' => 'required_without:deposit|nullable|string|max:100', 'deposit' => 'nullable|string|max:40']);
        if ($in['deposit'] !== null) {
            // The player of an earlier deposit of mine is known already, and only that player can get the money.
            $manual->assertAllowed(self::me());
            $d = $this->mineDeposits()->where('d.reference', $in['deposit'])->first() ?? throw DomainError::notFound();

            return response()->json(['data' => ['player_id' => Vault::mask($d->provider_player_id), 'display_name' => $d->player_name ?? Vault::mask($d->provider_player_id)]]);
        }

        return response()->json(['data' => array_diff_key($manual->lookup(self::me(), $in['player_id']), ['integration_id' => 1])]);
    }

    public function manualDraft(Request $request, ManualDeposits $manual): JsonResponse
    {
        $in = In::take($request, ['player_id' => 'required_without:related_deposit_ref|nullable|string|max:100', 'amount' => 'required|array', 'method' => 'required|string|max:40', 'external_reference' => 'required|string|min:4|max:100', 'reason_code' => 'required|string|max:60', 'related_deposit_ref' => 'nullable|string|max:40']);
        $in['player_id'] ??= ($this->mineDeposits()->where('d.reference', $in['related_deposit_ref'])->first() ?? throw DomainError::notFound())->provider_player_id;
        $d = $manual->draft(self::me(), ['amount' => Money::parse($in['amount'], trim(Settings::currency())), 'method' => Methods::byCode($in['method'])] + $in);

        return response()->json(['data' => Show::manual(Show::manuals()->where('d.id', $d->id)->first())], 201);
    }

    /** Sending it needs a fresh code: it moves balance without a player asking. */
    public function manualSubmit(ManualDeposits $manual, Access $access, string $ref): JsonResponse
    {
        $access->needFreshCode();
        $d = $manual->submit(self::me(), $ref);

        return response()->json(['data' => Show::manual(Show::manuals()->where('d.id', $d->id)->first())]);
    }

    /** @return list<array<string, mixed>> */
    public static function methods(string $direction): array
    {
        return Methods::query()->orderBy('m.sort_order')->get()->filter(static fn (object $m): bool => Methods::usable($m, $direction))->map(static fn (object $m): array => ['code' => $m->code, 'name' => Methods::name($m)])->values()->all();
    }

    private static function me(): int
    {
        return (int) Ctx::actor()->id;
    }

    private function mineDeposits(): Builder
    {
        return Show::deposits()->where('a.agent_id', self::me());
    }

    /** Current assignments only: once a withdrawal was given to somebody else it disappears here. */
    private function mineWithdrawals(): Builder
    {
        return Show::withdrawals()->where('a.agent_id', self::me());
    }

    /** @return array<string, mixed> */
    private function showDeposit(string $ref): array
    {
        $d = $this->mineDeposits()->where('d.reference', $ref)->first() ?? throw DomainError::notFound();

        return Show::depositDetail($d) + ['can_answer' => $d->status === 'PAYMENT_SUBMITTED' && Capability::can(T::find('agents', self::me())->status, 'resolve_deposit'), 'available' => app(FloatLedger::class)->summary(self::me())['available']->wire()];
    }

    /** @return array<string, mixed> */
    private function showWithdrawal(string $ref): array
    {
        $w = $this->mineWithdrawals()->where('w.reference', $ref)->first() ?? throw DomainError::notFound();
        $act = Capability::can(T::find('agents', self::me())->status, 'handle_withdrawal');

        // The full account number is only shown while this agent has to pay it.
        return Show::withdrawalDetail($w, false, in_array($w->status, ['AGENT_ASSIGNED', 'PROCESSING'], true)) + ['can_start' => $act && $w->status === 'AGENT_ASSIGNED', 'can_claim' => $act && $w->status === 'PROCESSING',
            'can_report' => $act && in_array($w->status, ['AGENT_ASSIGNED', 'PROCESSING'], true), 'proof_required' => Withdrawals::proofRequired($w)];
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $me = self::me();
        // The company is named for both tables, so the open work of today is searched and not everything an agent ever did.
        $r = DB::selectOne("SELECT (SELECT count(*) FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id WHERE a.tenant_id = g.tenant_id AND d.tenant_id = g.tenant_id AND a.agent_id = g.id AND d.status = 'PAYMENT_SUBMITTED') AS deposits,
              (SELECT count(*) FROM withdrawal_assignments a JOIN withdrawal_requests w ON w.id = a.withdrawal_id WHERE a.tenant_id = g.tenant_id AND w.tenant_id = g.tenant_id AND a.agent_id = g.id AND a.revoked_at IS NULL AND w.status IN ('AGENT_ASSIGNED','PROCESSING')) AS withdrawals,
              (SELECT count(*) FROM payment_searches p JOIN deposit_assignments a ON a.deposit_id = p.deposit_id WHERE a.tenant_id = g.tenant_id AND p.tenant_id = g.tenant_id AND a.agent_id = g.id AND p.status = 'OPEN' AND p.closed_at IS NULL) AS searches,
              (SELECT count(*) FROM in_app_notifications n WHERE n.recipient_realm = 'AGENT' AND n.recipient_id = g.id AND n.read_at IS NULL) AS unread,
              (SELECT coalesce(max(d.updated_at), '-infinity') FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id WHERE a.tenant_id = g.tenant_id AND a.agent_id = g.id AND a.assigned_at > now() - interval '2 days') AS d_at,
              (SELECT coalesce(max(w.updated_at), '-infinity') FROM withdrawal_assignments a JOIN withdrawal_requests w ON w.id = a.withdrawal_id WHERE a.tenant_id = g.tenant_id AND a.agent_id = g.id AND a.assigned_at > now() - interval '7 days') AS w_at,
              (SELECT coalesce(max(version), 0) FROM agent_float_accounts f WHERE f.agent_id = g.id) AS balance_version, g.status, g.version FROM agents g WHERE g.id = ? AND g.tenant_id = ?", [$me, Ctx::tenant()]);

        return ['presence' => app(Presence::class)->state($me), 'status' => $r->status, 'can' => Capability::all($r->status), 'stopped' => app(EmergencyGate::class)->agentStopped($me), 'waiting' => ['deposits' => (int) $r->deposits, 'withdrawals' => (int) $r->withdrawals, 'searches' => (int) $r->searches, 'unread' => (int) $r->unread],
            // Changes whenever anything this agent looks at changed.
            'stamp' => substr(hash('sha256', implode('|', (array) $r)), 0, 16), 'server_time' => Ref::iso(now()->toIso8601String())];
    }
}
