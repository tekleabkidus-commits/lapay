<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Modules\Fraud\Rules;
use Illuminate\Support\Facades\DB;

/** Platform-wide starting data. Safe to run at every deployment: it adds what is missing and never undoes a change made on screen. */
final class Catalog
{
    /** key => [default on, agent needs a personal grant, class] */
    public const FEATURES = [
        'manual_deposits' => [false, true, 'CAPABILITY_GATED'],
        'deposit_proof_upload' => [true, false, 'OPTIONAL'],
        'outbound_webhooks' => [true, false, 'OPTIONAL'],
        'telegram_notifications' => [true, false, 'OPTIONAL'],
        'psp_callback_deposits' => [false, false, 'CAPABILITY_GATED'],
        'withdrawal_payout_proof_required' => [false, false, 'OPTIONAL'],
        'player_withdrawal_cancel' => [true, false, 'OPTIONAL'],
        'agent_topup_requests' => [false, true, 'OPTIONAL'],
        'agent_cashout_requests' => [false, true, 'OPTIONAL'],
        'tenant_reconciliation_feed' => [true, false, 'OPTIONAL'],
    ];

    public static function install(): void
    {
        DB::transaction(static function (): void {
            DB::select("SELECT pg_advisory_xact_lock(hashtext('lalapay-catalog'))");
            DB::insert("INSERT INTO currencies (code, minor_units, enabled, display_name) VALUES ('ETB', 2, TRUE, 'Ethiopian Birr'), ('USD', 2, FALSE, 'US Dollar'), ('KES', 2, FALSE, 'Kenyan Shilling') ON CONFLICT (code) DO NOTHING");
            foreach (require database_path('data/methods.php') as $i => [$code, $name, $regex, $hint]) {
                DB::insert('INSERT INTO payment_methods_catalog (code, display_name, validation_regex, instructions, sort_order) VALUES (?,?,?,?,?) ON CONFLICT (code) DO NOTHING', [$code, $name, $regex, $hint, $i + 1]);
            }
            foreach (self::FEATURES as $key => [$on, $grant, $class]) {
                DB::insert('INSERT INTO feature_catalog (key, feature_class, saas_default, agent_allowance, owner_doc) VALUES (?,?,?,?,?) ON CONFLICT (key) DO NOTHING', [$key, $class, $on ? 't' : 'f', $grant ? 't' : 'f', 'domains/27']);
            }
            self::permissions();
            self::providers();
            foreach (array_keys(Rules::ALL) as $key) {
                DB::insert('INSERT INTO fraud_rules (tenant_id, rule_key, config, severity_default) VALUES (NULL,?,?,?) ON CONFLICT ON CONSTRAINT ux_fraud_rule DO NOTHING',
                    [$key, json_encode(Rules::ALL[$key]['config']), Rules::ALL[$key]['severity']]);
            }
        });
    }

    private static function permissions(): void
    {
        $data = require database_path('data/permissions.php');
        $perm = static function (string $key, string $category, bool $dangerous, bool $saas): int {
            return (int) DB::selectOne('INSERT INTO permissions (key, category, dangerous, saas_only) VALUES (?,?,?,?) ON CONFLICT (key) DO UPDATE SET category = excluded.category, dangerous = excluded.dangerous, updated_at = now() RETURNING id',
                [$key, $category, $dangerous ? 't' : 'f', $saas ? 't' : 'f'])->id;
        };
        $role = static function (string $name): array {
            $new = DB::selectOne('INSERT INTO roles (tenant_id, name, is_template) VALUES (NULL, ?, TRUE) ON CONFLICT ON CONSTRAINT ux_roles_tenant_name DO NOTHING RETURNING id', [$name]);

            return [(int) ($new->id ?? DB::table('roles')->whereNull('tenant_id')->where('name', $name)->value('id')), $new !== null];
        };
        $roles = [];
        foreach ($data['roles'] + $data['saas_roles'] as $code => $name) {
            $roles[$code] = $role($name);
        }
        $known = DB::table('permissions')->pluck('id', 'key')->all();
        $give = static function (int $permissionId, bool $isNew, array $codes) use ($roles): void {
            foreach ($codes as $code) {
                // A new permission reaches the ready-made roles; an existing one keeps whatever was changed on screen.
                if ($isNew || $roles[$code][1]) {
                    DB::insert('INSERT INTO role_permissions (role_id, permission_id) VALUES (?,?) ON CONFLICT (role_id, permission_id) DO NOTHING', [$roles[$code][0], $permissionId]);
                }
            }
        };
        foreach ($data['tenant'] as [$category, $dangerous, $keys, $codes]) {
            foreach ($keys as $key) {
                $id = $perm($key, $category, $dangerous, false);
                if (! isset($known[$key])) {
                    DB::insert('INSERT INTO platform_grant_boundaries (permission_id) VALUES (?) ON CONFLICT (permission_id) DO NOTHING', [$id]);
                }
                $give($id, ! isset($known[$key]), $codes);
            }
        }
        foreach ($data['saas'] as [$dangerous, $key, $codes]) {
            $give($perm($key, 'platform', $dangerous, true), ! isset($known[$key]), $codes);
        }
    }

    private static function providers(): void
    {
        DB::insert("INSERT INTO provider_definitions (code, display_name, integration_pattern) VALUES ('FAKE', 'Simulated betting wallet', 'ADAPTER') ON CONFLICT (code) DO NOTHING");
        DB::insert("INSERT INTO provider_adapter_versions (provider_id, semver, changelog, certified, certified_at, certification_evidence_ref)
            SELECT id, '1.0.0', 'Built-in simulator', TRUE, now(), 'tests/Feature' FROM provider_definitions WHERE code = 'FAKE' ON CONFLICT (provider_id, semver) DO NOTHING");
        DB::insert("INSERT INTO provider_definitions (code, display_name, integration_pattern) VALUES ('STANDARD', 'Standard connection', 'PSP_CALLBACK') ON CONFLICT (code) DO NOTHING");
        DB::insert("INSERT INTO provider_adapter_versions (provider_id, semver, changelog, certified, certified_at, certification_evidence_ref)
            SELECT id, '1.0.0', 'The betting site changes the balance; we send signed results', TRUE, now(), 'tests/Feature/StandardTest.php' FROM provider_definitions WHERE code = 'STANDARD' ON CONFLICT (provider_id, semver) DO NOTHING");
        // Known, but closed: it stays unusable until its documents arrive and it passes certification.
        DB::insert("INSERT INTO provider_definitions (code, display_name, integration_pattern, active) VALUES ('PAYDROM', 'Paydrom (not certified)', 'PSP_CALLBACK', FALSE) ON CONFLICT (code) DO NOTHING");
    }
}
