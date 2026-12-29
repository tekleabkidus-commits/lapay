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
use App\Modules\Authorization\Access;
use App\Modules\Files\Files;
use App\Modules\Fraud\Rules;
use App\Modules\Fraud\Watch;
use App\Modules\Presence\Presence;
use App\Modules\Ranking\Ranking;
use App\Modules\Reports\Catalogue;
use App\Modules\Reports\FloatControl;
use App\Modules\Reports\Reports;
use App\Modules\Tenancy\Settings;
use App\Modules\Views\Lookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Overview, ranking, presence, fraud alerts, reports and the audit trail. */
final class OfficeInsight
{
    /** right => beginnings of the audit actions it opens */
    private const AUDIT = [
        'financial' => ['ledger.', 'funding_request.', 'pending_reversal.', 'approval.', 'commission.', 'limits.', 'settings.financial', 'deposit.provider_reversal', 'emergency.', 'report.'],
        'permission' => ['permissions.', 'user.', 'security.', 'login', 'mfa', 'password', 'permission_denied', 'dangerous_action', 'impersonation.'],
        'api' => ['credential.', 'webhook.', 'integration.', 'sandbox.', 'security.api', 'security.callback'],
        'configuration' => ['settings.', 'telegram.', 'tenant.', 'limits.', 'fraud.rule'],
        'ranking' => ['ranking.'],
        'operational' => ['deposit.', 'withdrawal.', 'manual_deposit.', 'agent.', 'payment_account.', 'support.', 'file.', 'payout_destination.', 'emergency.', 'fraud.'],
    ];

    public function __construct(private Access $access) {}

    public function dashboard(Presence $presence): JsonResponse
    {
        $t = Ctx::tenant();
        $tenant = Settings::tenant();
        $cur = trim($tenant->operating_currency);
        $money = static fn (?string $a): array => Money::db($a ?? '0', $cur)->wire();
        // These add up whole days. Everybody in the office sees the same numbers, so they are counted once for all of them.
        $today = self::shared("today:$t", 10, static fn (): ?object => DB::selectOne("WITH w AS (SELECT (date_trunc('day', now() AT TIME ZONE ?) AT TIME ZONE ?) AS a)
            SELECT (SELECT count(*) FROM deposit_requests d, w WHERE d.tenant_id = t.id AND d.created_at >= w.a) AS dep_all, (SELECT count(*) FROM deposit_requests d, w WHERE d.tenant_id = t.id AND d.status = 'CONFIRMED' AND d.finalized_at >= w.a) AS dep_ok,
              (SELECT coalesce(sum(confirmed_amount), 0) FROM deposit_requests d, w WHERE d.tenant_id = t.id AND d.status = 'CONFIRMED' AND d.finalized_at >= w.a) AS dep_sum,
              (SELECT count(*) FROM deposit_requests d, w WHERE d.tenant_id = t.id AND d.finalized_at >= w.a AND d.status IN ('PAYMENT_NOT_FOUND','NO_AGENT_AVAILABLE','FAILED_PROVIDER')) AS dep_bad,
              (SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM d.finalized_at - d.submitted_at)) FROM deposit_requests d, w WHERE d.tenant_id = t.id AND d.status = 'CONFIRMED' AND d.finalized_at >= w.a) AS dep_time,
              (SELECT count(*) FROM withdrawal_requests d, w WHERE d.tenant_id = t.id AND d.status IN ('CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT') AND d.finalized_at >= w.a) AS wd_ok,
              (SELECT coalesce(sum(amount), 0) FROM withdrawal_requests d, w WHERE d.tenant_id = t.id AND d.status IN ('CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT') AND d.finalized_at >= w.a) AS wd_sum,
              (SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM d.finalized_at - d.created_at)) FROM withdrawal_requests d, w WHERE d.tenant_id = t.id AND d.status = 'CONFIRMED' AND d.finalized_at >= w.a) AS wd_time,
              (SELECT coalesce(sum(ledger_balance), 0) FROM agent_float_accounts WHERE tenant_id = t.id) AS balance FROM tenants t WHERE t.id = ?", [$tenant->timezone, $tenant->timezone, $t]));
        $open = DB::selectOne("SELECT (SELECT count(*) FROM payment_searches WHERE tenant_id = t.id AND closed_at IS NULL) AS searches, (SELECT count(*) FROM deposit_requests WHERE tenant_id = t.id AND status = 'PAYMENT_SUBMITTED') AS deposits_waiting, (SELECT count(*) FROM deposit_requests WHERE tenant_id = t.id AND status = 'PAYMENT_SUBMITTED' AND sla_alerted_at IS NOT NULL) AS deposits_late,
              (SELECT count(*) FROM deposit_requests WHERE tenant_id = t.id AND status = 'RECOVERY_PENDING') + (SELECT count(*) FROM withdrawal_requests WHERE tenant_id = t.id AND status = 'RECOVERY_PENDING') AS provider_unclear,
              (SELECT count(*) FROM withdrawal_requests WHERE tenant_id = t.id AND status IN ('PLAYER_BALANCE_HELD','AGENT_ASSIGNED','PROCESSING')) AS withdrawals_open, (SELECT count(*) FROM withdrawal_requests WHERE tenant_id = t.id AND status = 'FROZEN_FOR_REVIEW') AS withdrawals_frozen,
              (SELECT count(*) FROM withdrawal_requests WHERE tenant_id = t.id AND status = 'EXCEPTION_REVIEW') AS withdrawals_problem, (SELECT count(*) FROM dual_approval_requests WHERE tenant_id = t.id AND status = 'PENDING' AND expires_at > now()) AS approvals,
              (SELECT count(*) FROM float_funding_requests WHERE tenant_id = t.id AND status IN ('SUBMITTED','UNDER_REVIEW')) AS funding, (SELECT count(*) FROM agent_payment_account_approvals WHERE tenant_id = t.id AND status = 'PENDING') AS accounts,
              (SELECT count(*) FROM pending_reversals WHERE tenant_id = t.id AND status = 'OUTSTANDING') AS debts, (SELECT count(*) FROM fraud_signals WHERE tenant_id = t.id AND occurred_at > now() - interval '24 hours') AS fraud_signals,
              (SELECT count(*) FROM emergency_controls WHERE (tenant_id = t.id OR tenant_id IS NULL) AND status = 'ACTIVE') AS emergencies, (SELECT count(*) FROM deposit_requests WHERE tenant_id = t.id AND provider_reversal_status = 'REPORTED') AS taken_back FROM tenants t WHERE t.id = ?", [$t]);
        $days = self::shared("days:$t", 60, static fn (): array => DB::select("WITH d AS (SELECT generate_series((now() AT TIME ZONE ?)::date - 13, (now() AT TIME ZONE ?)::date, '1 day')::date AS day)
            SELECT d.day::text, coalesce(x.s, 0) AS deposits, coalesce(x.n, 0) AS deposit_count, coalesce(y.s, 0) AS withdrawals, coalesce(y.n, 0) AS withdrawal_count FROM d
              LEFT JOIN (SELECT (finalized_at AT TIME ZONE ?)::date AS day, sum(confirmed_amount) AS s, count(*) AS n FROM deposit_requests WHERE tenant_id = ? AND status = 'CONFIRMED' AND finalized_at > now() - interval '15 days' GROUP BY 1) x ON x.day = d.day
              LEFT JOIN (SELECT (finalized_at AT TIME ZONE ?)::date AS day, sum(amount) AS s, count(*) AS n FROM withdrawal_requests WHERE tenant_id = ? AND status IN ('CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT') AND finalized_at > now() - interval '15 days' GROUP BY 1) y ON y.day = d.day ORDER BY d.day",
            [$tenant->timezone, $tenant->timezone, $tenant->timezone, $t, $tenant->timezone, $t]));
        $settings = Settings::row();
        $agents = array_count_values(array_map(static fn (int $id): string => $presence->state($id, $settings), T::q('agents')->where('status', 'ACTIVE')->limit(2000)->pluck('id')->map(intval(...))->all()));
        $seesMoney = $this->access->has('settings.financial.view') || $this->access->has('agents.view_balance');

        return response()->json(['data' => ['today' => ['deposits' => (int) $today->dep_ok, 'deposit_amount' => $money($today->dep_sum), 'deposits_started' => (int) $today->dep_all, 'deposits_failed' => (int) $today->dep_bad, 'deposit_seconds' => $today->dep_time === null ? null : (int) $today->dep_time,
            'withdrawals' => (int) $today->wd_ok, 'withdrawal_amount' => $money($today->wd_sum), 'withdrawal_seconds' => $today->wd_time === null ? null : (int) $today->wd_time, 'agent_balances' => $seesMoney ? $money($today->balance) : null],
            'open' => array_map(intval(...), (array) $open), 'days' => $days, 'presence' => $agents, 'currency' => $cur, 'data_as_of' => Ref::iso(now()->toIso8601String())]]);
    }

    /** For showing only: the same answer for everybody in this company for some seconds. */
    private static function shared(string $key, int $seconds, callable $read): mixed
    {
        return json_decode(Cache::remember('office:'.$key, $seconds, static fn (): string => json_encode($read(), JSON_THROW_ON_ERROR)), false, 32, JSON_THROW_ON_ERROR);
    }

    // ----- ranking and presence ------------------------------------------------------------------------------------

    public function ranking(Ranking $ranking): JsonResponse
    {
        $s = Settings::row();
        $row = T::q('tenant_ranking_policies')->first();
        $scores = $this->access->has('ranking.view_scores');
        $out = [];
        foreach (Ranking::DOMAINS as $d) {
            $out[$d] = array_map(static fn (array $b): array => $scores ? $b : array_diff_key($b, ['score' => 1, 'calculated_score' => 1]), $ranking->board($d));
        }

        return response()->json(['data' => ['boards' => $out, 'next_at' => Ref::iso($s->ranking_next_at), 'interval_days' => (int) $s->ranking_interval_days, 'time' => $s->ranking_time, 'policy' => array_diff_key($ranking->policy(), ['version' => 1]), 'defaults' => config('lalapay.ranking'), 'mode' => $row->mode, 'version' => (int) $row->version]]);
    }

    public function simulateRanking(Request $request, Ranking $ranking): JsonResponse
    {
        $in = In::take($request, ['policy' => 'nullable|array']);
        $policy = $in['policy'] === null ? null : array_replace_recursive($ranking->policy(), self::rankingPolicy($in['policy']));
        $names = T::q('agents')->pluck('display_name', 'id');

        return response()->json(['data' => array_combine(Ranking::DOMAINS, array_map(static fn (string $d): array => array_map(static fn (array $r): array => $r + ['name' => $names[$r['agent_id']] ?? ''], $ranking->compute($d, $policy)), Ranking::DOMAINS))]);
    }

    public function saveRanking(Request $request, Ranking $ranking): JsonResponse
    {
        $in = In::take($request, ['version' => 'required|integer', 'policy' => 'nullable|array']);
        if ($in['policy'] === null) {
            $this->access->need('ranking.restore_defaults');
        } else {
            $this->access->need('ranking.configure_weights');
            if (isset($in['policy']['confidence'])) {
                $this->access->need('ranking.configure_confidence');
            }
        }
        OfficeSettings::savePolicy('tenant_ranking_policies', $in['policy'] === null ? null : self::rankingPolicy($in['policy']), (int) $in['version'], 'ranking.policy_changed');

        return $this->ranking($ranking);
    }

    public function runRanking(Ranking $ranking): JsonResponse
    {
        $ranking->run(true);

        return $this->ranking($ranking);
    }

    public function correctRanking(Request $request, Ranking $ranking): JsonResponse
    {
        $in = In::take($request, ['agent' => 'required|string|max:40', 'domain' => 'required|in:DEPOSIT,WITHDRAWAL', 'score' => 'required|numeric|min:0|max:100', 'rank' => 'required|integer|min:1|max:100000', 'reason' => 'required|string|min:5|max:500']);
        $ranking->override($in['agent'], $in['domain'], (float) $in['score'], (int) $in['rank'], $in['reason']);

        return $this->ranking($ranking);
    }

    public function uncorrectRanking(Request $request, Ranking $ranking, int $id): JsonResponse
    {
        $ranking->removeOverride($id, In::take($request, ['reason' => 'required|string|min:5|max:500'])['reason']);

        return $this->ranking($ranking);
    }

    /**
     * @param  array<mixed>  $p
     * @return array<string, mixed>
     */
    private static function rankingPolicy(array $p): array
    {
        $out = [];
        foreach ($p as $group => $values) {
            $defaults = config("lalapay.ranking.$group") ?? throw DomainError::validation(['policy' => 'UNKNOWN']);
            foreach ((array) $values as $k => $v) {
                $max = $group === 'confidence' ? ($k === 'window_days' ? 92 : 1000) : 100;
                if (! array_key_exists($k, $defaults) || ! is_numeric($v) || $v < ($group === 'confidence' && $k !== 'prior_weight' ? 1 : 0) || $v > $max) {
                    throw DomainError::validation(["$group.$k" => 'INVALID']);
                }
                $out[$group][$k] = (int) $v;
            }
            if ($group !== 'confidence' && array_sum(array_replace($defaults, $out[$group] ?? [])) <= 0) {
                throw DomainError::validation([(string) $group => 'ALL_ZERO']);
            }
        }

        return $out;
    }

    public function presence(Presence $presence): JsonResponse
    {
        $s = Settings::row();
        $today = T::q('agent_presence_aggregates')->whereRaw("period_start > now() - interval '7 days'")->selectRaw('agent_id, avg(availability_pct) AS pct, sum(connected_seconds) AS online, sum(active_screen_seconds) AS active')->groupBy('agent_id')->get()->keyBy('agent_id');
        $rows = T::q('agents')->whereIn('status', ['ACTIVE', 'SUSPENDED'])->orderBy('display_name')->limit(1000)->get()->map(static function (object $a) use ($presence, $s, $today): array {
            $seen = $presence->lastSeen((int) $a->id);
            $d = $today[$a->id] ?? null;

            return ['ref' => $a->public_ref, 'name' => $a->display_name, 'status' => $a->status, 'state' => $presence->state((int) $a->id, $s), 'gets_work' => $a->status === 'ACTIVE' && $presence->routable((int) $a->id, $s), 'last_seen' => $seen === null ? null : Ref::iso(gmdate('c', $seen)),
                'availability' => $d?->pct === null ? null : round((float) $d->pct, 1), 'online_hours' => $d === null ? 0 : round($d->online / 3600, 1)];
        });

        return response()->json(['data' => $rows]);
    }

    // ----- fraud ---------------------------------------------------------------------------------------------------

    public function fraud(Request $request): JsonResponse
    {
        $in = In::take($request, ['rule' => 'nullable|string|max:10', 'severity' => 'nullable|in:LOW,MEDIUM,HIGH', 'subject' => 'nullable|in:AGENT,PLAYER,STAFF,INTEGRATION,TRANSACTION']);
        $q = T::q('fraud_signals')->when($in['rule'] !== null, static fn ($q) => $q->where('rule_key', $in['rule']))->when($in['severity'] !== null, static fn ($q) => $q->where('severity', $in['severity']))->when($in['subject'] !== null, static fn ($q) => $q->where('subject_type', $in['subject']));

        return response()->json(Page::of($q, $request, fn (object $s): array => ['id' => (int) $s->id, 'rule' => $s->rule_key, 'title' => Rules::ALL[$s->rule_key]['title'] ?? $s->rule_key, 'severity' => $s->severity, 'subject' => $this->subject($s->subject_type, (int) $s->subject_id), 'facts' => T::json($s->evidence), 'at' => Ref::iso($s->occurred_at)]));
    }

    public function flags(Request $request): JsonResponse
    {
        $in = In::take($request, ['show' => 'nullable|in:open,done']);
        $q = T::q('fraud_flags')->whereIn('status', ($in['show'] ?? 'open') === 'open' ? ['OPEN', 'UNDER_REVIEW'] : ['RESOLVED_ACTIONED', 'RESOLVED_CLEARED']);
        $people = T::q('tenant_users')->pluck('display_name', 'id');

        return response()->json(Page::of($q, $request, fn (object $f): array => ['id' => (int) $f->id, 'subject' => $this->subject($f->subject_type, (int) $f->subject_id), 'status' => $f->status, 'by' => $f->flagged_by_type === 'TENANT_USER' ? ($people[$f->flagged_by] ?? '') : $f->flagged_by_type, 'assigned_to' => $f->assigned_to === null ? null : ($people[$f->assigned_to] ?? ''),
            'signals' => T::json($f->linked_signal_ids), 'note' => $f->resolution_note, 'created_at' => Ref::iso($f->created_at)]));
    }

    public function flag(Request $request): JsonResponse
    {
        $in = In::take($request, ['subject_type' => 'required|in:AGENT,PLAYER,TRANSACTION', 'subject' => 'required|string|max:100', 'signals' => 'nullable|array|max:50', 'signals.*' => 'integer', 'note' => 'required|string|min:5|max:500']);
        $this->access->need($in['subject_type'] === 'AGENT' ? 'fraud.flag_agent' : 'fraud.flag_transaction');
        $id = (int) match ($in['subject_type']) {
            'AGENT' => T::byRef('agents', $in['subject'], 'public_ref')->id, 'PLAYER' => T::byRef('player_refs', $in['subject'], 'provider_player_id')->id,
            default => T::byRef(Lookup::table($in['subject'])[0], $in['subject'])->id
        };
        Tx::run(static function () use ($in, $id): void {
            $flag = T::insert('fraud_flags', ['subject_type' => $in['subject_type'], 'subject_id' => $id, 'flagged_by_type' => 'TENANT_USER', 'flagged_by' => Ctx::actor()->id, 'linked_signal_ids' => array_map(intval(...), $in['signals'] ?? [])]);
            T::put('case_notes', ['subject_type' => 'FRAUD_FLAG', 'subject_id' => $flag, 'author_id' => Ctx::actor()->id, 'body' => $in['note']]);
            Trail::audit('fraud.flag_opened', 'fraud_flags', $flag, null, ['subject' => $in['subject_type']], $in['note']);
        });

        return response()->json(['data' => ['done' => true]], 201);
    }

    public function decideFlag(Request $request, int $id): JsonResponse
    {
        $in = In::take($request, ['status' => 'required|in:UNDER_REVIEW,RESOLVED_ACTIONED,RESOLVED_CLEARED', 'note' => 'nullable|string|min:5|max:500|required_unless:status,UNDER_REVIEW']);
        Tx::run(static function () use ($id, $in): void {
            $f = T::lock('fraud_flags', $id);
            if (! in_array($f->status, ['OPEN', 'UNDER_REVIEW'], true)) {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $f->status]);
            }
            T::q('fraud_flags')->where('id', $id)->update(['status' => $in['status'], 'assigned_to' => $f->assigned_to ?? Ctx::actor()->id, 'resolution_note' => $in['note'], 'updated_at' => DB::raw('now()')]);
            Trail::audit('fraud.flag_'.strtolower($in['status']), 'fraud_flags', $id, ['status' => $f->status], ['status' => $in['status']], $in['note']);
        });

        return response()->json(['data' => ['done' => true]]);
    }

    public function fraudRules(Watch $watch): JsonResponse
    {
        $out = [];
        foreach (Rules::ALL as $k => $r) {
            $row = $watch->rule($k);
            $out[] = ['key' => $k, 'title' => $r['title'], 'severity' => $row->severity_default, 'active' => $row->active, 'values' => array_merge($r['config'], T::json($row->config)), 'defaults' => $r['config'], 'own' => $row->tenant_id !== null, 'version' => (int) $row->version];
        }

        return response()->json(['data' => $out]);
    }

    public function saveFraudRule(Request $request, Watch $watch, string $key): JsonResponse
    {
        $rule = Rules::ALL[$key] ?? throw DomainError::notFound();
        $in = In::take($request, ['active' => 'required|boolean', 'severity' => 'required|in:LOW,MEDIUM,HIGH', 'values' => 'nullable|array']);
        $config = $rule['config'];
        foreach ($in['values'] ?? [] as $k => $v) {
            if (! array_key_exists($k, $config) || ! is_numeric($v) || $v < 0 || $v > 100_000_000 || (in_array($k, ['days', 'hours', 'minutes'], true) && ($v < 1 || $v > 366))) {
                throw DomainError::validation(["values.$k" => 'INVALID']);
            }
            $config[$k] = is_int($config[$k]) ? (int) $v : (float) $v;
        }
        Tx::run(static function () use ($watch, $key, $in, $config): void {
            $old = $watch->rule($key);
            $row = ['config' => json_encode((object) $config), 'severity_default' => $in['severity'], 'active' => $in['active'] ? 't' : 'f'];
            $old->tenant_id === null ? T::put('fraud_rules', ['rule_key' => $key, 'version' => 1] + $row) : T::q('fraud_rules')->where('id', $old->id)->update($row + ['version' => $old->version + 1, 'updated_at' => DB::raw('now()')]);
            Trail::audit('fraud.rule_changed', 'fraud_rules', null, ['rule' => $key, 'config' => T::json($old->config), 'active' => $old->active], ['config' => $config, 'active' => (bool) $in['active'], 'severity' => $in['severity']]);
        });

        return $this->fraudRules($watch);
    }

    /** @return array{type: string, ref: ?string, name: ?string} */
    private function subject(string $type, int $id): array
    {
        $r = match ($type) {
            'AGENT' => T::q('agents')->where('id', $id)->first(['public_ref as ref', 'display_name as name']),
            'PLAYER' => T::q('player_refs')->where('id', $id)->first(['provider_player_id as ref', 'display_masked as name']),
            'STAFF' => T::q('tenant_users')->where('id', $id)->selectRaw('NULL AS ref, display_name AS name')->first(),
            'TRANSACTION' => T::q('deposit_requests')->where('id', $id)->selectRaw('reference AS ref, NULL AS name')->first(), default => null
        };

        return ['type' => $type, 'ref' => $r?->ref, 'name' => $r?->name];
    }

    // ----- reports -------------------------------------------------------------------------------------------------

    public function reports(): JsonResponse
    {
        $out = [];
        foreach (Catalogue::all() as $id => $r) {
            if ($this->access->has("reports.$id.view")) {
                $out[] = ['id' => $id, 'title' => $r['title'], 'amounts' => $r['amounts'], 'time' => $r['time'], 'can_export' => $this->access->has("reports.$id.export")];
            }
        }

        return response()->json(['data' => $out]);
    }

    public function report(Request $request, Reports $reports, string $id): JsonResponse
    {
        isset(Catalogue::all()[$id]) || throw DomainError::notFound();
        $this->access->need("reports.$id.view");

        return response()->json(['data' => $reports->show($id, Reports::days($request->query('from'), $request->query('to')), (int) $request->query('page', '0'))]);
    }

    public function export(Request $request, Reports $reports, string $id): JsonResponse
    {
        isset(Catalogue::all()[$id]) || throw DomainError::notFound();
        $this->access->need("reports.$id.export");
        $in = In::take($request, ['from' => 'nullable|string|max:10', 'to' => 'nullable|string|max:10']);
        $j = $reports->ask($id, Reports::days($in['from'], $in['to']));

        return response()->json(['data' => ['ref' => $j->public_ref, 'status' => $j->status]], 202);
    }

    public function exports(): JsonResponse
    {
        $a = Ctx::actor();
        $rows = T::q('export_jobs')->where(['requested_by_realm' => $a->realm, 'requested_by' => $a->id])->orderByDesc('id')->limit(30)->get();

        return response()->json(['data' => $rows->map(static fn (object $j): array => ['ref' => $j->public_ref, 'report' => $j->report_id, 'title' => Catalogue::all()[$j->report_id]['title'] ?? $j->report_id, 'days' => T::json($j->params), 'status' => $j->status, 'rows' => $j->row_count, 'failure' => $j->failure, 'file' => $j->file_id === null ? null : Files::wire((int) $j->file_id), 'at' => Ref::iso($j->created_at)])]);
    }

    public function floatControl(Request $request, FloatControl $control): JsonResponse
    {
        $in = In::take($request, ['from' => 'nullable|string|max:10', 'to' => 'nullable|string|max:10', 'agent' => 'nullable|string|max:40']);
        $d = Reports::days($in['from'], $in['to']);

        return response()->json(['data' => $control->between($d['from'], $d['to'], $in['agent'] === null ? null : (int) T::byRef('agents', $in['agent'], 'public_ref')->id) + ['closed_days' => $control->days()]]);
    }

    // ----- audit ---------------------------------------------------------------------------------------------------

    public function audit(Request $request): JsonResponse
    {
        $in = In::take($request, ['group' => 'nullable|in:'.implode(',', array_keys(self::AUDIT)), 'q' => 'nullable|string|max:100', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d']);
        $groups = array_values(array_filter(array_keys(self::AUDIT), fn (string $g): bool => ($in['group'] === null || $in['group'] === $g) && $this->access->has("audit.view_$g")));
        if ($groups === []) {
            throw DomainError::because('FORBIDDEN');
        }
        $starts = array_unique(array_merge(...array_map(static fn (string $g): array => self::AUDIT[$g], $groups)));
        $tz = Settings::tenant()->timezone;
        $q = T::q('audit_events')->where(static function ($q) use ($starts): void {
            foreach ($starts as $s) {
                $q->orWhereRaw('action LIKE ?', [addcslashes($s, '_%').'%']);
            }
        })->when($in['q'] !== null, static fn ($q) => $q->where(static fn ($x) => $x->whereRaw('action ILIKE ?', ['%'.addcslashes($in['q'], '%_\\').'%'])->orWhere('correlation_id', $in['q'])->orWhereRaw('reason ILIKE ?', ['%'.addcslashes($in['q'], '%_\\').'%'])))
            ->when($in['from'] !== null, static fn ($q) => $q->whereRaw('occurred_at >= ?::date::timestamp AT TIME ZONE ?', [$in['from'], $tz]))->when($in['to'] !== null, static fn ($q) => $q->whereRaw('occurred_at < (?::date + 1)::timestamp AT TIME ZONE ?', [$in['to'], $tz]));
        $staff = T::q('tenant_users')->pluck('display_name', 'id');
        $agents = T::q('agents')->pluck('display_name', 'id');

        return response()->json(Page::of($q, $request, static fn (object $e): array => self::auditWire($e, match ($e->actor_type) {
            'TENANT_USER' => $staff[$e->actor_id] ?? 'Staff', 'AGENT' => $agents[$e->actor_id] ?? 'Agent', 'SAAS_USER' => 'Lala Pay', 'PLAYER' => 'Player', 'PROVIDER' => 'Betting site', default => 'System'
        })) + ['groups' => array_values(array_filter(array_keys(self::AUDIT), fn (string $g): bool => $this->access->has("audit.view_$g")))]);
    }

    /** @return array<string, mixed> */
    public static function auditWire(object $e, string $who): array
    {
        return ['id' => (int) $e->id, 'at' => Ref::iso($e->occurred_at), 'who' => $who, 'realm' => $e->actor_type, 'action' => $e->action, 'entity' => $e->entity_type, 'entity_id' => $e->entity_id, 'before' => T::json($e->before_value), 'after' => T::json($e->after_value), 'reason' => $e->reason, 'ip' => $e->ip, 'correlation_id' => $e->correlation_id];
    }
}
