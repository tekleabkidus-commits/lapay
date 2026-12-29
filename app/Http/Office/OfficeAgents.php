<?php

declare(strict_types=1);

namespace App\Http\Office;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Http\In;
use App\Kernel\Http\Page;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Accounts;
use App\Modules\Agents\AgentAdmin;
use App\Modules\Agents\Lifecycle;
use App\Modules\Approvals\Approvals;
use App\Modules\Authorization\Access;
use App\Modules\Files\Files;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\FloatLedger\LedgerCommands;
use App\Modules\Funding\FundingRequests;
use App\Modules\Identity\Auth;
use App\Modules\Identity\Realm;
use App\Modules\Identity\Sessions;
use App\Modules\Limits\Limits;
use App\Modules\Presence\Presence;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\Show;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Agents and their money. */
final class OfficeAgents
{
    public function __construct(private Access $access) {}

    public function list(Request $request, Presence $presence): JsonResponse
    {
        $in = In::take($request, ['status' => 'nullable|string|max:20', 'q' => 'nullable|string|max:80', 'parent' => 'nullable|string|max:40']);
        $money = $this->access->has('agents.view_balance');
        $settings = Settings::row();
        $q = T::q('agents as a')->leftJoin('agent_credentials as c', 'c.agent_id', '=', 'a.id')->leftJoin('agent_hierarchy_current as h', 'h.agent_id', '=', 'a.id')->leftJoin('agents as p', 'p.id', '=', 'h.parent_agent_id')->leftJoin('agent_float_accounts as f', 'f.agent_id', '=', 'a.id')
            ->select('a.*', 'c.email', 'c.login_identifier', 'c.last_login_at', 'p.display_name as parent_name', 'p.public_ref as parent_ref', 'f.ledger_balance')
            ->when($in['status'] !== null, static fn ($q) => $q->where('a.status', $in['status']))->when($in['parent'] !== null, static fn ($q) => $q->where('p.public_ref', $in['parent']))
            ->when($in['q'] !== null, static fn ($q) => $q->where(static fn ($x) => $x->whereRaw('a.display_name ILIKE ?', ['%'.addcslashes($in['q'], '%_\\').'%'])->orWhere('a.public_ref', strtoupper($in['q']))->orWhereRaw('lower(c.email) = lower(?)', [$in['q']])->orWhere('a.phone', $in['q'])));

        return response()->json(Page::of($q, $request, static fn (object $a): array => ['ref' => $a->public_ref, 'name' => $a->display_name, 'status' => $a->status, 'email' => $a->email, 'phone' => $a->phone, 'parent' => $a->parent_ref === null ? null : ['ref' => $a->parent_ref, 'name' => $a->parent_name],
            'presence' => $presence->state((int) $a->id, $settings), 'last_sign_in' => Ref::iso($a->last_login_at), 'created_at' => Ref::iso($a->created_at)] + ($money ? ['balance' => $a->ledger_balance === null ? null : Money::db($a->ledger_balance, trim(Settings::currency()))->wire()] : []), 'a.id'));
    }

    public function show(FloatLedger $ledger, Presence $presence, Accounts $accounts, string $ref): JsonResponse
    {
        $a = T::byRef('agents', $ref, 'public_ref');
        $id = (int) $a->id;
        $c = T::q('agent_credentials')->where('agent_id', $id)->first();
        $h = T::q('agent_hierarchy_current as h')->leftJoin('agents as p', 'p.id', '=', 'h.parent_agent_id')->where('h.agent_id', $id)->first(['p.public_ref', 'p.display_name']);
        $methods = $a->withdrawal_method_ids === null ? [] : T::json($a->withdrawal_method_ids);
        $debts = DB::table('pending_reversals as p')->join('agent_float_accounts as f', 'f.id', '=', 'p.float_account_id')->where('p.tenant_id', Ctx::tenant())->where('f.agent_id', $id)->where('p.status', 'OUTSTANDING')->sum('p.amount');

        return response()->json(['data' => ['ref' => $a->public_ref, 'name' => $a->display_name, 'status' => $a->status, 'prior_status' => $a->prior_status, 'resource_version' => (int) $a->version, 'phone' => $a->phone, 'email' => $c?->email, 'login' => $c?->login_identifier,
            'mfa' => (bool) $c?->mfa_enrolled, 'last_sign_in' => Ref::iso($c?->last_login_at), 'locked' => $c?->locked_until !== null && strtotime($c->locked_until) > time(), 'parent' => $h?->public_ref === null ? null : ['ref' => $h->public_ref, 'name' => $h->display_name],
            'children' => T::q('agent_hierarchy_current as h')->join('agents as a', 'a.id', '=', 'h.agent_id')->where('h.parent_agent_id', $id)->get(['a.public_ref as ref', 'a.display_name as name', 'a.status'])->all(),
            'presence' => $presence->state($id), 'withdrawal_methods' => $methods === [] ? null : Methods::query()->whereIn('m.id', $methods)->pluck('c.code')->all(), 'account_approval' => $a->payment_account_approval_mode,
            'allowances' => $this->allowances($id), 'limits' => $this->limitsOf($id), 'created_at' => Ref::iso($a->created_at)]
            + ($this->access->has('agents.view_balance') ? ['balance' => $ledger->wire($id), 'debt' => Money::db((string) $debts, trim(Settings::currency()))->wire()] : [])
            + ($this->access->has('agent_payment_accounts.view') ? ['accounts' => $accounts->list($id)] : [])]);
    }

    public function create(Request $request, AgentAdmin $admin): JsonResponse
    {
        $in = In::take($request, ['name' => 'required|string|min:2|max:120', 'email' => 'required|email|max:200', 'phone' => 'nullable|string|max:30', 'login' => 'nullable|string|min:3|max:60', 'parent' => 'nullable|string|max:40']);
        $a = $admin->create($in);

        return response()->json(['data' => ['ref' => $a->public_ref, 'name' => $a->display_name, 'status' => $a->status]], 201);
    }

    public function edit(Request $request, AgentAdmin $admin, string $ref): JsonResponse
    {
        $in = In::take($request, ['resource_version' => 'required|integer', 'name' => 'nullable|string|min:2|max:120', 'email' => 'nullable|email|max:200', 'phone' => 'nullable|string|max:30', 'login' => 'nullable|string|min:3|max:60', 'withdrawal_methods' => 'nullable|array|max:50', 'withdrawal_methods.*' => 'string|max:40']);
        $a = $admin->edit($ref, $in, (int) $in['resource_version']);

        $approval = $admin->askEmail($ref, $in['email']);

        return response()->json(['data' => ['ref' => $a->public_ref, 'resource_version' => (int) $a->version] + ($approval === null ? [] : ['approval' => Approvals::wire($approval)])]);
    }

    public function status(Request $request, Lifecycle $lifecycle, string $ref): JsonResponse
    {
        $in = In::take($request, ['to' => 'required|in:ACTIVE,SUSPENDED,BLOCKED,RISK_FROZEN', 'reason' => 'required|string|min:5|max:500']);
        $this->access->need(match ($in['to']) {
            'ACTIVE' => 'agents.activate', 'SUSPENDED' => 'agents.suspend', 'BLOCKED' => 'agents.block', default => 'agents.risk_freeze'
        });
        $a = $lifecycle->change($ref, $in['to'], $in['reason']);

        return response()->json(['data' => ['ref' => $ref, 'status' => $a->status, 'resource_version' => (int) $a->version]]);
    }

    public function release(Request $request, Lifecycle $lifecycle, string $ref): JsonResponse
    {
        $a = $lifecycle->releaseRiskFreeze($ref, self::reason($request));

        return response()->json(['data' => ['ref' => $ref, 'status' => $a->status]]);
    }

    public function move(Request $request, AgentAdmin $admin, string $ref): JsonResponse
    {
        $in = In::take($request, ['parent' => 'nullable|string|max:40', 'reason' => 'required|string|min:5|max:500']);
        $admin->reparent($ref, $in['parent'], $in['reason']);

        return response()->json(['data' => ['done' => true]]);
    }

    /** A new invitation or password link, or a two-factor reset when the phone is lost. */
    public function access(Request $request, Auth $auth, string $ref): JsonResponse
    {
        $in = In::take($request, ['action' => 'required|in:SEND_LINK,RESET_MFA,CLOSE_SESSIONS', 'reason' => 'required|string|min:5|max:500']);
        $id = (int) T::byRef('agents', $ref, 'public_ref')->id;
        match ($in['action']) {
            'SEND_LINK' => $auth->invite(Realm::Agent, (int) T::q('agent_credentials')->where('agent_id', $id)->value('id')),
            'RESET_MFA' => $auth->resetMfa(Realm::Agent, $id), default => null
        };
        if ($in['action'] !== 'SEND_LINK') {
            app(Sessions::class)->revokeAll(Realm::Agent, $id);
        }
        Trail::audit('agent.access_'.strtolower($in['action']), 'agents', $id, null, null, $in['reason']);

        return response()->json(['data' => ['done' => true]]);
    }

    /** Features that must be allowed one agent at a time, such as manual deposits. */
    public function allow(Request $request, string $ref): JsonResponse
    {
        $in = In::take($request, ['feature' => 'required|string|max:60', 'on' => 'required|boolean']);
        $id = (int) T::byRef('agents', $ref, 'public_ref')->id;
        if (! DB::table('feature_catalog')->where(['key' => $in['feature'], 'agent_allowance' => true])->exists()) {
            throw DomainError::validation(['feature' => 'UNKNOWN']);
        }
        Tx::run(static function () use ($id, $in): void {
            DB::insert('INSERT INTO agent_feature_allowances (tenant_id, agent_id, key, enabled, granted_by) VALUES (?,?,?,?,?) ON CONFLICT (tenant_id, agent_id, key) DO UPDATE SET enabled = excluded.enabled, granted_by = excluded.granted_by, granted_at = now()', [Ctx::tenant(), $id, $in['feature'], $in['on'] ? 't' : 'f', Ctx::actor()->id]);
            Trail::audit('agent.feature_changed', 'agents', $id, null, ['feature' => $in['feature'], 'on' => (bool) $in['on']]);
        });

        return response()->json(['data' => $this->allowances($id)]);
    }

    /** Own limits of one agent; an empty value goes back to the company's limit. */
    public function limits(Request $request, string $ref): JsonResponse
    {
        $in = In::take($request, ['limits' => 'required|array', 'reason' => 'required|string|min:5|max:500']);
        $id = (int) T::byRef('agents', $ref, 'public_ref')->id;
        $rows = OfficeSettings::parseLimits($in['limits'], false);
        Tx::run(function () use ($id, $rows, $in): void {
            T::lock('agents', $id);
            $before = $this->limitsOf($id);
            foreach ($rows as $key => $value) {
                T::q('agent_limit_overrides')->where(['agent_id' => $id, 'limit_key' => $key])->whereNull('payment_method_id')->delete();
                if ($value !== null) {
                    T::put('agent_limit_overrides', ['agent_id' => $id, 'limit_key' => $key, 'created_by' => Ctx::actor()->id, in_array($key, Limits::COUNT_KEYS, true) ? 'value_int' : 'value' => $value]);
                }
            }
            Trail::audit('agent.limits_changed', 'agents', $id, $before, $rows, $in['reason']);
        });

        return response()->json(['data' => $this->limitsOf($id)]);
    }

    // ----- payment accounts --------------------------------------------------------------------------------------

    public function accounts(Request $request, Accounts $accounts): JsonResponse
    {
        $in = In::take($request, ['waiting' => 'nullable|in:0,1', 'agent' => 'nullable|string|max:40']);

        return response()->json(['data' => $accounts->list($in['agent'] === null ? null : (int) T::byRef('agents', $in['agent'], 'public_ref')->id, $in['waiting'] === '1', $in['agent'] !== null && $this->access->has('agent_payment_accounts.view_history'))]);
    }

    public function addAccount(Request $request, Accounts $accounts, string $ref): JsonResponse
    {
        $in = In::take($request, ['method' => 'required|string|max:40', 'holder' => 'required|string|min:2|max:120', 'number' => 'required|string|max:60']);

        return response()->json(['data' => ['id' => $accounts->add((int) T::byRef('agents', $ref, 'public_ref')->id, $in['method'], $in['holder'], $in['number'])]], 201);
    }

    public function accountStatus(Request $request, Accounts $accounts, int $id): JsonResponse
    {
        $in = In::take($request, ['status' => 'required|in:ACTIVE,INACTIVE,REMOVED']);
        $this->access->need('agent_payment_accounts.'.['ACTIVE' => 'activate', 'INACTIVE' => 'deactivate', 'REMOVED' => 'remove'][$in['status']]);
        $accounts->setStatus((int) T::find('agent_payment_accounts', $id)->agent_id, $id, $in['status']);

        return response()->json(['data' => ['done' => true]]);
    }

    public function decideAccount(Request $request, Accounts $accounts, int $id): JsonResponse
    {
        $in = In::take($request, ['approve' => 'required|boolean', 'note' => 'nullable|string|max:500|required_if:approve,false']);
        $accounts->decide($id, (bool) $in['approve'], $in['note']);

        return response()->json(['data' => ['done' => true]]);
    }

    public function revealAccount(Accounts $accounts, int $id): JsonResponse
    {
        return response()->json(['data' => ['number' => $accounts->reveal($id)]]);
    }

    // ----- balance -----------------------------------------------------------------------------------------------

    public function ledger(Request $request): JsonResponse
    {
        $in = In::take($request, ['agent' => 'nullable|string|max:40', 'type' => 'nullable|string|max:40', 'q' => 'nullable|string|max:80']);
        $q = T::q('agent_float_ledger_entries as l')->join('agent_float_accounts as f', 'f.id', '=', 'l.float_account_id')->join('agents as a', 'a.id', '=', 'f.agent_id')->select('l.*', 'a.display_name as agent_name', 'a.public_ref as agent_ref')
            ->when($in['agent'] !== null, static fn ($q) => $q->where('a.public_ref', $in['agent']))->when($in['type'] !== null, static fn ($q) => $q->where('l.entry_type', $in['type']))
            ->when($in['q'] !== null, static fn ($q) => $q->where(static fn ($x) => $x->where('l.transaction_reference', strtoupper($in['q']))->orWhere('l.operation_reference', $in['q'])->orWhere('l.bank_ref', $in['q'])));

        return response()->json(Page::of($q, $request, static fn (object $e): array => FloatLedger::entryWire($e, true) + ['agent' => ['ref' => $e->agent_ref, 'name' => $e->agent_name]], 'l.id'));
    }

    /** Top-ups, deductions and corrections. What takes money away always waits for a second person. */
    public function change(Request $request, LedgerCommands $ledger, string $ref): JsonResponse
    {
        $in = In::take($request, ['type' => 'required|in:ADMIN_TOPUP,ADMIN_DEDUCTION,ADJUSTMENT_CREDIT,ADJUSTMENT_DEBIT', 'amount' => 'required|array', 'reason' => 'required|string|min:5|max:500', 'bank_reference' => 'nullable|string|max:100', 'evidence' => 'nullable|array|max:10', 'evidence.*' => 'string|max:60']);
        $this->access->need(LedgerCommands::TYPES[$in['type']][0]);
        $r = $ledger->change($in['type'], (int) T::byRef('agents', $ref, 'public_ref')->id, Money::parse($in['amount'], trim(Settings::currency())), 'staff:'.$request->header('Idempotency-Key'), $in['reason'], $in['bank_reference'], Files::evidence($in['evidence']));

        return self::result($r);
    }

    public function reverse(Request $request, LedgerCommands $ledger, int $id): JsonResponse
    {
        $in = In::take($request, ['reason' => 'required|string|min:5|max:500', 'evidence' => 'nullable|array|max:10', 'evidence.*' => 'string|max:60']);

        return self::result($ledger->reverse($id, 'reversal:'.$id, $in['reason'], Files::evidence($in['evidence'])));
    }

    public function debts(Request $request): JsonResponse
    {
        $q = DB::table('pending_reversals as p')->where('p.tenant_id', Ctx::tenant())->join('agent_float_accounts as f', 'f.id', '=', 'p.float_account_id')->join('agents as a', 'a.id', '=', 'f.agent_id')->join('agent_float_ledger_entries as l', 'l.id', '=', 'p.original_ledger_entry_id')
            ->select('p.*', 'a.public_ref', 'a.display_name', 'l.entry_type', 'l.transaction_reference', 'l.operation_reference', 'l.currency');

        return response()->json(Page::of($q, $request, static fn (object $p): array => ['id' => (int) $p->id, 'agent' => ['ref' => $p->public_ref, 'name' => $p->display_name], 'amount' => Money::db($p->amount, trim($p->currency))->wire(), 'status' => $p->status, 'reason' => $p->reason, 'for' => $p->transaction_reference ?? $p->operation_reference, 'entry_type' => $p->entry_type,
            'days_open' => $p->status === 'OUTSTANDING' ? intdiv(time() - strtotime($p->created_at), 86400) : null, 'created_at' => Ref::iso($p->created_at), 'posted_at' => Ref::iso($p->posted_at)], 'p.id'));
    }

    /** A credit was wrong but the agent already used the money: keep it as a debt and stop the agent. */
    public function addDebt(Request $request, LedgerCommands $ledger): JsonResponse
    {
        $in = In::take($request, ['ledger_entry_id' => 'required|integer', 'reason' => 'required|string|min:5|max:500', 'evidence' => 'nullable|array|max:10', 'evidence.*' => 'string|max:60']);
        $p = $ledger->owe((int) $in['ledger_entry_id'], $in['reason'], Files::evidence($in['evidence']));

        return response()->json(['data' => ['id' => (int) $p->id]], 201);
    }

    /** Lines of "agent reference, period, amount", typed in or from a CSV file. */
    public function commission(Request $request, LedgerCommands $ledger): JsonResponse
    {
        $in = In::take($request, ['lines' => 'nullable|array|max:500', 'csv' => 'nullable|string|max:100000', 'reason' => 'required|string|min:5|max:500']);
        $cur = trim(Settings::currency());
        $lines = [];
        foreach ($in['lines'] ?? [] as $l) {
            $lines[] = ['agent_ref' => (string) ($l['agent_ref'] ?? ''), 'period' => (string) ($l['period'] ?? ''), 'amount' => $l['amount'] ?? null];
        }
        foreach (preg_split('/\R/', (string) preg_replace('/^\xEF\xBB\xBF/', '', $in['csv'] ?? '')) ?: [] as $n => $line) {
            $c = array_map(trim(...), str_getcsv($line, str_contains($line, ';') ? ';' : ',', escape: ''));
            if (trim($line) === '' || ($n === 0 && ! str_starts_with(strtoupper((string) $c[0]), 'AG-'))) {
                continue;
            }
            $amount = (string) ($c[2] ?? '');
            $lines[] = ['agent_ref' => $c[0], 'period' => $c[1] ?? '', 'amount' => ['amount' => preg_match('/^\d+$/', $amount) === 1 ? $amount.'.00' : (preg_match('/^\d+\.\d$/', $amount) === 1 ? $amount.'0' : $amount), 'currency' => $cur]];
        }
        if ($lines === [] || count($lines) > 500) {
            throw DomainError::validation(['lines' => $lines === [] ? 'REQUIRED' : 'MAX']);
        }

        return response()->json(['data' => $ledger->commissionBatch($lines, $in['reason'])]);
    }

    // ----- requests and approvals --------------------------------------------------------------------------------

    public function fundings(Request $request): JsonResponse
    {
        $in = In::take($request, ['show' => 'nullable|in:open,done,all', 'kind' => 'nullable|in:TOPUP,CASHOUT', 'agent' => 'nullable|string|max:40']);
        $open = ['SUBMITTED', 'UNDER_REVIEW', 'APPROVED'];
        $q = Show::fundings()->when($in['show'] === 'open', static fn ($q) => $q->whereIn('f.status', $open))->when($in['show'] === 'done', static fn ($q) => $q->whereNotIn('f.status', $open))
            ->when($in['kind'] !== null, static fn ($q) => $q->where('f.kind', $in['kind']))->when($in['agent'] !== null, static fn ($q) => $q->where('g.public_ref', $in['agent']));

        return response()->json(Page::of($q, $request, static fn (object $f): array => Show::funding($f, true), 'f.id'));
    }

    public function decideFunding(Request $request, FundingRequests $funding, string $ref): JsonResponse
    {
        $in = In::take($request, ['action' => 'required|in:CLAIM,APPROVE,REJECT', 'reason' => 'nullable|string|min:3|max:500|required_unless:action,CLAIM', 'may_ask_again' => 'nullable|boolean']);
        $approval = null;
        if ($in['action'] === 'CLAIM') {
            $this->access->need('funding_requests.review');
            $funding->review($ref);
        } elseif ($in['action'] === 'REJECT') {
            $this->access->needAny('funding_requests.review', 'funding_requests.approve');
            $funding->reject($ref, $in['reason'], (bool) ($in['may_ask_again'] ?? true));
        } else {
            $this->access->need('funding_requests.approve');
            $approval = $funding->approve($ref, $in['reason'])['approval'] ?? null;
        }
        $f = Show::fundings()->where('f.reference', $ref)->first();

        return response()->json(['data' => Show::funding($f, true) + ['approval' => $approval === null ? null : Approvals::wire($approval)]], $approval === null ? 200 : 202);
    }

    public function approvals(Request $request): JsonResponse
    {
        $in = In::take($request, ['show' => 'nullable|in:open,done']);
        $mine = array_keys($this->access->of(Ctx::actor()));
        $q = T::q('dual_approval_requests as r')->leftJoin('tenant_users as u', static fn ($j) => $j->on('u.id', '=', 'r.initiated_by')->where('r.initiated_by_realm', 'TENANT'))->select('r.*', 'u.display_name as who')
            ->where(static fn ($x) => $x->whereIn('r.permission', $mine)->orWhere(static fn ($y) => $y->where('r.initiated_by_realm', 'TENANT')->where('r.initiated_by', Ctx::actor()->id)))
            ->when(($in['show'] ?? 'open') === 'open', static fn ($q) => $q->where('r.status', 'PENDING')->whereRaw('r.expires_at > now()'), static fn ($q) => $q->where('r.status', '<>', 'PENDING'));

        return response()->json(Page::of($q, $request, static fn (object $r): array => Approvals::wire($r) + ['asked_by' => $r->who], 'r.id'));
    }

    public function decideApproval(Request $request, Approvals $approvals, int $id): JsonResponse
    {
        $in = In::take($request, ['approve' => 'required|boolean', 'reason' => 'nullable|string|min:3|max:500|required_if:approve,false']);
        $r = $in['approve'] ? $approvals->approve($id) : $approvals->reject($id, $in['reason']);

        return response()->json(['data' => Approvals::wire($r)]);
    }

    private static function reason(Request $request): string
    {
        return In::take($request, ['reason' => 'required|string|min:5|max:500'])['reason'];
    }

    /** @param array<string, mixed> $r */
    private static function result(array $r): JsonResponse
    {
        return isset($r['approval']) ? response()->json(['data' => ['approval' => Approvals::wire($r['approval'])]], 202) : response()->json(['data' => ['ledger_entry_id' => $r['entry_id']]], 201);
    }

    /** @return array<string, bool> */
    private function allowances(int $id): array
    {
        $on = T::q('agent_feature_allowances')->where('agent_id', $id)->pluck('enabled', 'key');

        return DB::table('feature_catalog')->where('agent_allowance', true)->orderBy('key')->pluck('key')->mapWithKeys(static fn (string $k): array => [$k => (bool) ($on[$k] ?? false)])->all();
    }

    /** @return array<string, array{own: string|int|null, effective: string|int|null}> */
    private function limitsOf(int $id): array
    {
        $own = T::q('agent_limit_overrides')->where(['agent_id' => $id, 'active' => true])->whereNull('payment_method_id')->get()->keyBy('limit_key');
        $out = [];
        foreach ([...Limits::AMOUNT_KEYS, ...Limits::COUNT_KEYS] as $k) {
            $out[$k] = ['own' => $own[$k]->value ?? $own[$k]->value_int ?? null, 'effective' => Limits::value($k, $id)];
        }

        return $out;
    }
}
