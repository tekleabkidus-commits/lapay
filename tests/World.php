<?php

declare(strict_types=1);

namespace Tests;

use App\Kernel\Money\Money;
use App\Kernel\Security\SecretStore;
use App\Kernel\Security\Vault;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Approvals\Approvals;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Deposits\Deposits;
use App\Modules\FloatLedger\FloatLedger;
use App\Modules\Presence\Presence;
use App\Modules\Providers\Fake\FakeProviderAdapter;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Provisioner;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** One betting company with staff, agents and a simulated wallet. */
final class World
{
    public int $tenant;

    public string $slug;

    public int $integration;

    public object $credential;

    /** @var array<string, int> role code => user id */
    public array $staff = [];

    public string $playerId = 'PLAYER-1';

    public static function make(): self
    {
        $w = new self;
        $w->slug = 'co-'.strtolower(Str::random(12));
        $t = app(Provisioner::class)->create(['name' => 'Test Bet', 'slug' => $w->slug, 'currency' => 'ETB', 'timezone' => 'Africa/Addis_Ababa']);
        $w->tenant = (int) $t->id;
        DB::table('tenants')->where('id', $w->tenant)->update(['status' => 'ACTIVE', 'limits_confirmed_at' => now()]);
        $w->enter();
        $version = DB::table('provider_adapter_versions as v')->join('provider_definitions as p', 'p.id', '=', 'v.provider_id')->where('p.code', 'FAKE')->first(['v.id', 'v.provider_id']);
        $w->integration = T::insert('tenant_provider_integrations', ['provider_id' => $version->provider_id, 'adapter_version_id' => $version->id, 'environment' => 'SANDBOX', 'status' => 'ENABLED']);
        $w->capabilities([]);
        $cred = T::insert('api_credentials', ['integration_id' => $w->integration, 'credential_type' => 'HMAC_KEY', 'key_ref' => app(SecretStore::class)->put('api', 'test-secret-'.$w->slug), 'public_key_id' => 'lpk_'.strtolower(Str::random(20))]);
        $w->credential = T::find('api_credentials', $cred);
        FakeProviderAdapter::wallet($w->integration, $w->playerId, 'Abebe Kebede', '100000.00');
        foreach (['Tenant Owner' => 'OWN', 'Finance Manager' => 'FIN', 'Risk/Fraud Manager' => 'RSK', 'Read Only' => 'RO', 'Agent Manager' => 'AGM', 'Tenant Admin' => 'ADM'] as $role => $code) {
            $w->staff[$code] = $w->user($role);
        }

        return $w;
    }

    public function user(string $role): int
    {
        $id = T::insert('tenant_users', ['email' => strtolower(Str::random(10)).'@example.test', 'display_name' => $role, 'password_hash' => Hash::make('correct horse battery'), 'mfa_enrolled' => 't']);
        DB::table('user_roles')->insert(['user_realm' => 'TENANT', 'user_id' => $id, 'role_id' => DB::table('roles')->whereNull('tenant_id')->where('name', $role)->value('id'), 'granted_by' => $id]);

        return $id;
    }

    /** @param array<string, mixed> $over */
    public function capabilities(array $over): void
    {
        $row = $over + ['integration_id' => $this->integration, 'withdrawal_mode' => 'RESERVE_CONFIRM_RELEASE', 'status_lookup_visibility' => 'ACCEPTED_AND_COMPLETED', 'callback_ack_semantics' => 'RECEIVED_ONLY',
            'native_idempotency' => 'NATIVE', 'hold_lifetime_seconds' => 86400, 'numeric_representation' => 'decimal_string', 'supports_status_lookup' => 't', 'supports_player_lookup' => 't',
            'emits_credit_reversal_events' => 't', 'emits_hold_revocation_events' => 't', 'reversal_reference_model' => 'OUR_REFERENCE', 'currency_list' => '["ETB"]'];
        DB::connection('pgsql_owner')->table('provider_capabilities')->updateOrInsert(['integration_id' => $this->integration], $row);
    }

    public function enter(): self
    {
        Ctx::get()->begin($this->tenant, Actor::system());

        return $this;
    }

    /** Act as one staff member with a fresh two-factor code. */
    public function as(string $role): self
    {
        return $this->asUser($this->staff[$role]);
    }

    public function asUser(int $id): self
    {
        $session = (int) DB::table('user_sessions')->insertGetId(['user_realm' => 'TENANT', 'user_id' => $id, 'tenant_id' => $this->tenant, 'session_ref' => Str::random(64), 'step_up_at' => DB::raw('now()'), 'mfa_passed_at' => DB::raw('now()')]);
        Ctx::get()->begin($this->tenant, new Actor('TENANT', $id, $session));

        return $this;
    }

    public function asAgent(int $id): self
    {
        Ctx::get()->begin($this->tenant, new Actor('AGENT', $id));

        return $this;
    }

    /** An agent who is online, with a Telebirr account and some balance. */
    public function agent(string $balance = '10000.00', bool $online = true): int
    {
        $before = Ctx::actor();
        $this->enter();
        $id = T::insert('agents', ['public_ref' => 'AG-'.strtoupper((string) Str::ulid()), 'display_name' => 'Agent '.Str::random(4), 'status' => 'ACTIVE']);
        T::put('agent_hierarchy_current', ['agent_id' => $id]);
        T::put('agent_credentials', ['agent_id' => $id, 'login_identifier' => 'a'.$id, 'email' => "a$id@example.test", 'password_hash' => Hash::make('correct horse battery'), 'mfa_enrolled' => 't']);
        $method = Methods::byCode('TELEBIRR');
        $acc = T::insert('agent_payment_accounts', ['agent_id' => $id, 'payment_method_id' => $method->id]);
        $number = '0911'.str_pad((string) ($id % 1000000), 6, '0', STR_PAD_LEFT);
        $v = T::insert('agent_payment_account_versions', ['account_id' => $acc, 'version_no' => 1, 'account_holder' => 'Agent Holder', 'account_number_masked' => Vault::mask($number), 'pii_vault_id' => app(Vault::class)->put('AGENT_ACCOUNT', $number)]);
        T::q('agent_payment_accounts')->where('id', $acc)->update(['status' => 'ACTIVE', 'current_version_id' => $v]);
        if ($balance !== '0.00') {
            DB::transaction(function () use ($id, $balance): void {
                $ledger = app(FloatLedger::class);
                $ledger->append($ledger->lock($id), 'ADMIN_TOPUP', Money::db($balance), ['operation_reference' => 'seed:'.$id], new Actor('TENANT', $this->staff['FIN']));
            });
        }
        if ($online) {
            $this->online($id);
        }
        Ctx::get()->begin($this->tenant, $before);

        return $id;
    }

    /** Switch a feature on for the company, and for one agent if it is allowed one by one. */
    public function feature(string $key, ?int $agentId = null): void
    {
        DB::table('tenant_features')->updateOrInsert(['tenant_id' => $this->tenant, 'key' => $key], ['enabled' => 't', 'updated_by' => $this->staff['OWN']]);
        if ($agentId !== null) {
            DB::table('agent_feature_allowances')->updateOrInsert(['tenant_id' => $this->tenant, 'agent_id' => $agentId, 'key' => $key], ['enabled' => 't', 'granted_by' => $this->staff['OWN']]);
        }
    }

    public function online(int $agentId): void
    {
        app(Presence::class)->beat($agentId, 'device', true, true);
    }

    public function session(string $direction = 'DEPOSIT', ?string $playerId = null): object
    {
        return app(CheckoutSessions::class)->create($this->credential, ['direction' => $direction, 'player_id' => $playerId ?? $this->playerId, 'player_name' => null,
            'amount_policy' => ['type' => 'RANGE', 'min' => '1.00', 'max' => '1000000.00'], 'currency' => 'ETB', 'allowed_methods' => null, 'return_context' => null, 'payout_destination' => null, 'locale' => null])['session'];
    }

    public function deposit(string $amount = '1000.00', ?string $playerId = null): object
    {
        return app(Deposits::class)->create($this->session('DEPOSIT', $playerId), Money::parse($amount, 'ETB'), Methods::byCode('TELEBIRR'));
    }

    public function paid(string $amount = '1000.00', ?string $ref = null): object
    {
        $d = $this->deposit($amount);

        return app(Deposits::class)->submitPayment(T::find('checkout_sessions', (int) $d->checkout_session_id), $ref ?? 'TX'.strtoupper(Str::random(10)), null);
    }

    public function withdrawal(string $amount = '500.00'): object
    {
        $w = app(Withdrawals::class)->create($this->session('WITHDRAWAL'), Money::parse($amount, 'ETB'), Methods::byCode('TELEBIRR'), ['number' => '0912345678', 'holder' => 'Abebe Kebede', 'source' => 'PLAYER_ENTERED']);

        return T::find('withdrawal_requests', (int) $w->id);
    }

    public function processing(string $amount = '500.00'): object
    {
        $w = $this->withdrawal($amount);

        return app(Withdrawals::class)->startProcessing($this->assignee($w), $w->reference, (int) $w->assignment_version);
    }

    public function assignee(object $w): int
    {
        return (int) T::q('withdrawal_assignments')->where('withdrawal_id', $w->id)->whereNull('revoked_at')->value('agent_id');
    }

    /** First person asks, second person approves. */
    public function twoPeople(object $approval, string $second = 'OWN'): void
    {
        $this->as($second);
        app(Approvals::class)->approve((int) $approval->id);
    }

    /** @return array{balance: string, reserved: string, locked: string, available: string} */
    public function money(int $agentId): array
    {
        $s = app(FloatLedger::class)->summary($agentId);

        return ['balance' => $s['ledger_balance']->amount, 'reserved' => $s['reserved']->amount, 'locked' => $s['locked']->amount, 'available' => $s['available']->amount];
    }

    public function wallet(): object
    {
        return DB::table('sim_wallets')->where(['integration_id' => $this->integration, 'player_id' => $this->playerId])->first();
    }

    public function status(object $row): string
    {
        $table = match (substr($row->reference, 0, 2)) {
            'DP' => 'deposit_requests', 'WD' => 'withdrawal_requests', 'MD' => 'manual_deposits', default => 'float_funding_requests'
        };

        return (string) T::q($table)->where('id', $row->id)->value('status');
    }

    public function dueNow(object $row): void
    {
        T::q('provider_operations')->where('transaction_ref', $row->reference)->update(['next_attempt_at' => DB::raw("now() - interval '1 second'")]);
    }

    /** @param array<string, mixed> $values */
    public function settings(array $values): void
    {
        T::q('tenant_settings')->update($values);
    }

    /** Pretend time passed. The database refuses such changes from the application, so the owner login does it with the guards off. */
    public function warp(string $sql): void
    {
        DB::connection('pgsql_owner')->transaction(static function ($db) use ($sql): void {
            $db->statement("SET LOCAL session_replication_role = 'replica'");
            $db->statement($sql);
        });
    }

    /** Nothing about this company's money may ever disagree with itself. */
    public function assertSound(): void
    {
        $bad = DB::selectOne("SELECT count(*) AS n FROM agent_float_accounts a WHERE a.tenant_id = ? AND (a.ledger_balance <> (SELECT coalesce(sum(amount), 0) FROM agent_float_ledger_entries WHERE float_account_id = a.id)
              OR a.last_sequence <> (SELECT coalesce(max(sequence), 0) FROM agent_float_ledger_entries WHERE float_account_id = a.id)
              OR a.ledger_balance < (SELECT coalesce(sum(amount), 0) FROM routing_exposures WHERE float_account_id = a.id AND status = 'ACTIVE') + (SELECT coalesce(sum(amount), 0) FROM float_holds WHERE float_account_id = a.id AND status = 'ACTIVE'))", [$this->tenant])->n;
        expect($bad)->toBe(0);
        // Player and agent sides agree: what agents lost on deposits is what players gained.
        $done = DB::selectOne("SELECT (SELECT coalesce(sum(CASE operation WHEN 'creditPlayer' THEN amount WHEN 'confirmWithdrawal' THEN -amount END), 0) FROM sim_wallet_operations WHERE integration_id = ? AND result = 'DONE') AS wallet,
              (SELECT coalesce(-sum(amount), 0) FROM agent_float_ledger_entries WHERE tenant_id = ? AND entry_type IN ('DEPOSIT_DEBIT','MANUAL_DEPOSIT_DEBIT','WITHDRAWAL_CREDIT')) AS ledger", [$this->integration, $this->tenant]);
        expect($done->wallet)->toBe($done->ledger);
        expect(DB::selectOne("SELECT count(*) AS n FROM withdrawal_requests w WHERE tenant_id = ? AND (status IN ('CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT')) <> (1 = (SELECT count(*) FROM agent_float_ledger_entries l WHERE l.transaction_reference = w.reference))", [$this->tenant])->n)->toBe(0);
        expect(DB::selectOne("SELECT count(*) AS n FROM deposit_requests d WHERE tenant_id = ? AND (status = 'CONFIRMED') <> (1 = (SELECT count(*) FROM agent_float_ledger_entries l WHERE l.transaction_reference = d.reference))", [$this->tenant])->n)->toBe(0);
    }
}
