<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Outbox;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Withdrawals\Reasons;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Opens a new betting company with everything it needs to be configured. It starts as PENDING. */
final class Provisioner
{
    /** @param array{name: string, slug: string, currency: string, timezone: string, is_demo?: bool} $in */
    public function create(array $in): object
    {
        if (! in_array($in['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw DomainError::validation(['timezone' => 'UNKNOWN']);
        }
        if (! DB::table('currencies')->where('code', $in['currency'])->where('enabled', true)->where('minor_units', 2)->exists()) {
            throw DomainError::validation(['currency' => 'NOT_SUPPORTED']);
        }
        if (DB::table('tenants')->where('slug', $in['slug'])->exists()) {
            throw DomainError::validation(['slug' => 'TAKEN']);
        }

        return Tx::run(function () use ($in): object {
            $id = (int) DB::table('tenants')->insertGetId(['public_ref' => 'TN-'.strtoupper((string) Str::ulid()), 'name' => $in['name'], 'slug' => $in['slug'], 'status' => 'PENDING',
                'operating_currency' => $in['currency'], 'timezone' => $in['timezone'], 'is_demo' => $in['is_demo'] ?? false]);
            Ctx::as($id, function () use ($id, $in): void {
                $this->seed();
                Trail::audit('tenant.created', 'tenants', $id, null, $in);
            }, Ctx::actor());

            return DB::table('tenants')->where('id', $id)->first();
        });
    }

    /** Fills in what is missing; never overwrites. */
    public function seed(): void
    {
        $t = Ctx::tenant();
        $tenant = Settings::tenant();
        DB::insert('INSERT INTO tenant_settings (tenant_id, deposit_expiry_seconds, agent_action_sla_seconds, presence_idle_seconds, presence_away_seconds) VALUES (?, 1200, 300, 120, 300) ON CONFLICT (tenant_id) DO NOTHING', [$t]);
        DB::insert('INSERT INTO tenant_branding (tenant_id, brand_name, languages) VALUES (?, ?, \'["en"]\') ON CONFLICT (tenant_id) DO NOTHING', [$t, $tenant->name]);
        foreach (['tenant_presence_policies', 'tenant_routing_policies', 'tenant_ranking_policies'] as $table) {
            DB::insert("INSERT INTO $table (tenant_id) VALUES (?) ON CONFLICT (tenant_id) DO NOTHING", [$t]);
        }
        DB::insert('INSERT INTO tenant_iframe_configurations (tenant_id, session_ttl_seconds) VALUES (?, ?) ON CONFLICT (tenant_id) DO NOTHING', [$t, (int) config('lalapay.checkout_ttl_seconds')]);
        $order = 0;
        foreach (Reasons::PROTECTED as [$code, $label, $category, $action]) {
            DB::insert("INSERT INTO tenant_withdrawal_reasons (tenant_id, code, display_label, category, action, performance_impact, protected_by_saas, sort_order) VALUES (?,?,?,?,?,'NONE',TRUE,?) ON CONFLICT ON CONSTRAINT ux_withdrawal_reason_code DO NOTHING",
                [$t, $code, $label, $category, $action, ++$order]);
        }
        foreach (Reasons::TEMPLATES as [$code, $label, $category, $action, $impact]) {
            DB::insert('INSERT INTO tenant_withdrawal_reasons (tenant_id, code, display_label, category, action, performance_impact, sort_order) VALUES (?,?,?,?,?,?,?) ON CONFLICT ON CONSTRAINT ux_withdrawal_reason_code DO NOTHING',
                [$t, $code, $label, $category, $action, $impact, ++$order]);
        }
        DB::insert('INSERT INTO tenant_payment_methods (tenant_id, catalog_id, sort_order) SELECT ?, id, sort_order FROM payment_methods_catalog WHERE active ON CONFLICT (tenant_id, catalog_id) DO NOTHING', [$t]);
        DB::insert("INSERT INTO platform_feature_boundaries (tenant_id, key) SELECT ?, key FROM feature_catalog WHERE key <> 'psp_callback_deposits' ON CONFLICT DO NOTHING", [$t]);
    }

    /**
     * What is still open before the company can start.
     *
     * @return list<array{key: string, done: bool, required: bool}>
     */
    public function checklist(): array
    {
        $t = Settings::tenant();
        $has = static fn (string $table): bool => T::q($table)->exists();

        return [
            ['key' => 'limits', 'done' => $t->limits_confirmed_at !== null, 'required' => true],
            ['key' => 'owner_account', 'done' => $has('tenant_users'), 'required' => true],
            ['key' => 'integration', 'done' => T::q('tenant_provider_integrations')->whereIn('status', ['ENABLED', 'CERTIFIED'])->exists(), 'required' => true],
            ['key' => 'api_key', 'done' => T::q('api_credentials')->where('status', 'ACTIVE')->exists(), 'required' => true],
            ['key' => 'website_address', 'done' => $has('iframe_allowed_origins'), 'required' => true],
            ['key' => 'second_approver', 'done' => T::q('tenant_users')->where('status', 'ACTIVE')->count() >= 2, 'required' => false],
            ['key' => 'agents', 'done' => T::q('agents')->where('status', 'ACTIVE')->exists(), 'required' => false],
        ];
    }

    public function setStatus(string $to, string $reason): object
    {
        $moves = ['PENDING' => ['ACTIVE'], 'ACTIVE' => ['SUSPENDED', 'OFFBOARDING'], 'SUSPENDED' => ['ACTIVE', 'OFFBOARDING'], 'OFFBOARDING' => ['TERMINATED'], 'TERMINATED' => []];

        return Tx::run(function () use ($to, $reason, $moves): object {
            $t = DB::table('tenants')->where('id', Ctx::tenant())->lockForUpdate()->first();
            if (! in_array($to, $moves[$t->status], true)) {
                throw DomainError::because('INVALID_STATE_TRANSITION', null, ['status' => $t->status]);
            }
            if ($to === 'ACTIVE' && $t->status === 'PENDING') {
                $open = array_column(array_filter($this->checklist(), static fn (array $c): bool => $c['required'] && ! $c['done']), 'key');
                if ($open !== []) {
                    throw $open === ['limits'] ? new DomainError('LIMITS_NOT_CONFIRMED') : DomainError::validation(array_fill_keys($open, 'MISSING'));
                }
            }
            if ($to === 'TERMINATED' && ($left = $this->unfinished()) !== []) {
                throw DomainError::because('INVALID_STATE_TRANSITION', 'Some work or money is still open.', ['open' => $left]);
            }
            DB::table('tenants')->where('id', $t->id)->update(['status' => $to, 'updated_at' => DB::raw('now()')]);
            Trail::audit('tenant.status_changed', 'tenants', (int) $t->id, ['status' => $t->status], ['status' => $to], $reason);
            Outbox::emit('tenant.status_changed', 'TENANT', (int) $t->id, ['to' => $to]);

            return Settings::tenant();
        });
    }

    /** @return array<string, int> */
    public function unfinished(): array
    {
        $r = (array) DB::selectOne("SELECT
            (SELECT count(*) FROM deposit_requests WHERE tenant_id = t.id AND finalized_at IS NULL) AS deposits,
            (SELECT count(*) FROM withdrawal_requests WHERE tenant_id = t.id AND finalized_at IS NULL) AS withdrawals,
            (SELECT count(*) FROM manual_deposits WHERE tenant_id = t.id AND finalized_at IS NULL AND status <> 'DRAFT') AS manual_deposits,
            (SELECT count(*) FROM pending_reversals WHERE tenant_id = t.id AND status = 'OUTSTANDING') AS debts,
            (SELECT count(*) FROM agent_float_accounts WHERE tenant_id = t.id AND ledger_balance <> 0) AS agent_balances
            FROM tenants t WHERE t.id = ?", [Ctx::tenant()]);

        return array_filter(array_map(intval(...), $r));
    }
}
