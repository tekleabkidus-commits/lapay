<?php

declare(strict_types=1);

namespace App\Modules\Demo;

use App\Http\Site\Pages;
use App\Kernel\Errors\DomainError;
use App\Kernel\Money\Money;
use App\Kernel\Security\SecretStore;
use App\Kernel\Security\Totp;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Accounts;
use App\Modules\Agents\AgentAdmin;
use App\Modules\Agents\Lifecycle;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Checkout\Credentials;
use App\Modules\Deposits\Deposits;
use App\Modules\FloatLedger\LedgerCommands;
use App\Modules\Funding\FundingRequests;
use App\Modules\Identity\Realm;
use App\Modules\Identity\Sessions;
use App\Modules\ManualDeposits\ManualDeposits;
use App\Modules\Presence\Presence;
use App\Modules\Providers\Fake\FakeProviderAdapter;
use App\Modules\Providers\Setup;
use App\Modules\Providers\Standard\TestSite;
use App\Modules\Sandbox\Sandbox;
use App\Modules\Tenancy\Methods;
use App\Modules\Tenancy\Provisioner;
use App\Modules\Tenancy\Settings;
use App\Modules\Withdrawals\Reasons;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Three pretend betting companies with people, agents and payments, so that everything can be tried without real money.
 * All payments here were made through the same program parts as real ones; nothing is written into the books by hand.
 */
final class DemoWorld
{
    public const PLAYERS = ['demo-abebe' => 'Abebe Kebede', 'demo-meron' => 'Meron Tadesse', 'demo-yonas' => 'Yonas Alemu'];

    /** slug => [name, colour, ready] */
    private const COMPANIES = ['habesha' => ['Habesha Bet', '#0f5c4d', true], 'addis' => ['Addis Play', '#7a3b12', false], 'testsport' => ['Test Sport', '#27408b', true]];

    private const STAFF = [['Sara Bekele', 'owner', 'Tenant Owner'], ['Daniel Worku', 'finance', 'Finance Manager'], ['Hirut Assefa', 'agents', 'Agent Manager'], ['Binyam Girma', 'risk', 'Risk/Fraud Manager'], ['Liya Desta', 'support', 'Support']];

    private const AGENTS = [['Dawit Haile', 'dawit', '250000.00', ['TELEBIRR' => '0911223344', 'CBE' => '1000123456789']], ['Hana Mulugeta', 'hana', '180000.00', ['TELEBIRR' => '0922334455', 'MPESA' => '0711223344']], ['Selam Tesfaye', 'selam', '90000.00', ['CBE' => '1000987654321']]];

    private const ADMIN = 'owner1@lalapay.invalid';

    private ?string $hash = null;

    /** @return array{?string, ?string} the owner's own sign-in name and password for the first administrator, only in a demo */
    public static function ownAdmin(): array
    {
        $own = config('lalapay.demo') ? array_map(static fn (mixed $v): string => trim((string) $v), (array) config('lalapay.demo_admin')) : [];

        return ($own['login'] ?? '') === '' || ($own['password'] ?? '') === '' ? [null, null] : [mb_strtolower($own['login']), $own['password']];
    }

    public static function password(): string
    {
        $h = hash_hmac('sha256', 'demo-password', (string) config('app.key'));

        return 'Demo-'.substr($h, 0, 5).'-'.substr($h, 5, 5).'-'.substr($h, 10, 5);
    }

    /** Adds what is missing. Running it again changes nothing that exists. */
    public function build(callable $say): void
    {
        if (DB::table('tenants')->where('is_demo', false)->exists()) {
            throw new \RuntimeException('This database has a company that is not a test company. Demo data is not added here.');
        }
        Ctx::as(null, function () use ($say): void {
            [$login, $password] = self::ownAdmin();
            if ($login !== null && ! DB::table('saas_users')->where('email', $login)->exists()) {
                DB::table('saas_users')->where('email', self::ADMIN)->update(['email' => $login]);
            }
            $first = $this->person('SAAS', 'Lala Pay Owner One', $login ?? self::ADMIN, 'Platform Owner');
            if ($password !== null && ! Hash::check($password, (string) DB::table('saas_users')->where('id', $first)->value('password_hash'))) {
                DB::table('saas_users')->where('id', $first)->update(['password_hash' => Hash::make($password), 'failed_login_count' => 0, 'locked_until' => null]);
            }
            $this->person('SAAS', 'Lala Pay Owner Two', 'owner2@lalapay.invalid', 'Platform Owner');
            $say('Lala Pay people are ready.');
        }, Actor::system());
        // Nobody is watching yet, so no live messages.
        config(['broadcasting.default' => 'null']);
        foreach (self::COMPANIES as $slug => [$name, $colour, $ready]) {
            $old = DB::table('tenants')->where('slug', $slug)->first();
            if ($old !== null) {
                // The switches of the agents are written near the end, so they show whether an earlier run was interrupted.
                if (($ready && $old->limits_confirmed_at === null) || DB::table('agent_feature_allowances')->where('tenant_id', $old->id)->count() < 3 * (count(self::AGENTS) + 1)) {
                    throw new \RuntimeException("$name was only half made, because an earlier run was interrupted. Attach a new, empty database and start again.");
                }
                // The system may have a new address since the last time; the payment window opens only on addresses it knows.
                DB::table('iframe_allowed_origins')->insertOrIgnore(['tenant_id' => $old->id, 'origin' => Pages::origin()]);
                // Demo companies from before the standard connection get it too; the older one stays as it is.
                if (! DB::table('tenant_provider_integrations as i')->join('provider_definitions as p', 'p.id', '=', 'i.provider_id')->where(['i.tenant_id' => $old->id, 'p.code' => 'STANDARD'])->exists()) {
                    Ctx::as((int) $old->id, fn () => $this->connection(), Actor::system());
                }
                $say("$name exists already.");

                continue;
            }
            $id = (int) Ctx::as(null, static fn (): object => app(Provisioner::class)->create(['name' => $name, 'slug' => $slug, 'currency' => 'ETB', 'timezone' => 'Africa/Addis_Ababa', 'is_demo' => true]), Actor::system())->id;
            Ctx::as($id, fn () => $this->company($slug, $colour, $ready), Actor::system());
            $say("$name is ready.");
        }
        // The history is made in one go here; it does not wait for the queue worker.
        $queue = config('queue.default');
        config(['queue.default' => 'sync']);
        try {
            Ctx::as((int) DB::table('tenants')->where('slug', 'habesha')->value('id'), fn () => $this->history($say), Actor::system());
        } finally {
            config(['queue.default' => $queue]);
        }
    }

    /**
     * One more pretend company, with many agents at work, for a load test on a copy made only for that (LALAPAY_LOAD_TEST=true).
     *
     * @return array{slug: string, key: string, secret: string, agents: list<string>, staff: list<string>} what the pretend players and agents of the test need
     */
    public function loadTest(int $agents): array
    {
        if (! config('lalapay.load_test') || ! config('lalapay.demo') || DB::table('tenants')->where('is_demo', false)->exists()) {
            throw new \RuntimeException('Only on a copy made for a load test: LALAPAY_DEMO=true, LALAPAY_LOAD_TEST=true, and no real company in the database.');
        }
        config(['broadcasting.default' => 'null']);
        $slug = 'loadtest';
        $id = (int) (DB::table('tenants')->where('slug', $slug)->value('id') ?? 0);
        if ($id === 0) {
            $id = (int) Ctx::as(null, static fn (): object => app(Provisioner::class)->create(['name' => 'Load Test', 'slug' => $slug, 'currency' => 'ETB', 'timezone' => 'Africa/Addis_Ababa', 'is_demo' => true]), Actor::system())->id;
            Ctx::as($id, fn () => $this->company($slug, '#333333', true), Actor::system());
        }
        $owner = Ctx::as($id, static fn (): int => (int) T::q('tenant_users')->orderBy('id')->value('id'), Actor::system());

        return Ctx::as($id, fn (): array => $this->crowd($slug, $id, $agents), new Actor('TENANT', $owner));
    }

    /** @return array{slug: string, key: string, secret: string, agents: list<string>, staff: list<string>} */
    private function crowd(string $slug, int $id, int $agents): array
    {
        for ($i = T::q('agents')->count(); $i < $agents; $i++) {
            $a = $this->agent($slug, "Load Agent $i", "load$i", null, ['TELEBIRR' => '09'.str_pad((string) (70000000 + $i), 8, '0', STR_PAD_LEFT)]);
            app(LedgerCommands::class)->change('ADMIN_TOPUP', $a, Money::db('9000000.00'), 'load:start:'.$a, 'First balance');
        }
        $key = self::key();
        $cookie = static fn (Realm $r, int $user): string => $r->cookie().'='.app(Sessions::class)->open($r, $user, $id, true, 'load test')[0];
        $who = ['agents' => [], 'staff' => []];
        foreach (T::q('agents')->where('status', 'ACTIVE')->orderByDesc('id')->limit($agents)->pluck('id') as $a) {
            $who['agents'][] = $cookie(Realm::Agent, (int) $a);
        }
        foreach (T::q('tenant_users')->orderBy('id')->limit(3)->pluck('id') as $u) {
            $who['staff'][] = $cookie(Realm::Tenant, (int) $u);
        }

        return ['slug' => $slug, 'key' => (string) $key->public_key_id, 'secret' => app(SecretStore::class)->get($key->key_ref)] + $who;
    }

    private function company(string $slug, string $colour, bool $ready): void
    {
        T::q('tenant_branding')->update(['primary_color' => $colour, 'support_phone' => '+251 900 000 000']);
        $people = array_map(fn (array $s): int => $this->person('TENANT', $s[0], "$s[1]@$slug.invalid", $s[2]), self::STAFF);
        $actor = new Actor('TENANT', $people[0]);
        Ctx::as(Ctx::tenant(), function () use ($slug, $ready): void {
            $this->connection();
            foreach (array_unique([Pages::origin()]) as $o) {
                T::put('iframe_allowed_origins', ['origin' => $o]);
            }
            foreach (self::AGENTS as $i => [$name, $login, $balance, $accounts]) {
                $agent = $this->agent($slug, $name, $login, $i === 2 ? 'dawit' : null, $accounts);
                app(LedgerCommands::class)->change('ADMIN_TOPUP', $agent, Money::db($balance), 'demo:start:'.$agent, 'First balance');
            }
            // Somebody who asked to become an agent and waits.
            $new = app(AgentAdmin::class)->create(['name' => 'Kidus Lemma', 'email' => "kidus@$slug.invalid", 'phone' => '+251933445566', 'login' => 'kidus', 'parent' => null]);
            $this->secure('agent_credentials', (int) T::q('agent_credentials')->where('agent_id', $new->id)->value('id'));
            app(Accounts::class)->add((int) $new->id, 'TELEBIRR', 'Kidus Lemma', '0933445566');
            foreach (['manual_deposits', 'agent_topup_requests', 'agent_cashout_requests'] as $f) {
                DB::table('tenant_features')->updateOrInsert(['tenant_id' => Ctx::tenant(), 'key' => $f], ['enabled' => 't', 'updated_by' => Ctx::actor()->id]);
                foreach (T::q('agents')->pluck('id') as $a) {
                    DB::table('agent_feature_allowances')->updateOrInsert(['tenant_id' => Ctx::tenant(), 'agent_id' => $a, 'key' => $f], ['enabled' => 't', 'granted_by' => Ctx::actor()->id]);
                }
            }
            if ($ready) {
                foreach (['deposit_min', 'deposit_max', 'withdrawal_min', 'withdrawal_max'] as $k) {
                    T::put('tenant_limits', ['limit_key' => $k, 'value' => config("lalapay.limits.$k"), 'updated_by' => Ctx::actor()->id]);
                }
                DB::table('tenants')->where('id', Ctx::tenant())->update(['limits_confirmed_at' => DB::raw('now()')]);
                app(Provisioner::class)->setStatus('ACTIVE', 'Demo company');
            }
        }, $actor);
    }

    /** The standard connection to the built-in betting site, with a key and players who have some balance. */
    private function connection(): void
    {
        $integration = app(Setup::class)->connect('STANDARD', 'SANDBOX')['id'];
        app(Credentials::class)->issue($integration);
        foreach (self::PLAYERS as $id => $name) {
            FakeProviderAdapter::wallet($integration, $id, $name, '50000.00');
        }
    }

    /** The newest connection of a demo company, and its key. */
    public static function integration(): int
    {
        return (int) T::q('tenant_provider_integrations')->orderByDesc('id')->value('id');
    }

    public static function key(): object
    {
        return T::q('api_credentials')->where(['status' => 'ACTIVE', 'integration_id' => self::integration()])->whereNull('overlap_until')->first() ?? throw DomainError::because('SERVICE_UNAVAILABLE');
    }

    /** @param array<string, string> $accounts */
    private function agent(string $slug, string $name, string $login, ?string $parentLogin, array $accounts): int
    {
        $parent = $parentLogin === null ? null : T::q('agents')->where('id', T::q('agent_credentials')->where('login_identifier', $parentLogin)->value('agent_id'))->value('public_ref');
        $a = app(AgentAdmin::class)->create(['name' => $name, 'email' => "$login@$slug.invalid", 'phone' => null, 'login' => $login, 'parent' => $parent]);
        $this->secure('agent_credentials', (int) T::q('agent_credentials')->where('agent_id', $a->id)->value('id'));
        foreach ($accounts as $method => $number) {
            $account = app(Accounts::class)->add((int) $a->id, $method, $name, $number);
            app(Accounts::class)->decide((int) T::q('agent_payment_account_approvals')->where(['account_id' => $account, 'status' => 'PENDING'])->value('id'), true, null);
        }
        app(Lifecycle::class)->change($a->public_ref, 'ACTIVE', 'Checked the papers');

        return (int) $a->id;
    }

    private function person(string $realm, string $name, string $email, string $role): int
    {
        $table = $realm === 'SAAS' ? 'saas_users' : 'tenant_users';
        $have = DB::table($table)->where('email', $email)->value('id');
        if ($have !== null) {
            return (int) $have;
        }
        $row = ['email' => $email, 'display_name' => $name, 'password_hash' => Hash::make(Str::random(40))];
        $id = $realm === 'SAAS' ? (int) DB::table($table)->insertGetId($row) : T::insert($table, $row);
        DB::table('user_roles')->insert(['user_realm' => $realm, 'user_id' => $id, 'role_id' => DB::table('roles')->whereNull('tenant_id')->where('name', $role)->value('id'), 'granted_by' => $id]);
        $this->secure($table, $id);

        return $id;
    }

    private function secure(string $table, int $id): void
    {
        // Everybody has the same demo password, so it is prepared once.
        $this->hash ??= Hash::make(self::password());
        DB::table($table)->where('id', $id)->update(['password_hash' => $this->hash, 'mfa_enrolled' => true, 'mfa_secret_ref' => app(SecretStore::class)->put('mfa', Totp::newSecret())]);
    }

    /** A morning of work: most payments good, some with the usual troubles, and a few things left for a person to decide. */
    private function history(callable $say): void
    {
        if (T::q('deposit_requests')->exists()) {
            return;
        }
        $agents = T::q('agents')->where('status', 'ACTIVE')->orderBy('id')->pluck('id')->map(intval(...))->all();
        foreach ([1500, 500, 2300, 800, 12000, 450, 3200, 1000, 650, 5000, 900, 7500, 1200, 300, 2750, 400] as $i => $amount) {
            $this->deposit($agents[$i % 3], number_format($amount, 2, '.', ''), match ($i) {
                4 => 'less', 7 => 'missing', 11 => 'expired', default => 'good'
            });
        }
        foreach ([2000, 750, 4000, 1100, 9000, 600] as $i => $amount) {
            $this->withdrawal($agents[$i % 2], number_format($amount, 2, '.', ''), $i === 3 ? 'wrong_number' : 'good');
        }
        $as = static fn (int $agent, callable $f): mixed => Ctx::as(Ctx::tenant(), $f, new Actor('AGENT', $agent));
        $as($agents[1], static fn (): object => app(FundingRequests::class)->submit($agents[1], 'TOPUP', Money::db('50000.00'), 'FT26'.strtoupper(Str::random(8)), null));
        $as($agents[0], static fn (): object => app(FundingRequests::class)->submit($agents[0], 'CASHOUT', Money::db('20000.00'), null, null));
        $as($agents[0], static function () use ($agents): void {
            $m = app(ManualDeposits::class);
            $md = $m->draft($agents[0], ['player_id' => 'demo-meron', 'amount' => Money::db('700.00'), 'method' => Methods::byCode('TELEBIRR'), 'external_reference' => 'TB'.strtoupper(Str::random(9)), 'reason_code' => 'OFF_FLOW_CASH', 'related_deposit_ref' => null]);
            $m->submit($agents[0], $md->reference);
        });
        foreach ($agents as $a) {
            app(Presence::class)->forget($a);
        }
        $say('Payments of today are ready.');
    }

    private function deposit(int $agent, string $amount, string $story): void
    {
        $this->onlyOnline($agent);
        $s = $this->session('DEPOSIT', $amount);
        $d = app(Deposits::class);
        $method = Methods::byId((int) T::q('agent_payment_accounts')->where(['agent_id' => $agent, 'status' => 'ACTIVE'])->orderBy('id')->value('payment_method_id'));
        $x = $this->asPlayer($s, static fn (): object => $d->create($s, Money::db($amount), $method));
        $x = T::find('deposit_requests', (int) $x->id);
        if ($x->status !== 'AWAITING_PAYMENT') {
            return;
        }
        if ($story === 'expired') {
            $d->expire((int) $x->id, 'demo: not paid', true);

            return;
        }
        $this->asPlayer($s, static fn (): object => $d->submitPayment($s, 'TB'.strtoupper(Str::random(9)), null));
        Ctx::as(Ctx::tenant(), static fn (): object => $story === 'missing' ? $d->paymentNotFound($x->reference, $agent, 'Nothing arrived') : $d->confirm($x->reference, $story === 'less' ? Money::db('10000.00') : null, $agent), new Actor('AGENT', $agent));
    }

    private function withdrawal(int $agent, string $amount, string $story): void
    {
        $this->onlyOnline($agent);
        $s = $this->session('WITHDRAWAL', $amount);
        $w = app(Withdrawals::class);
        $x = $this->asPlayer($s, static fn (): object => $w->create($s, Money::db($amount), Methods::byCode('TELEBIRR'), ['number' => '0911000111', 'holder' => 'Demo Player', 'source' => 'PLAYER_ENTERED']));
        $x = T::find('withdrawal_requests', (int) $x->id);
        if ($x->status !== 'AGENT_ASSIGNED') {
            return;
        }
        Ctx::as(Ctx::tenant(), static function () use ($w, $x, $agent, $story): void {
            $v = (int) $x->assignment_version;
            $w->startProcessing($agent, $x->reference, $v);
            if ($story === 'wrong_number') {
                $r = Reasons::current('INVALID_ACCOUNT_NUMBER');
                $w->reportIssue($agent, $x->reference, $v, (int) $r->id, (int) $r->version, true);

                return;
            }
            $w->claimPayout($agent, $x->reference, $v, 'TP'.strtoupper(Str::random(9)), null);
        }, new Actor('AGENT', $agent));
    }

    private function onlyOnline(int $agent): void
    {
        foreach (T::q('agents')->pluck('id') as $a) {
            (int) $a === $agent ? app(Presence::class)->beat($agent, 'demo', true, true) : app(Presence::class)->forget((int) $a);
        }
    }

    private function session(string $direction, string $amount): object
    {
        static $n = 0;
        $player = array_keys(self::PLAYERS)[$n++ % 3];
        $order = 'DEMO-'.strtoupper(Str::random(8));
        if ($direction === 'WITHDRAWAL') {
            TestSite::take(self::integration(), $player, Money::db($amount), $order);
        }

        return app(CheckoutSessions::class)->open(self::key(), ['direction' => $direction, 'player_id' => $player, 'player_name' => self::PLAYERS[$player], 'amount_policy' => ['type' => 'FIXED', 'amount' => $amount], 'currency' => trim(Settings::currency()),
            'allowed_methods' => null, 'return_context' => null, 'payout_destination' => null, 'locale' => null], $order)['session'];
    }

    private function asPlayer(object $s, callable $f): mixed
    {
        return Ctx::as(Ctx::tenant(), $f, new Actor('PLAYER', (int) $s->player_ref_id, (int) $s->id));
    }

    /** Now and then a robot plays one payment in "Test Sport", so that its charts and logs look alive. */
    public static function traffic(): void
    {
        $id = config('lalapay.demo') ? DB::table('tenants')->where(['slug' => 'testsport', 'is_demo' => true, 'status' => 'ACTIVE'])->value('id') : null;
        if ($id === null) {
            return;
        }
        Ctx::as((int) $id, static function (): void {
            $sandbox = app(Sandbox::class);
            $on = self::integration();
            $flows = ['deposit_ok', 'deposit_ok', 'deposit_ok', 'withdrawal_ok', 'withdrawal_ok', 'deposit_less', 'deposit_not_found', 'deposit_expired', 'withdrawal_player_cancels'];
            if (isset($sandbox->flows($on)['withdrawal_own_form'])) {
                array_push($flows, 'withdrawal_own_form', 'withdrawal_player_leaves', 'deposit_player_leaves');
            }
            try {
                $sandbox->play($on, $flows[array_rand($flows)]);
            } catch (DomainError) {
                // Somebody stopped payments or changed the company while testing. That is what it is for.
            }
        }, Actor::system());
    }

    /** @return array{admin: list<array<string, string>>, companies: list<array<string, mixed>>} */
    public static function accounts(): array
    {
        $codes = app(SecretStore::class);
        $one = static fn (object $u, string $login): array => ['name' => $u->display_name ?? '', 'login' => $login, 'code' => $u->mfa_secret_ref === null ? '' : Totp::code($codes->get($u->mfa_secret_ref)), 'role' => (string) ($u->role ?? '')];
        $roles = static fn (string $realm): string => "(SELECT string_agg(r.name, ', ') FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_realm = '$realm' AND ur.user_id = u.id)";
        $out = ['admin' => DB::table('saas_users as u')->where(static fn ($q) => $q->where('u.email', 'like', '%.invalid')->orWhere('u.email', self::ownAdmin()[0]))->where('u.status', 'ACTIVE')->orderBy('u.id')->selectRaw('u.*, '.$roles('SAAS').' AS role')->get()->map(static fn (object $u): array => $one($u, $u->email))->all(), 'companies' => []];
        foreach (DB::table('tenants')->where('is_demo', true)->whereIn('slug', array_keys(self::COMPANIES))->orderBy('id')->get() as $t) {
            $out['companies'][] = ['name' => $t->name, 'slug' => $t->slug, 'status' => $t->status, 'limits' => $t->limits_confirmed_at !== null,
                'staff' => DB::table('tenant_users as u')->where('u.tenant_id', $t->id)->where('u.email', 'like', '%.invalid')->where('u.status', 'ACTIVE')->orderBy('u.id')->selectRaw('u.*, '.$roles('TENANT').' AS role')->get()->map(static fn (object $u): array => $one($u, $u->email))->all(),
                'agents' => DB::table('agent_credentials as c')->join('agents as a', 'a.id', '=', 'c.agent_id')->where('c.tenant_id', $t->id)->where('c.email', 'like', '%.invalid')->orderBy('a.id')->get(['c.*', 'a.display_name', 'a.status as role'])->map(static fn (object $u): array => $one($u, $u->login_identifier))->all()];
        }

        return $out;
    }
}
