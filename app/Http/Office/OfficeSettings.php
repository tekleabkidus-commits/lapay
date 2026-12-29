<?php

declare(strict_types=1);

namespace App\Http\Office;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Http\In;
use App\Kernel\Money\Money;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Approvals\Approvals;
use App\Modules\Authorization\Access;
use App\Modules\Emergency\Emergency;
use App\Modules\Features\Features;
use App\Modules\Limits\Limits;
use App\Modules\Notify\Preferences;
use App\Modules\Notify\Telegram;
use App\Modules\Routing\Routing;
use App\Modules\Tenancy\Branding;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Provisioner;
use App\Modules\Tenancy\Settings;
use App\Modules\Withdrawals\Reasons;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** How the company works. Every group has its own right to change it. */
final class OfficeSettings
{
    private const SECONDS = 'integer|min:10|max:2592000';

    /** group => [right to change, [setting => rule]]. A rule with "nullable" means empty = no limit. */
    private const GROUPS = [
        'financial' => ['settings.financial.edit', [
            'deposit_expiry_seconds' => 'integer|min:120|max:86400', 'deposit_code_required' => 'boolean', 'deposit_picture_required' => 'boolean', 'agent_action_sla_seconds' => 'integer|min:30|max:86400', 'dual_credit_threshold' => 'nullable|money', 'upward_customization_max_pct' => 'nullable|numeric|min:0|max:10000',
            'on_behalf_max' => 'nullable|money', 'on_behalf_daily_amount' => 'nullable|money', 'payout_proof_threshold' => 'nullable|money', 'funding_request_review_sla_seconds' => self::SECONDS, 'funding_full_cashout_only' => 'boolean', 'manual_deposit_reasons' => 'reasons']],
        'routing' => ['settings.routing.edit', [
            'max_reassignments' => 'integer|min:0|max:20', 'withdrawal_accept_sla_seconds' => self::SECONDS, 'withdrawal_processing_sla_seconds' => self::SECONDS, 'withdrawal_routing_retry_seconds' => 'integer|min:10|max:600', 'withdrawal_routing_max_window_seconds' => self::SECONDS,
            'min_hold_headroom_seconds' => 'integer|min:60|max:86400', 'frozen_escalation_seconds' => self::SECONDS, 'obligation_escalation_seconds' => self::SECONDS, 'route_to_idle_agents' => 'boolean']],
        'presence' => ['settings.presence.edit', [
            'presence_idle_seconds' => 'integer|min:30|max:7200', 'presence_away_seconds' => 'integer|min:30|max:14400', 'presence_offline_seconds' => 'integer|min:60|max:28800', 'presence_heartbeat_loss_seconds' => 'integer|min:60|max:600', 'presence_processing_grace_seconds' => 'integer|min:0|max:3600']],
        'limits' => ['settings.limits.edit', [
            'player_max_concurrent_unpaid_deposits' => 'nullable|integer|min:1|max:1000', 'player_unpaid_deposits_per_hour' => 'nullable|integer|min:1|max:1000', 'player_unpaid_deposits_per_day' => 'nullable|integer|min:1|max:10000', 'player_max_concurrent_withdrawals' => 'nullable|integer|min:1|max:1000',
            'player_withdrawal_cancels_per_day' => 'nullable|integer|min:0|max:1000', 'max_active_accounts' => 'integer|min:1|max:50', 'max_stored_accounts_per_method' => 'integer|min:1|max:50', 'hierarchy_max_depth' => 'integer|min:1|max:10']],
        'agents' => ['settings.features.edit', [
            'payment_account_approval_mode' => 'in:AUTO_APPROVE,ADMIN_APPROVAL_REQUIRED', 'agent_mfa_required' => 'boolean', 'leaderboard_visibility' => 'in:OWN,ALL', 'telegram_max_identities' => 'integer|min:1|max:10']],
        'ranking' => ['ranking.configure_schedule', ['ranking_interval_days' => 'integer|min:1|max:90', 'ranking_time' => 'regex:/^([01]\d|2[0-3]):[0-5]\d$/']],
    ];

    public function __construct(private Access $access) {}

    public function show(Provisioner $provisioner): JsonResponse
    {
        $t = Settings::tenant();
        $s = Settings::row();
        $groups = [];
        foreach (self::GROUPS as $name => [$permission, $fields]) {
            $groups[$name] = ['can_edit' => $this->access->has($permission), 'values' => []];
            foreach (array_keys($fields) as $f) {
                $groups[$name]['values'][$f] = $f === 'manual_deposit_reasons' ? T::json($s->{$f}) : $s->{$f};
            }
        }

        return response()->json(['data' => ['company' => ['ref' => $t->public_ref, 'name' => $t->name, 'slug' => $t->slug, 'status' => $t->status, 'currency' => trim($t->operating_currency), 'timezone' => $t->timezone, 'demo' => $t->is_demo], 'version' => (int) $s->version, 'groups' => $groups,
            'checklist' => $provisioner->checklist(), 'limits_confirmed_at' => Ref::iso($t->limits_confirmed_at)]]);
    }

    public function change(Request $request, string $group): JsonResponse
    {
        [$permission, $rules] = self::GROUPS[$group] ?? throw DomainError::notFound();
        $this->access->need($permission);
        $in = In::take($request, ['version' => 'required|integer', 'values' => 'required|array|min:1']);
        $set = [];
        foreach ($in['values'] as $k => $v) {
            $rule = $rules[$k] ?? throw DomainError::validation([(string) $k => 'UNKNOWN']);
            $empty = $v === null || $v === '';
            if ($empty && str_starts_with($rule, 'nullable')) {
                $set[$k] = null;
            } elseif (str_contains($rule, 'money')) {
                $m = Money::parse(is_array($v) ? $v : ['amount' => (string) $v, 'currency' => trim(Settings::currency())], trim(Settings::currency()), $k);
                $set[$k] = $m->isPositive() || $k === 'dual_credit_threshold' ? $m->amount : throw DomainError::validation([$k => 'POSITIVE']);
            } elseif ($rule === 'reasons') {
                $set[$k] = self::reasons($v);
            } elseif ($empty || is_array($v) || Validator::make(['v' => $v], ['v' => $rule === 'boolean' ? $rule : explode('|', $rule)])->fails()) {
                throw DomainError::validation([(string) $k => 'INVALID']);
            } else {
                $set[$k] = $rule === 'boolean' ? (filter_var($v, FILTER_VALIDATE_BOOL) ? 't' : 'f') : $v;
            }
        }
        if ($group === 'presence') {
            $now = (array) Settings::row();
            $p = static fn (string $k): int => (int) ($set["presence_{$k}_seconds"] ?? $now["presence_{$k}_seconds"]);
            if (! ($p('idle') < $p('away') && $p('away') < $p('offline'))) {
                throw DomainError::validation(['presence_away_seconds' => 'ORDER']);
            }
        }
        if ($group === 'financial') {
            $now = Settings::row();
            $on = static fn (string $k): bool => isset($set[$k]) ? $set[$k] === 't' : (bool) $now->{$k};
            if (! $on('deposit_code_required') && ! $on('deposit_picture_required')) {
                throw DomainError::validation(['deposit_code_required' => 'ONE_NEEDED'], 'The player must send a transaction code or a screenshot.');
            }
        }
        Settings::change($set, (int) $in['version'], $group === 'ranking' ? 'ranking.schedule_changed' : "settings.{$group}_changed");
        if ($group === 'ranking') {
            DB::update('UPDATE tenant_settings s SET ranking_next_at = NULL WHERE s.tenant_id = ?', [Ctx::tenant()]);
        }

        return $this->show(app(Provisioner::class));
    }

    // ----- limits ------------------------------------------------------------------------------------------------

    public function limits(): JsonResponse
    {
        $own = T::q('tenant_limits')->whereNull('payment_method_id')->get()->keyBy('limit_key');
        $rows = [];
        foreach ([...Limits::AMOUNT_KEYS, ...Limits::COUNT_KEYS] as $k) {
            $rows[$k] = ['kind' => in_array($k, Limits::COUNT_KEYS, true) ? 'count' : 'amount', 'set' => isset($own[$k]), 'value' => Limits::value($k), 'default' => config("lalapay.limits.$k")];
        }
        $by = T::q('tenant_limits as l')->whereNotNull('l.payment_method_id')->join('tenant_payment_methods as m', 'm.id', '=', 'l.payment_method_id')->join('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')->get(['l.limit_key', 'l.value', 'l.value_int', 'c.code']);

        return response()->json(['data' => ['limits' => $rows, 'by_method' => $by->map(static fn (object $l): array => ['key' => $l->limit_key, 'method' => $l->code, 'value' => $l->value ?? $l->value_int])->all(), 'currency' => trim(Settings::currency()), 'confirmed_at' => Ref::iso(Settings::tenant()->limits_confirmed_at)]]);
    }

    /** Saving them is also the confirmation without which a company cannot start (decision 7). */
    public function saveLimits(Request $request): JsonResponse
    {
        $in = In::take($request, ['limits' => 'required|array', 'method' => 'nullable|string|max:40', 'confirm' => 'nullable|boolean']);
        $rows = self::parseLimits($in['limits'], true);
        $method = $in['method'] === null ? null : (int) Methods::byCode($in['method'])->id;
        if ($in['confirm'] && ($method !== null || array_diff(['deposit_min', 'deposit_max', 'withdrawal_min', 'withdrawal_max'], array_keys($rows)) !== [])) {
            throw DomainError::validation(['limits' => 'INCOMPLETE']);
        }
        Tx::run(static function () use ($rows, $method, $in): void {
            DB::table('tenants')->where('id', Ctx::tenant())->lockForUpdate()->first();
            $before = [];
            foreach ($rows as $k => $v) {
                $old = T::q('tenant_limits')->where(['limit_key' => $k, 'payment_method_id' => $method])->first();
                $before[$k] = $old === null ? 'default' : ($old->value ?? $old->value_int);
                T::q('tenant_limits')->where(['limit_key' => $k, 'payment_method_id' => $method])->delete();
                // A row without a value means "unlimited"; for one method it means "no own limit", so the row goes away.
                if ($method === null || $v !== null) {
                    T::put('tenant_limits', ['limit_key' => $k, 'payment_method_id' => $method, 'updated_by' => Ctx::actor()->id, in_array($k, Limits::COUNT_KEYS, true) ? 'value_int' : 'value' => $v]);
                }
            }
            foreach (['deposit', 'withdrawal'] as $d) {
                [$min, $max] = [Limits::value($d.'_min', null, $method), Limits::value($d.'_max', null, $method)];
                if ($min !== null && $max !== null && Money::db((string) $min)->gt(Money::db((string) $max))) {
                    throw DomainError::validation([$d.'_max' => 'BELOW_MIN']);
                }
            }
            Trail::audit('limits.changed', 'tenant_limits', null, $before, $rows + ['method' => $in['method']]);
            if ($in['confirm']) {
                DB::table('tenants')->where('id', Ctx::tenant())->whereNull('limits_confirmed_at')->update(['limits_confirmed_at' => DB::raw('now()'), 'limits_confirmed_by' => Ctx::actor()->id]);
                Trail::audit('limits.confirmed', 'tenants', Ctx::tenant());
            }
        });

        return $this->limits();
    }

    /**
     * @param  array<mixed>  $in
     * @return array<string, string|int|null>
     */
    public static function parseLimits(array $in, bool $company): array
    {
        $cur = trim(Settings::currency());
        $out = [];
        foreach ($in as $k => $v) {
            $empty = $v === null || $v === '';
            if (in_array($k, Limits::COUNT_KEYS, true)) {
                if (! $empty && (! ctype_digit((string) (is_array($v) ? 'x' : $v)) || (int) $v > 1_000_000)) {
                    throw DomainError::validation([$k => 'INVALID']);
                }
                $out[$k] = $empty ? null : (int) $v;
            } elseif (in_array($k, Limits::AMOUNT_KEYS, true)) {
                $m = $empty ? null : Money::parse(is_array($v) ? $v : ['amount' => (string) $v, 'currency' => $cur], $cur, $k);
                if ($m !== null && ($m->isNegative() || ($m->isZero() && str_ends_with($k, '_min')))) {
                    throw DomainError::validation([$k => 'POSITIVE']);
                }
                $out[$k] = $m?->amount;
            } else {
                throw DomainError::validation([(string) $k => 'UNKNOWN']);
            }
        }

        return $out;
    }

    // ----- payment methods, reasons, branding ---------------------------------------------------------------------

    public function methods(): JsonResponse
    {
        return response()->json(['data' => Methods::query()->orderBy('m.sort_order')->get()->map(static fn (object $m): array => ['code' => $m->code, 'name' => Methods::name($m), 'own_name' => $m->display_name, 'active' => $m->active, 'deposits' => $m->deposit_enabled, 'withdrawals' => $m->withdrawal_enabled, 'maintenance' => $m->maintenance,
            'min' => $m->min_amount, 'max' => $m->max_amount, 'instructions' => $m->instructions, 'checks_name' => $m->name_source_declared, 'order' => (int) $m->sort_order, 'platform_off' => ! $m->catalog_active || $m->catalog_maintenance, 'usable' => ['deposits' => Methods::usable($m, 'DEPOSIT'), 'withdrawals' => Methods::usable($m, 'WITHDRAWAL')]])]);
    }

    public function saveMethod(Request $request, string $code): JsonResponse
    {
        $in = In::take($request, ['name' => 'nullable|string|max:60', 'active' => 'required|boolean', 'deposits' => 'required|boolean', 'withdrawals' => 'required|boolean', 'maintenance' => 'required|boolean', 'min' => 'nullable', 'max' => 'nullable', 'instructions' => 'nullable|string|max:500', 'checks_name' => 'nullable|boolean', 'order' => 'nullable|integer|min:0|max:1000']);
        $cur = trim(Settings::currency());
        $money = static fn (mixed $v, string $f): ?string => $v === null || $v === '' ? null : Money::parse(is_array($v) ? $v : ['amount' => (string) $v, 'currency' => $cur], $cur, $f)->amount;
        $m = Methods::byCode($code);
        $min = $money($in['min'], 'min');
        $max = $money($in['max'], 'max');
        if ($min !== null && $max !== null && Money::db($min)->gt(Money::db($max))) {
            throw DomainError::validation(['max' => 'BELOW_MIN']);
        }
        $set = ['display_name' => $in['name'], 'active' => (bool) $in['active'], 'deposit_enabled' => (bool) $in['deposits'], 'withdrawal_enabled' => (bool) $in['withdrawals'], 'maintenance' => (bool) $in['maintenance'], 'min_amount' => $min, 'max_amount' => $max, 'instructions' => $in['instructions'], 'name_source_declared' => (bool) $in['checks_name'], 'sort_order' => (int) ($in['order'] ?? $m->sort_order)];
        Tx::run(static function () use ($m, $set): void {
            T::q('tenant_payment_methods')->where('id', $m->id)->update($set + ['updated_at' => DB::raw('now()')]);
            Trail::audit('settings.method_changed', 'tenant_payment_methods', (int) $m->id, array_intersect_key((array) $m, $set), $set);
        });

        return $this->methods();
    }

    public function reasonList(): JsonResponse
    {
        return response()->json(['data' => T::q('tenant_withdrawal_reasons')->orderBy('sort_order')->get()->map(static fn (object $r): array => ['id' => (int) $r->id, 'code' => $r->code, 'label' => $r->display_label, 'category' => $r->category, 'action' => $r->action, 'impact' => $r->performance_impact, 'active' => $r->active, 'version' => (int) $r->version,
            'protected' => $r->protected_by_saas, 'system' => in_array($r->code, Reasons::SYSTEM_ONLY, true), 'order' => (int) $r->sort_order, 'description' => $r->description])]);
    }

    public function saveReason(Request $request, ?int $id = null): JsonResponse
    {
        $in = In::take($request, ['label' => 'required|string|min:3|max:120', 'category' => 'required|string|in:PLAYER_DETAILS,AGENT,NETWORK,OTHER', 'action' => 'required|in:CANCEL,REDIRECT', 'impact' => 'required|in:NONE,NEGATIVE', 'active' => 'required|boolean', 'description' => 'nullable|string|max:300', 'order' => 'nullable|integer|min:0|max:1000', 'version' => 'nullable|integer']);
        $old = $id === null ? null : T::find('tenant_withdrawal_reasons', $id);
        $this->access->need($old === null ? 'withdrawal_reasons.create' : 'withdrawal_reasons.edit');
        if ($old === null ? $in['action'] === 'CANCEL' : $old->action !== $in['action']) {
            $this->access->need('withdrawal_reasons.configure_action');
        }
        if (($old->performance_impact ?? 'NONE') !== $in['impact']) {
            $this->access->need('withdrawal_reasons.configure_performance_impact');
        }
        if ($old?->protected_by_saas && ($old->action !== $in['action'] || $old->category !== $in['category'] || ! $in['active'] || $old->performance_impact !== $in['impact'])) {
            throw DomainError::because('FORBIDDEN', 'Lala Pay protects this reason. Only its text can change.');
        }
        Tx::run(static function () use ($in, $old, $id): void {
            $set = ['display_label' => trim($in['label']), 'category' => $in['category'], 'action' => $in['action'], 'performance_impact' => $in['impact'], 'active' => (bool) $in['active'], 'description' => $in['description']] + ($in['order'] === null ? [] : ['sort_order' => (int) $in['order']]);
            if ($old === null) {
                $code = substr(trim((string) preg_replace('/[^A-Z0-9]+/', '_', strtoupper($in['label'])), '_'), 0, 50);
                if ($code === '' || T::q('tenant_withdrawal_reasons')->where('code', $code)->exists()) {
                    throw DomainError::validation(['label' => 'TAKEN']);
                }
                $id = T::insert('tenant_withdrawal_reasons', ['active' => $in['active'] ? 't' : 'f', 'code' => $code] + $set);
            } elseif (T::q('tenant_withdrawal_reasons')->where(['id' => $id, 'version' => (int) $in['version']])->update($set + ['version' => $old->version + 1, 'updated_at' => DB::raw('now()')]) !== 1) {
                throw DomainError::because('STALE_RESOURCE_VERSION', null, ['resource_version' => (int) $old->version]);
            }
            Trail::audit('settings.withdrawal_reason_changed', 'tenant_withdrawal_reasons', $id, $old === null ? null : array_intersect_key((array) $old, $set), $set);
        });

        return $this->reasonList();
    }

    public function branding(): JsonResponse
    {
        return response()->json(['data' => Branding::wire()]);
    }

    public function saveBranding(Request $request): JsonResponse
    {
        $in = In::take($request, array_fill_keys(Branding::TEXTS, 'nullable|string|max:160') + array_fill_keys(Branding::COLORS, ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/']) + array_fill_keys(Branding::PICTURES, 'nullable|string|max:60'));
        $given = array_intersect_key($in, $request->all());
        if (array_key_exists('brand_name', $given) && trim((string) $given['brand_name']) === '') {
            throw DomainError::validation(['brand_name' => 'REQUIRED']);
        }
        if (($given['support_telegram_link'] ?? null) !== null && preg_match('#^https://(t\.me|telegram\.me)/[A-Za-z0-9_+/-]{3,64}$#', $given['support_telegram_link']) !== 1) {
            throw DomainError::validation(['support_telegram_link' => 'FORMAT']);
        }
        foreach (Branding::PICTURES as $k) {
            if (($given[$k] ?? null) !== null && ! T::q('files')->where(['public_ref' => $given[$k], 'class' => 'BRANDING'])->whereIn('status', ['PENDING', 'AVAILABLE'])->exists()) {
                throw DomainError::validation([$k => 'UNKNOWN']);
            }
        }
        Tx::run(static function () use ($given): void {
            $old = (array) T::q('tenant_branding')->first();
            T::q('tenant_branding')->update($given + ['updated_at' => DB::raw('now()')]);
            Trail::audit('settings.branding_changed', 'tenant_branding', (int) $old['id'], array_intersect_key($old, $given), $given);
        });

        return $this->branding();
    }

    // ----- features, routing rules ---------------------------------------------------------------------------------

    public function features(): JsonResponse
    {
        return response()->json(['data' => DB::table('feature_catalog')->orderBy('key')->get()->map(static fn (object $f): array => Features::explain($f->key) + ['per_agent' => $f->agent_allowance])]);
    }

    public function saveFeature(Request $request, string $key): JsonResponse
    {
        $in = In::take($request, ['on' => 'required|boolean']);
        DB::table('feature_catalog')->where('key', $key)->exists() || throw DomainError::notFound();
        $x = Features::explain($key);
        if ($in['on'] && ! $x['boundary']) {
            throw DomainError::because('FEATURE_DISABLED', 'Lala Pay has not opened this for your company.', ['feature' => $key]);
        }
        if ($in['on'] && ($missing = Features::missingDependency($key)) !== null) {
            throw DomainError::because('FEATURE_DISABLED', 'Something this needs is missing: '.str_replace('_', ' ', $missing).'.', ['feature' => $key, 'missing' => $missing]);
        }
        Tx::run(static function () use ($key, $in, $x): void {
            $on = $in['on'] ? 't' : 'f';
            DB::insert('INSERT INTO tenant_features (tenant_id, key, enabled, updated_by) VALUES (?,?,?,?) ON CONFLICT (tenant_id, key) DO UPDATE SET enabled = excluded.enabled, version = tenant_features.version + 1, updated_by = excluded.updated_by, updated_at = now()', [Ctx::tenant(), $key, $on, Ctx::actor()->id]);
            Trail::audit('settings.feature_changed', 'tenant_features', null, ['key' => $key, 'on' => $x['enabled']], ['key' => $key, 'on' => (bool) $in['on']]);
            Outbox::emit('tenant.feature_changed', 'TENANT', Ctx::tenant(), ['feature' => $key, 'on' => (bool) $in['on']]);
        });

        return $this->features();
    }

    public function routing(Routing $routing): JsonResponse
    {
        $row = T::q('tenant_routing_policies')->first();

        return response()->json(['data' => ['mode' => $row->mode, 'version' => (int) $row->version, 'policy' => $routing->policy(), 'defaults' => config('lalapay.routing')]]);
    }

    public function saveRouting(Request $request, Routing $routing): JsonResponse
    {
        $in = In::take($request, ['version' => 'required|integer', 'policy' => 'nullable|array']);
        $config = null;
        foreach ($in['policy'] ?? [] as $side => $values) {
            $defaults = config("lalapay.routing.$side") ?? throw DomainError::validation(['policy' => 'UNKNOWN']);
            $this->access->need("routing.configure_$side");
            foreach ((array) $values as $k => $v) {
                if (! isset($defaults[$k]) || ! is_numeric($v) || $v < ($k === 'max_attempts' ? 1 : 0) || $v > ($k === 'max_attempts' ? 50 : 100)) {
                    throw DomainError::validation(["$side.$k" => 'INVALID']);
                }
                $config[$side][$k] = (int) $v;
            }
            $all = array_replace($defaults, $config[$side] ?? []);
            if ($all['rank_weight'] + $all['load_weight'] + $all['fairness_weight'] <= 0) {
                throw DomainError::validation(["$side.rank_weight" => 'ALL_ZERO']);
            }
        }
        if ($config === null) {
            $this->access->need('routing.restore_defaults');
        }
        self::savePolicy('tenant_routing_policies', $config, (int) $in['version'], 'settings.routing_policy_changed');

        return $this->routing($routing);
    }

    /** @param array<string, mixed>|null $config null = back to the defaults */
    public static function savePolicy(string $table, ?array $config, int $version, string $action): void
    {
        Tx::run(static function () use ($table, $config, $version, $action): void {
            $old = T::q($table)->lockForUpdate()->first();
            if ((int) $old->version !== $version) {
                throw DomainError::because('STALE_RESOURCE_VERSION', null, ['resource_version' => (int) $old->version]);
            }
            T::q($table)->where('id', $old->id)->update(['mode' => $config === null ? 'INHERIT' : 'CUSTOM', 'config' => $config === null ? null : json_encode($config), 'version' => $version + 1, 'updated_by' => Ctx::actor()->id, 'updated_at' => DB::raw('now()')]);
            Trail::audit($action, $table, (int) $old->id, ['config' => T::json($old->config)], ['config' => $config]);
        });
    }

    // ----- emergency -----------------------------------------------------------------------------------------------

    public function emergencies(): JsonResponse
    {
        $rows = DB::table('emergency_controls as e')->leftJoin('agents as a', 'a.id', '=', 'e.agent_id')->leftJoin('tenant_payment_methods as m', 'm.id', '=', 'e.payment_method_id')->leftJoin('payment_methods_catalog as c', 'c.id', '=', 'm.catalog_id')
            ->where(static fn ($q) => $q->where('e.tenant_id', Ctx::tenant())->orWhere(static fn ($x) => $x->whereNull('e.tenant_id')->where('e.status', 'ACTIVE')))->orderByRaw("e.status = 'ACTIVE' DESC, e.id DESC")->limit(100)->get(['e.*', 'a.display_name as agent_name', 'a.public_ref as agent_ref', 'c.code as method_code']);

        return response()->json(['data' => $rows->map(static fn (object $e): array => self::emergencyWire($e))]);
    }

    /** @return array<string, mixed> */
    public static function emergencyWire(object $e): array
    {
        return ['id' => (int) $e->id, 'scope' => $e->scope_kind, 'direction' => $e->direction, 'method' => $e->method_code ?? $e->rail_code, 'agent' => ($e->agent_ref ?? null) === null ? null : ['ref' => $e->agent_ref, 'name' => $e->agent_name], 'above' => $e->block_above, 'below' => $e->block_below, 'reason' => $e->reason, 'status' => $e->status,
            'by_platform' => $e->tenant_id === null || $e->activated_by_realm === 'SAAS', 'since' => Ref::iso($e->activated_at), 'ends_at' => Ref::iso($e->auto_expires_at), 'ended_at' => Ref::iso($e->deactivated_at)];
    }

    public function pullBrake(Request $request, Emergency $emergency, Approvals $approvals): JsonResponse
    {
        $in = In::take($request, ['scope' => 'required|in:DIRECTION,METHOD,INTEGRATION,AGENT,THRESHOLD,TENANT', 'direction' => 'nullable|in:DEPOSITS,WITHDRAWALS,BOTH', 'method' => 'nullable|string|max:40', 'agent' => 'nullable|string|max:40', 'integration_id' => 'nullable|integer', 'above' => 'nullable', 'below' => 'nullable', 'minutes' => 'nullable|integer|min:5|max:43200', 'reason' => 'required|string|min:5|max:500']);
        $row = self::brake($in);
        if ($in['scope'] === 'METHOD') {
            $row['payment_method_id'] = (int) Methods::byCode((string) $in['method'])->id;
        } elseif ($in['scope'] === 'AGENT') {
            $row['agent_id'] = (int) T::byRef('agents', (string) $in['agent'], 'public_ref')->id;
        } elseif ($in['scope'] === 'INTEGRATION') {
            $row['integration_id'] = (int) T::find('tenant_provider_integrations', (int) $in['integration_id'])->id;
        }
        $e = $emergency->activate($row);

        return response()->json(['data' => ['id' => (int) $e->id]], 201);
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    public static function brake(array $in, string $currency = 'ETB'): array
    {
        $row = ['scope_kind' => $in['scope'], 'direction' => $in['direction'] ?? 'BOTH', 'reason' => $in['reason']];
        if ($in['scope'] === 'DIRECTION' && $row['direction'] === 'BOTH') {
            throw DomainError::validation(['direction' => 'REQUIRED']);
        }
        if ($in['scope'] === 'THRESHOLD') {
            foreach (['above', 'below'] as $k) {
                $row['block_'.$k] = ($in[$k] ?? null) === null || $in[$k] === '' ? null : Money::parse(is_array($in[$k]) ? $in[$k] : ['amount' => (string) $in[$k], 'currency' => $currency], $currency, $k)->amount;
            }
            if ($row['block_above'] === null && $row['block_below'] === null) {
                throw DomainError::validation(['above' => 'REQUIRED']);
            }
            if ($row['block_above'] !== null && $row['block_below'] !== null && ! Money::db($row['block_below'])->lt(Money::db($row['block_above']))) {
                throw DomainError::validation(['below' => 'ABOVE_MAX']);
            }
        }
        if (($in['minutes'] ?? null) !== null) {
            $row['auto_expires_at'] = now()->addMinutes((int) $in['minutes'])->toIso8601String();
        }

        return $row;
    }

    public function releaseBrake(Request $request, Emergency $emergency, int $id): JsonResponse
    {
        $in = In::take($request, ['reason' => 'required|string|min:5|max:500']);
        if (T::find('emergency_controls', $id)->activated_by_realm === 'SAAS') {
            throw DomainError::because('FORBIDDEN', 'Lala Pay stopped this. Only Lala Pay can release it.');
        }
        $emergency->release($id, $in['reason']);

        return $this->emergencies();
    }

    public function stopWithdrawals(Request $request, Emergency $emergency): JsonResponse
    {
        return response()->json(['data' => $emergency->stopWithdrawals(In::take($request, ['reason' => 'required|string|min:5|max:500'])['reason'])]);
    }

    // ----- Telegram and default notifications ----------------------------------------------------------------------

    public function telegram(): JsonResponse
    {
        $s = Settings::row();
        $rows = T::q('agent_telegram_connections as t')->join('agents as a', 'a.id', '=', 't.agent_id')->whereNull('t.disconnected_at')->orderBy('a.display_name')->get(['t.*', 'a.display_name', 'a.public_ref']);
        $log = T::q('notification_deliveries')->where('channel', 'TELEGRAM')->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => ['bot' => $s->telegram_bot_username, 'connections' => $rows->map(static fn (object $c): array => ['id' => (int) $c->id, 'agent' => ['ref' => $c->public_ref, 'name' => $c->display_name], 'primary' => $c->is_primary, 'account' => '•••'.substr((string) $c->telegram_numeric_id, -3), 'since' => Ref::iso($c->linked_at)]),
            'log' => $log->map(static fn (object $l): array => ['type' => $l->notification_type, 'agent_id' => $l->agent_id, 'status' => $l->status, 'at' => Ref::iso($l->created_at)]), 'defaults' => $this->defaults()]]);
    }

    public function saveBot(Request $request, Telegram $telegram): JsonResponse
    {
        $telegram->configure(In::take($request, ['token' => 'required|string|max:200'])['token']);

        return $this->telegram();
    }

    public function dropTelegram(int $id): JsonResponse
    {
        T::q('agent_telegram_connections')->where('id', $id)->whereNull('disconnected_at')->update(['disconnected_at' => DB::raw('now()'), 'is_primary' => false]) === 1 || throw DomainError::notFound();
        Trail::audit('telegram.disconnected', 'agent_telegram_connections', $id);

        return $this->telegram();
    }

    public function saveDefault(Request $request): JsonResponse
    {
        $in = In::take($request, ['type' => 'required|string|max:60', 'channel' => 'required|string|max:20', 'on' => 'required|boolean']);
        Preferences::set('TENANT_DEFAULT', 0, $in['type'], $in['channel'], (bool) $in['on']);
        Trail::audit('settings.notifications_changed', 'notification_preferences', null, null, $in);

        return response()->json(['data' => $this->defaults()]);
    }

    /** @return list<array<string, mixed>> */
    private function defaults(): array
    {
        return Preferences::list('AGENT', 0);
    }

    /** @return list<array{code: string, label: string, requires_related: bool}> */
    private static function reasons(mixed $v): array
    {
        $out = [];
        foreach (is_array($v) ? array_values($v) : [] as $i => $r) {
            $code = (string) ($r['code'] ?? '');
            $label = trim((string) ($r['label'] ?? ''));
            if (preg_match('/^[A-Z][A-Z0-9_]{2,40}$/', $code) !== 1 || $label === '' || mb_strlen($label) > 120 || isset($out[$code])) {
                throw DomainError::validation(["manual_deposit_reasons.$i" => 'INVALID']);
            }
            $out[$code] = ['code' => $code, 'label' => $label, 'requires_related' => $code === 'LATE_PAYMENT' || (bool) ($r['requires_related'] ?? false)];
        }
        if (! isset($out['LATE_PAYMENT']) || count($out) > 20) {
            throw DomainError::validation(['manual_deposit_reasons' => 'LATE_PAYMENT_REQUIRED']);
        }

        return array_values($out);
    }
}
