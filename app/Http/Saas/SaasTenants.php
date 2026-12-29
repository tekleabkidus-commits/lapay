<?php

declare(strict_types=1);

namespace App\Http\Saas;

use App\Http\Auth\AuthController;
use App\Kernel\Errors\DomainError;
use App\Kernel\Events\Trail;
use App\Kernel\Financial\Tx;
use App\Kernel\Http\In;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Lifecycle;
use App\Modules\Authorization\Access;
use App\Modules\Features\Features;
use App\Modules\Identity\Realm;
use App\Modules\Identity\Sessions;
use App\Modules\Limits\Limits;
use App\Modules\Organisation\People;
use App\Modules\Providers\Setup;
use App\Modules\Tenancy\Provisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Betting companies as Lala Pay sees them: opening, connecting, stopping. No access to their money commands. */
final class SaasTenants
{
    public function __construct(private Access $access, private Provisioner $provisioner) {}

    public function list(): JsonResponse
    {
        $rows = DB::select("SELECT t.*, (SELECT count(*) FROM agents a WHERE a.tenant_id = t.id AND a.status = 'ACTIVE') AS agents, (SELECT count(*) FROM deposit_requests d WHERE d.tenant_id = t.id AND d.status = 'CONFIRMED' AND d.finalized_at > now() - interval '24 hours') AS deposits,
            (SELECT count(*) FROM withdrawal_requests w WHERE w.tenant_id = t.id AND w.status = 'CONFIRMED' AND w.finalized_at > now() - interval '24 hours') AS withdrawals, (SELECT count(*) FROM ops_alerts o WHERE o.tenant_id = t.id AND o.resolved_at IS NULL) AS alerts FROM tenants t ORDER BY t.name LIMIT 1000");

        return response()->json(['data' => array_map(static fn (object $t): array => self::wire($t) + ['agents' => (int) $t->agents, 'deposits_24h' => (int) $t->deposits, 'withdrawals_24h' => (int) $t->withdrawals, 'alerts' => (int) $t->alerts], $rows)]);
    }

    public function create(Request $request): JsonResponse
    {
        $in = In::take($request, ['name' => 'required|string|min:2|max:120', 'slug' => ['required', 'string', 'regex:/^[a-z0-9][a-z0-9-]{1,40}$/'], 'currency' => 'nullable|string|size:3', 'timezone' => 'nullable|string|max:60', 'test_company' => 'nullable|boolean', 'owner_name' => 'required|string|min:2|max:120', 'owner_email' => 'required|email|max:200']);
        $t = $this->provisioner->create(['name' => trim($in['name']), 'slug' => $in['slug'], 'currency' => strtoupper($in['currency'] ?? 'ETB'), 'timezone' => $in['timezone'] ?? 'Africa/Addis_Ababa', 'is_demo' => (bool) $in['test_company']]);
        Ctx::as((int) $t->id, static fn () => app(People::class)->invite(Realm::Tenant, $in['owner_name'], $in['owner_email'], [self::ownerRole()]), Ctx::actor());

        return $this->show($t->public_ref)->setStatusCode(201);
    }

    public function show(string $ref): JsonResponse
    {
        return $this->in($ref, function (object $t): JsonResponse {
            $iframe = T::q('tenant_iframe_configurations')->first();
            $limits = [];
            foreach (['deposit_min', 'deposit_max', 'withdrawal_min', 'withdrawal_max'] as $k) {
                $limits[$k] = Limits::value($k);
            }
            $integrations = T::q('tenant_provider_integrations as i')->join('provider_definitions as p', 'p.id', '=', 'i.provider_id')->orderBy('i.id')->get(['i.*', 'p.code', 'p.display_name']);

            return response()->json(['data' => self::wire($t) + ['checklist' => $this->provisioner->checklist(), 'unfinished' => $this->provisioner->unfinished(), 'limits' => $limits,
                'people' => T::q('tenant_users')->orderBy('id')->get()->map(static fn (object $u): array => ['id' => (int) $u->id, 'name' => $u->display_name, 'email' => $u->email, 'status' => $u->status, 'mfa' => $u->mfa_enrolled])->all(),
                'origins' => T::q('iframe_allowed_origins')->orderBy('origin')->pluck('origin')->all(), 'session_minutes' => intdiv((int) $iframe->session_ttl_seconds, 60), 'direct_open' => (bool) (T::json($iframe->event_options)['direct_open'] ?? false),
                'integrations' => $integrations->map(static fn (object $i): array => ['id' => (int) $i->id, 'provider' => $i->code, 'name' => $i->display_name, 'environment' => $i->environment, 'status' => $i->status, 'circuit' => $i->circuit_state])->all(),
                'features' => DB::table('feature_catalog')->orderBy('key')->pluck('key')->map(static fn (string $k): array => Features::explain($k))->all(),
                'blocked_agents' => T::q('agents')->where('status', 'BLOCKED')->orderBy('display_name')->get()->map(static fn (object $a): array => ['ref' => $a->public_ref, 'name' => $a->display_name])->all()]]);
        });
    }

    public function status(Request $request, string $ref): JsonResponse
    {
        $in = In::take($request, ['to' => 'required|in:ACTIVE,SUSPENDED,OFFBOARDING,TERMINATED', 'reason' => 'required|string|min:5|max:500']);
        $this->access->need(in_array($in['to'], ['OFFBOARDING', 'TERMINATED'], true) ? 'saas.tenants.offboard' : 'saas.tenants.manage');
        $this->in($ref, fn (): object => $this->provisioner->setStatus($in['to'], $in['reason']));

        return $this->show($ref);
    }

    public function inviteOwner(Request $request, string $ref): JsonResponse
    {
        $in = In::take($request, ['name' => 'required|string|min:2|max:120', 'email' => 'required|email|max:200']);
        $this->in($ref, static fn (): int => app(People::class)->invite(Realm::Tenant, $in['name'], $in['email'], [self::ownerRole()]));

        return $this->show($ref);
    }

    /** Which websites may show the payment window. */
    public function window(Request $request, string $ref): JsonResponse
    {
        $in = In::take($request, ['origins' => 'present|array|max:50', 'origins.*' => 'string|max:200', 'direct_open' => 'required|boolean']);
        $origins = [];
        foreach ($in['origins'] ?? [] as $i => $o) {
            $o = strtolower(rtrim(trim($o), '/'));
            $local = preg_match('#^http://(localhost|127\.0\.0\.1)(:\d{1,5})?$#', $o) === 1 && ! app()->isProduction();
            if (! $local && preg_match('#^https://[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+(:\d{1,5})?$#', $o) !== 1) {
                throw DomainError::validation(["origins.$i" => 'FORMAT']);
            }
            $origins[] = $o;
        }
        $this->in($ref, static fn () => Tx::run(static function () use ($origins, $in): void {
            $before = T::q('iframe_allowed_origins')->pluck('origin')->all();
            T::q('iframe_allowed_origins')->delete();
            foreach (array_unique($origins) as $o) {
                T::put('iframe_allowed_origins', ['origin' => $o]);
            }
            T::q('tenant_iframe_configurations')->update(['event_options' => json_encode(['direct_open' => (bool) $in['direct_open']]), 'updated_by' => Ctx::actor()->id, 'updated_at' => DB::raw('now()')]);
            Trail::audit('tenant.window_changed', 'iframe_allowed_origins', null, ['origins' => $before], ['origins' => $origins, 'direct_open' => (bool) $in['direct_open']]);
        }));

        return $this->show($ref);
    }

    public function feature(Request $request, string $ref, string $key): JsonResponse
    {
        $in = In::take($request, ['open' => 'required|boolean']);
        DB::table('feature_catalog')->where('key', $key)->exists() || throw DomainError::notFound();
        $this->in($ref, static fn () => Tx::run(static function () use ($key, $in): void {
            $in['open'] ? DB::insert('INSERT INTO platform_feature_boundaries (tenant_id, key) VALUES (?,?) ON CONFLICT DO NOTHING', [Ctx::tenant(), $key]) : T::q('platform_feature_boundaries')->where('key', $key)->delete();
            Trail::audit('tenant.feature_boundary_changed', 'tenants', Ctx::tenant(), null, ['feature' => $key, 'open' => (bool) $in['open']]);
        }));

        return $this->show($ref);
    }

    /** The callback secret is in this answer and never again. */
    public function connect(Request $request, Setup $setup, string $ref): JsonResponse
    {
        $in = In::take($request, ['provider' => 'required|string|max:40', 'environment' => 'required|in:SANDBOX,PRODUCTION']);

        return response()->json(['data' => $this->in($ref, static fn (): array => $setup->connect($in['provider'], $in['environment']))], 201, ['Cache-Control' => 'no-store, private']);
    }

    public function connection(Request $request, Setup $setup, string $ref, int $id): JsonResponse
    {
        $in = In::take($request, ['status' => 'required|in:ENABLED,DISABLED', 'reason' => 'required|string|min:5|max:500']);
        $this->in($ref, static fn () => $setup->status($id, $in['status'], $in['reason']));

        return $this->show($ref);
    }

    public function unblock(Request $request, Lifecycle $lifecycle, string $ref, string $agent): JsonResponse
    {
        $in = In::take($request, ['reason' => 'required|string|min:10|max:500']);
        $this->in($ref, static fn (): object => $lifecycle->unblock($agent, $in['reason']));

        return $this->show($ref);
    }

    /** Look at the back office as one of the company's staff would see it. Reading only, 30 minutes, always recorded. */
    public function look(Request $request, Sessions $sessions, AuthController $auth, string $ref): JsonResponse
    {
        $in = In::take($request, ['user_id' => 'required|integer', 'reason' => 'required|string|min:10|max:500']);

        return $this->in($ref, static function (object $t) use ($in, $request, $sessions, $auth): JsonResponse {
            $u = T::find('tenant_users', (int) $in['user_id']);
            [$token] = $sessions->open(Realm::Tenant, (int) $u->id, (int) $t->id, true, $request->userAgent(), Ctx::actor()->id, $in['reason'], 1800);
            Trail::audit('impersonation.started', 'tenant_users', (int) $u->id, null, ['minutes' => 30], $in['reason']);

            return response()->json(['data' => ['url' => '/office/'.$t->slug]])->withCookie($auth->cookie(Realm::Tenant, $token, 1800));
        });
    }

    /** @return array<string, mixed> */
    private static function wire(object $t): array
    {
        return ['ref' => $t->public_ref, 'name' => $t->name, 'slug' => $t->slug, 'status' => $t->status, 'currency' => trim($t->operating_currency), 'timezone' => $t->timezone, 'test_company' => $t->is_demo, 'limits_confirmed_at' => Ref::iso($t->limits_confirmed_at), 'created_at' => Ref::iso($t->created_at)];
    }

    /**
     * @template R
     *
     * @param  callable(object): R  $f
     * @return R
     */
    private function in(string $ref, callable $f): mixed
    {
        $t = DB::table('tenants')->where('public_ref', $ref)->first() ?? throw DomainError::notFound();

        return Ctx::as((int) $t->id, static fn (): mixed => $f($t), Ctx::actor());
    }

    private static function ownerRole(): int
    {
        return (int) DB::table('roles')->whereNull('tenant_id')->where('name', 'Tenant Owner')->value('id');
    }
}
