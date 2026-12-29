<?php

declare(strict_types=1);

namespace App\Http\Saas;

use App\Http\Office\OfficeInsight;
use App\Http\Office\OfficeSettings;
use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Http\In;
use App\Kernel\Http\Page;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Approvals\Approvals;
use App\Modules\Emergency\Emergency;
use App\Modules\Fraud\Rules;
use App\Modules\Ops\Health;
use App\Modules\Reconciliation\Reconciliation;
use App\Modules\Withdrawals\Reasons;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** What belongs to the whole platform: methods, rights, health, alerts, the big brakes. */
final class SaasPlatform
{
    // ----- catalogue -----------------------------------------------------------------------------------------------

    public function methods(): JsonResponse
    {
        return response()->json(['data' => DB::table('payment_methods_catalog')->orderBy('sort_order')->get()->map(static fn (object $m): array => ['code' => $m->code, 'name' => $m->display_name, 'deposits' => $m->deposit_enabled, 'withdrawals' => $m->withdrawal_enabled, 'maintenance' => $m->maintenance, 'active' => $m->active, 'min' => $m->min_amount, 'max' => $m->max_amount, 'instructions' => $m->instructions, 'number_format' => $m->validation_regex, 'order' => (int) $m->sort_order])]);
    }

    public function saveMethod(Request $request): JsonResponse
    {
        $in = In::take($request, ['code' => ['required', 'string', 'regex:/^[A-Z][A-Z0-9_]{1,30}$/'], 'name' => 'required|string|min:2|max:60', 'deposits' => 'required|boolean', 'withdrawals' => 'required|boolean', 'maintenance' => 'required|boolean', 'active' => 'required|boolean', 'min' => 'nullable|decimal:0,2|gt:0', 'max' => 'nullable|decimal:0,2|gt:0', 'instructions' => 'nullable|string|max:500', 'number_format' => 'nullable|string|max:200', 'order' => 'nullable|integer|min:0|max:1000']);
        if ($in['number_format'] !== null && @preg_match('/'.str_replace('/', '\/', $in['number_format']).'/', '') === false) {
            throw DomainError::validation(['number_format' => 'INVALID']);
        }
        if ($in['min'] !== null && $in['max'] !== null && (float) $in['min'] > (float) $in['max']) {
            throw DomainError::validation(['max' => 'BELOW_MIN']);
        }
        $row = ['display_name' => $in['name'], 'deposit_enabled' => $in['deposits'] ? 't' : 'f', 'withdrawal_enabled' => $in['withdrawals'] ? 't' : 'f', 'maintenance' => $in['maintenance'] ? 't' : 'f', 'active' => $in['active'] ? 't' : 'f', 'min_amount' => $in['min'], 'max_amount' => $in['max'], 'instructions' => $in['instructions'], 'validation_regex' => $in['number_format'], 'sort_order' => (int) ($in['order'] ?? 100)];
        $db = DB::connection('pgsql_owner');
        $old = $db->table('payment_methods_catalog')->where('code', $in['code'])->first();
        $db->transaction(static function () use ($db, $old, $row, $in): void {
            if ($old !== null) {
                $db->table('payment_methods_catalog')->where('id', $old->id)->update($row + ['updated_at' => DB::raw('now()')]);

                return;
            }
            $id = $db->table('payment_methods_catalog')->insertGetId($row + ['code' => $in['code']]);
            // Existing companies get a new method switched off; they decide when to use it.
            $db->insert('INSERT INTO tenant_payment_methods (tenant_id, catalog_id, sort_order, active) SELECT id, ?, ?, FALSE FROM tenants ON CONFLICT (tenant_id, catalog_id) DO NOTHING', [$id, $row['sort_order']]);
        });
        Trail::audit('platform.method_changed', 'payment_methods_catalog', null, $old === null ? null : (array) $old, $row + ['code' => $in['code']]);

        return $this->methods();
    }

    public function providers(): JsonResponse
    {
        $rows = DB::select('SELECT p.*, (SELECT semver FROM provider_adapter_versions v WHERE v.provider_id = p.id ORDER BY v.id DESC LIMIT 1) AS semver, (SELECT certified FROM provider_adapter_versions v WHERE v.provider_id = p.id ORDER BY v.id DESC LIMIT 1) AS certified,
            (SELECT count(*) FROM tenant_provider_integrations i WHERE i.provider_id = p.id) AS used FROM provider_definitions p ORDER BY p.display_name');

        return response()->json(['data' => array_map(static fn (object $p): array => ['code' => $p->code, 'name' => $p->display_name, 'pattern' => $p->integration_pattern, 'active' => $p->active, 'version' => $p->semver, 'certified' => (bool) $p->certified, 'used_by' => (int) $p->used], $rows)]);
    }

    public function reasons(): JsonResponse
    {
        $now = DB::table('tenant_withdrawal_reasons')->where('protected_by_saas', true)->selectRaw('code, min(display_label) AS label, count(DISTINCT display_label) AS labels')->groupBy('code')->get()->keyBy('code');

        return response()->json(['data' => array_map(static fn (array $r): array => ['code' => $r[0], 'label' => $now[$r[0]]->label ?? $r[1], 'category' => $r[2], 'action' => $r[3], 'differs' => ($now[$r[0]]->labels ?? 1) > 1, 'system' => in_array($r[0], Reasons::SYSTEM_ONLY, true)], Reasons::PROTECTED)]);
    }

    public function saveReason(Request $request, string $code): JsonResponse
    {
        in_array($code, array_column(Reasons::PROTECTED, 0), true) || throw DomainError::notFound();
        $in = In::take($request, ['label' => 'required|string|min:3|max:120']);
        DB::table('tenant_withdrawal_reasons')->where(['code' => $code, 'protected_by_saas' => true])->update(['display_label' => trim($in['label']), 'version' => DB::raw('version + 1'), 'updated_at' => DB::raw('now()')]);
        Trail::audit('platform.reason_changed', 'tenant_withdrawal_reasons', null, null, ['code' => $code, 'label' => $in['label']]);

        return $this->reasons();
    }

    /** The outermost limit: a right closed here cannot be given to anybody in any company. */
    public function rights(): JsonResponse
    {
        return response()->json(['data' => DB::table('permissions as p')->leftJoin('platform_grant_boundaries as b', 'b.permission_id', '=', 'p.id')->where('p.saas_only', false)->where('p.category', '<>', 'agent_realm')->orderBy('p.category')->orderBy('p.key')->get(['p.key', 'p.category', 'p.dangerous', 'b.id as b'])->map(static fn (object $p): array => ['key' => $p->key, 'group' => $p->category, 'dangerous' => $p->dangerous, 'open' => $p->b !== null])]);
    }

    public function saveRight(Request $request): JsonResponse
    {
        $in = In::take($request, ['key' => 'required|string|max:100', 'open' => 'required|boolean', 'reason' => 'required|string|min:5|max:500']);
        $id = DB::table('permissions')->where(['key' => $in['key'], 'saas_only' => false])->value('id') ?? throw DomainError::notFound();
        Tx::run(static function () use ($in, $id): void {
            $in['open'] ? DB::insert('INSERT INTO platform_grant_boundaries (permission_id) VALUES (?) ON CONFLICT DO NOTHING', [$id]) : DB::table('platform_grant_boundaries')->where('permission_id', $id)->delete();
            Trail::audit('permissions.boundary_changed', 'permissions', (int) $id, null, ['key' => $in['key'], 'open' => (bool) $in['open']], $in['reason']);
        });

        return $this->rights();
    }

    // ----- health and alerts ---------------------------------------------------------------------------------------

    public function overview(Health $health): JsonResponse
    {
        $n = DB::selectOne("SELECT (SELECT count(*) FROM tenants WHERE status = 'ACTIVE') AS companies, (SELECT count(*) FROM agents WHERE status = 'ACTIVE') AS agents, (SELECT count(*) FROM deposit_requests WHERE status = 'CONFIRMED' AND finalized_at > now() - interval '24 hours') AS deposits,
            (SELECT count(*) FROM withdrawal_requests WHERE status = 'CONFIRMED' AND finalized_at > now() - interval '24 hours') AS withdrawals, (SELECT count(*) FROM ops_alerts WHERE resolved_at IS NULL) AS alerts, (SELECT count(*) FROM reconciliation_mismatches WHERE resolved_at IS NULL) AS mismatches,
            (SELECT count(*) FROM emergency_controls WHERE status = 'ACTIVE') AS emergencies, (SELECT count(*) FROM contact_messages WHERE handled_at IS NULL) AS messages");
        $days = DB::select("WITH d AS (SELECT generate_series(current_date - 13, current_date, '1 day')::date AS day) SELECT d.day::text, coalesce(x.n, 0) AS deposits, coalesce(y.n, 0) AS withdrawals FROM d
            LEFT JOIN (SELECT finalized_at::date AS day, count(*) AS n FROM deposit_requests WHERE status = 'CONFIRMED' AND finalized_at > current_date - 14 GROUP BY 1) x ON x.day = d.day LEFT JOIN (SELECT finalized_at::date AS day, count(*) AS n FROM withdrawal_requests WHERE status = 'CONFIRMED' AND finalized_at > current_date - 14 GROUP BY 1) y ON y.day = d.day ORDER BY d.day");
        $deep = $health->deep();
        $late = array_values(array_filter($deep['jobs'], static fn (array $j): bool => $j['late']));

        return response()->json(['data' => ['numbers' => array_map(intval(...), (array) $n), 'days' => $days, 'healthy' => $late === [] && $deep['database']['ok'] && $deep['cache']['ok'] && $deep['queue']['ok'] && $deep['files']['ok']]]);
    }

    public function health(Health $health): JsonResponse
    {
        $runs = DB::select('SELECT DISTINCT ON (suite) * FROM reconciliation_runs ORDER BY suite, id DESC');
        $bad = DB::table('reconciliation_mismatches as m')->leftJoin('tenants as t', 't.id', '=', 'm.tenant_id')->whereNull('m.resolved_at')->orderByDesc('m.id')->limit(100)->get(['m.*', 't.name']);

        return response()->json(['data' => ['deep' => $health->deep(), 'suites' => array_map(static fn (object $r): array => ['suite' => $r->suite, 'at' => Ref::iso($r->finished_at ?? $r->started_at), 'mismatches' => $r->mismatch_count, 'error' => $r->error], $runs),
            'mismatches' => $bad->map(static fn (object $m): array => ['suite' => $m->suite, 'class' => $m->class, 'severity' => $m->severity, 'company' => $m->name, 'summary' => $m->summary, 'evidence' => T::json($m->evidence), 'since' => Ref::iso($m->first_seen_at)]),
            'dead_events' => DB::table('outbox_messages')->where('status', 'DEAD')->orderByDesc('id')->limit(50)->get(['id', 'event_type', 'attempt_count', 'created_at'])->map(static fn (object $o): array => ['id' => (int) $o->id, 'type' => $o->event_type, 'attempts' => (int) $o->attempt_count, 'at' => Ref::iso($o->created_at)]),
            'failed_jobs' => DB::table('failed_jobs')->orderByDesc('id')->limit(50)->get()->map(static fn (object $j): array => ['id' => $j->uuid, 'queue' => $j->queue, 'job' => json_decode($j->payload, true)['displayName'] ?? '', 'error' => mb_substr(strtok($j->exception, "\n") ?: '', 0, 300), 'at' => Ref::iso($j->failed_at)])]]);
    }

    public function runCheck(Request $request, Reconciliation $reconciliation, Health $health): JsonResponse
    {
        $in = In::take($request, ['suite' => 'required|in:'.implode(',', [...array_keys(Reconciliation::SUITES), 'statements'])]);
        $reconciliation->run($in['suite']);
        Trail::audit('platform.check_run', 'reconciliation_runs', null, null, $in);

        return $this->health($health);
    }

    public function retry(Request $request, Health $health): JsonResponse
    {
        $in = In::take($request, ['event_id' => 'nullable|integer', 'job_id' => 'nullable|uuid']);
        if ($in['event_id'] !== null) {
            DB::table('outbox_messages')->where(['id' => $in['event_id'], 'status' => 'DEAD'])->update(['status' => 'PENDING', 'attempt_count' => 0, 'available_at' => DB::raw('now()')]) === 1 || throw DomainError::notFound();
        } elseif ($in['job_id'] !== null) {
            Artisan::call('queue:retry', ['id' => [$in['job_id']]]);
        }
        Trail::audit('platform.work_retried', 'platform', null, null, $in);

        return $this->health($health);
    }

    public function alerts(Request $request): JsonResponse
    {
        $in = In::take($request, ['show' => 'nullable|in:open,all']);
        $q = DB::table('ops_alerts as a')->leftJoin('tenants as t', 't.id', '=', 'a.tenant_id')->select('a.*', 't.name as company')->when(($in['show'] ?? 'open') === 'open', static fn ($q) => $q->whereNull('a.resolved_at'));

        return response()->json(Page::of($q, $request, static fn (object $a): array => ['id' => (int) $a->id, 'severity' => $a->severity, 'code' => $a->code, 'title' => $a->title, 'company' => $a->company, 'detail' => T::json($a->detail), 'at' => Ref::iso($a->created_at), 'seen_at' => Ref::iso($a->acknowledged_at), 'resolved_at' => Ref::iso($a->resolved_at)], 'a.id'));
    }

    public function decideAlert(Request $request, int $id): JsonResponse
    {
        $in = In::take($request, ['action' => 'required|in:SEEN,DONE']);
        $a = Ctx::actor();
        DB::table('ops_alerts')->where('id', $id)->update($in['action'] === 'SEEN' ? ['acknowledged_by_realm' => $a->realm, 'acknowledged_by' => $a->id, 'acknowledged_at' => DB::raw('now()')] : ['resolved_at' => DB::raw('now()')]) === 1 || throw DomainError::notFound();
        Trail::audit('platform.alert_'.strtolower($in['action']), 'ops_alerts', $id);

        return response()->json(['data' => ['done' => true]]);
    }

    public function messages(Request $request): JsonResponse
    {
        return response()->json(Page::of(DB::table('contact_messages'), $request, static fn (object $m): array => ['id' => (int) $m->id, 'name' => $m->name, 'email' => $m->email, 'company' => $m->company, 'topic' => $m->topic, 'message' => $m->message, 'at' => Ref::iso($m->created_at), 'handled_at' => Ref::iso($m->handled_at)]));
    }

    public function messageDone(int $id): JsonResponse
    {
        DB::table('contact_messages')->where('id', $id)->update(['handled_at' => DB::raw('now()')]) === 1 || throw DomainError::notFound();

        return response()->json(['data' => ['done' => true]]);
    }

    // ----- fraud across companies, brakes, approvals, audit -----------------------------------------------------------

    public function fraud(Request $request): JsonResponse
    {
        Trail::audit('platform.fraud_viewed', 'fraud_signals', null);
        $signals = DB::table('fraud_signals as s')->join('tenants as t', 't.id', '=', 's.tenant_id')->whereIn('s.rule_key', ['S1', 'S2', 'S12', 'S20', 'S23'])->select('s.*', 't.name as company');
        $shared = DB::select("SELECT r.ref_token, count(DISTINCT r.tenant_id) AS companies, count(*) AS uses, max(r.created_at) AS last_at, string_agg(DISTINCT t.name, ', ') AS names FROM external_transaction_refs r JOIN tenants t ON t.id = r.tenant_id WHERE r.created_at > now() - interval '30 days' GROUP BY r.ref_token HAVING count(DISTINCT r.tenant_id) > 1 ORDER BY max(r.created_at) DESC LIMIT 100");

        return response()->json(Page::of($signals, $request, static fn (object $s): array => ['id' => (int) $s->id, 'company' => $s->company, 'rule' => $s->rule_key, 'title' => Rules::ALL[$s->rule_key]['title'], 'severity' => $s->severity, 'facts' => T::json($s->evidence), 'at' => Ref::iso($s->occurred_at)], 's.id')
            + ['shared_references' => array_map(static fn (object $r): array => ['companies' => $r->names, 'uses' => (int) $r->uses, 'last_at' => Ref::iso($r->last_at)], $shared)]);
    }

    public function emergencies(): JsonResponse
    {
        $rows = DB::table('emergency_controls as e')->leftJoin('tenants as t', 't.id', '=', 'e.tenant_id')->leftJoin('agents as a', 'a.id', '=', 'e.agent_id')->leftJoin('tenant_payment_methods as m', 'm.id', '=', 'e.payment_method_id')->leftJoin('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')
            ->orderByRaw("e.status = 'ACTIVE' DESC, e.id DESC")->limit(100)->get(['e.*', 't.name as company', 'a.display_name as agent_name', 'a.public_ref as agent_ref', 'c.code as method_code']);

        return response()->json(['data' => $rows->map(static fn (object $e): array => OfficeSettings::emergencyWire($e) + ['company' => $e->company])]);
    }

    /** Stopping everybody, or one bank everywhere, needs two people. */
    public function pullBrake(Request $request, Emergency $emergency, Approvals $approvals): JsonResponse
    {
        $in = In::take($request, ['scope' => 'required|in:PLATFORM,RAIL,TENANT,DIRECTION', 'direction' => 'nullable|in:DEPOSITS,WITHDRAWALS,BOTH', 'method' => 'nullable|required_if:scope,RAIL|string|max:40', 'company' => 'nullable|required_if:scope,TENANT|string|max:40', 'minutes' => 'nullable|integer|min:5|max:43200', 'reason' => 'required|string|min:5|max:500']);
        $row = OfficeSettings::brake($in);
        if ($in['scope'] === 'TENANT') {
            $t = DB::table('tenants')->where('public_ref', $in['company'])->first() ?? throw DomainError::notFound();
            $e = Ctx::as((int) $t->id, static fn (): object => $emergency->activate($row), Ctx::actor());

            return response()->json(['data' => ['id' => (int) $e->id]], 201);
        }
        if ($in['scope'] === 'DIRECTION') {
            return response()->json(['data' => ['id' => (int) $emergency->activate($row)->id]], 201);
        }
        if ($in['scope'] === 'RAIL') {
            DB::table('payment_methods_catalog')->where('code', $in['method'])->exists() || throw DomainError::validation(['method' => 'UNKNOWN']);
            $row['rail_code'] = $in['method'];
        }
        $a = $approvals->request('EMERGENCY_ACTIVATE', 'saas.emergency.platform', 'platform', crc32($in['scope'].($in['method'] ?? '').($in['direction'] ?? '')), $in['method'] ?? 'PLATFORM', ['control' => $row], $in['reason']);

        return response()->json(['data' => ['approval' => Approvals::wire($a)]], 202);
    }

    public function releaseBrake(Request $request, Emergency $emergency, int $id): JsonResponse
    {
        $in = In::take($request, ['reason' => 'required|string|min:5|max:500']);
        $e = DB::table('emergency_controls')->where('id', $id)->first() ?? throw DomainError::notFound();
        Ctx::as($e->tenant_id === null ? null : (int) $e->tenant_id, static fn (): object => $emergency->release($id, $in['reason']), Ctx::actor());

        return $this->emergencies();
    }

    public function approvals(Request $request): JsonResponse
    {
        $q = DB::table('dual_approval_requests as r')->whereNull('r.tenant_id')->leftJoin('saas_users as u', 'u.id', '=', 'r.initiated_by')->select('r.*', 'u.display_name as who');

        return response()->json(Page::of($q, $request, static fn (object $r): array => Approvals::wire($r) + ['asked_by' => $r->who], 'r.id'));
    }

    public function decideApproval(Request $request, Approvals $approvals, int $id): JsonResponse
    {
        $in = In::take($request, ['approve' => 'required|boolean', 'reason' => 'nullable|string|min:3|max:500|required_if:approve,false']);

        return response()->json(['data' => Approvals::wire($in['approve'] ? $approvals->approve($id) : $approvals->reject($id, $in['reason']))]);
    }

    public function audit(Request $request): JsonResponse
    {
        $in = In::take($request, ['q' => 'nullable|string|max:100', 'company' => 'nullable|string|max:40', 'platform' => 'nullable|in:0,1']);
        $q = DB::table('audit_events as e')->leftJoin('tenants as t', 't.id', '=', 'e.tenant_id')->leftJoin('saas_users as u', static fn ($j) => $j->on('u.id', '=', 'e.actor_id')->where('e.actor_type', 'SAAS_USER'))->select('e.*', 't.name as company', 'u.display_name as who')
            ->when($in['platform'] === '1', static fn ($q) => $q->where('e.actor_type', 'SAAS_USER'))->when($in['company'] !== null, static fn ($q) => $q->where('t.public_ref', $in['company']))
            ->when($in['q'] !== null, static fn ($q) => $q->where(static fn ($x) => $x->whereRaw('e.action ILIKE ?', ['%'.addcslashes($in['q'], '%_\\').'%'])->orWhere('e.correlation_id', $in['q'])));

        return response()->json(Page::of($q, $request, static fn (object $e): array => OfficeInsight::auditWire($e, $e->who ?? ['TENANT_USER' => 'Company staff', 'AGENT' => 'Agent', 'SAAS_USER' => 'Lala Pay', 'PLAYER' => 'Player', 'PROVIDER' => 'Betting site'][$e->actor_type] ?? 'System') + ['company' => $e->company], 'e.id'));
    }
}
