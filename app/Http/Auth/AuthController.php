<?php

declare(strict_types=1);

namespace App\Http\Auth;

use App\Kernel\Errors\DomainError;
use App\Kernel\Http\In;
use App\Kernel\Http\SignedIn;
use App\Kernel\Support\Ref;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Agents\Capability;
use App\Modules\Authorization\Access;
use App\Modules\Demo\OpenDemo;
use App\Modules\Features\Features;
use App\Modules\Identity\Auth;
use App\Modules\Identity\Realm;
use App\Modules\Identity\Sessions;
use App\Modules\Realtime\Realtime;
use App\Modules\Tenancy\Branding;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;

/** The same endpoints for the three kinds of people; {realm} in the address says which. */
final class AuthController
{
    public function __construct(private Auth $auth, private Sessions $sessions) {}

    /** What the sign-in page needs to look like the right company. */
    public function brand(string $slug): JsonResponse
    {
        $t = DB::table('tenants')->where('slug', $slug)->whereNotIn('status', ['TERMINATED'])->first() ?? throw new DomainError('TENANT_NOT_FOUND');

        return response()->json(['data' => Ctx::as((int) $t->id, static fn (): array => Branding::wire())]);
    }

    public function login(Request $request, string $realm): JsonResponse
    {
        SignedIn::assertSameSite($request);
        $in = In::take($request, ['company' => 'nullable|string|max:60', 'login' => 'required|string|max:200', 'password' => 'required|string|max:200']);
        $r = self::realm($realm);
        $out = $this->auth->login($r, $in['company'], $in['login'], $in['password'], $request->userAgent());

        return response()->json(['data' => ['mfa' => $out['mfa']]])->withCookie($this->cookie($r, $out['token']));
    }

    /** The one-tap buttons of an open demo. Anywhere else this address does not exist. */
    public function demoPeople(Request $request, string $realm): JsonResponse
    {
        OpenDemo::on() || abort(404);

        return response()->json(['data' => OpenDemo::people(self::realm($realm), $request->query('company') === null ? null : (string) $request->query('company'))])->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request, string $realm): JsonResponse
    {
        SignedIn::assertSameSite($request);
        $r = self::realm($realm);
        $s = $this->sessions->find($r, (string) $request->cookies->get($r->cookie()));
        if ($s !== null) {
            $this->sessions->revoke((int) $s->id, (int) $s->user_id);
        }

        return response()->json(['data' => ['signed_out' => true]])->withCookie($this->cookie($r, '', -3600));
    }

    /** Who am I, what may I do, and what is switched on. */
    public function me(Request $request, string $realm): JsonResponse
    {
        $r = self::realm($realm);
        $s = $request->attributes->get('lp_session');
        $u = $this->auth->byId($r, (int) $s->user_id);
        $mfa = $s->mfa_passed_at !== null || $s->impersonated_by !== null ? 'PASSED' : ($u->mfa_enrolled ? 'REQUIRED' : ($this->auth->mfaMandatory($r, $s->tenant_id === null ? null : (int) $s->tenant_id) ? 'ENROL' : 'PASSED'));
        $out = ['realm' => $r->value, 'mfa' => $mfa, 'mfa_enrolled' => (bool) $u->mfa_enrolled, 'email' => $u->email, 'server_time' => Ref::iso(now()->toIso8601String())];
        if ($mfa === 'PASSED') {
            if ($r === Realm::Agent) {
                $a = DB::table('agents')->where('id', $s->user_id)->first();
                $out += ['name' => $a->display_name, 'ref' => $a->public_ref, 'login' => $u->login_identifier, 'status' => $a->status, 'can' => Capability::all($a->status), 'features' => Features::effective((int) $a->id)];
            } else {
                $permissions = app(Access::class)->of(Ctx::actor());
                $out += ['id' => (int) $u->id, 'name' => $u->display_name, 'permissions' => $permissions,
                    'roles' => DB::table('user_roles as ur')->join('roles as ro', 'ro.id', '=', 'ur.role_id')->where(['ur.user_realm' => $r->value, 'ur.user_id' => $u->id])->pluck('ro.name')];
            }
            if ($s->tenant_id !== null) {
                $t = DB::table('tenants')->where('id', $s->tenant_id)->first();
                $out += ['company' => Branding::wire() + ['ref' => $t->public_ref, 'slug' => $t->slug, 'status' => $t->status, 'currency' => trim($t->operating_currency), 'timezone' => $t->timezone,
                    'limits_confirmed' => $t->limits_confirmed_at !== null, 'is_demo' => $t->is_demo]];
                if ($r === Realm::Tenant) {
                    $out['features'] = Features::effective();
                }
            }
            $out['impersonated'] = $s->impersonated_by !== null;
            $out['realtime'] = Realtime::clientConfig();
            $out['channel'] = Realtime::channelOf(Ctx::actor());
        }

        return response()->json(['data' => $out]);
    }

    public function beginMfa(Request $request, string $realm): JsonResponse
    {
        [$r, $s] = $this->current($request, $realm);
        $e = $this->auth->beginEnrolment($r, (int) $s->user_id, (int) $s->id);
        $writer = new Writer(new ImageRenderer(new RendererStyle(220, 1), new SvgImageBackEnd));

        return response()->json(['data' => $e + ['qr' => 'data:image/svg+xml;base64,'.base64_encode($writer->writeString($e['uri']))]]);
    }

    public function finishMfa(Request $request, string $realm): JsonResponse
    {
        [$r, $s] = $this->current($request, $realm);
        $in = In::take($request, ['code' => 'required|string|max:20']);

        return response()->json(['data' => ['recovery_codes' => $this->auth->finishEnrolment($r, (int) $s->user_id, (int) $s->id, preg_replace('/\s+/', '', $in['code']) ?? '')]]);
    }

    /** Used at sign-in and again before every dangerous action. */
    public function verifyMfa(Request $request, string $realm): JsonResponse
    {
        [$r, $s] = $this->current($request, $realm);
        $in = In::take($request, ['code' => 'required|string|max:20', 'action' => 'nullable|string|max:80']);
        $this->auth->verifyCode($r, (int) $s->user_id, (int) $s->id, $in['code'], $in['action'] ?? 'login');

        return response()->json(['data' => ['valid_for_seconds' => (int) config('lalapay.auth.step_up_seconds')]]);
    }

    public function newRecoveryCodes(Request $request, string $realm): JsonResponse
    {
        [$r, $s] = $this->current($request, $realm);
        app(Access::class)->needFreshCode();

        return response()->json(['data' => ['recovery_codes' => $this->auth->newRecoveryCodes($r, (int) $s->user_id)]]);
    }

    public function forgot(Request $request, string $realm): JsonResponse
    {
        SignedIn::assertSameSite($request);
        $in = In::take($request, ['company' => 'nullable|string|max:60', 'login' => 'required|string|max:200']);
        $this->auth->requestReset(self::realm($realm), $in['company'], $in['login']);

        return response()->json(['data' => ['sent' => true]]);
    }

    public function setPassword(Request $request, string $realm): JsonResponse
    {
        SignedIn::assertSameSite($request);
        $in = In::take($request, ['token' => 'required|string|max:100', 'password' => 'required|string|max:200']);
        $this->auth->setPasswordByToken(self::realm($realm), $in['token'], $in['password']);

        return response()->json(['data' => ['changed' => true]]);
    }

    public function changePassword(Request $request, string $realm): JsonResponse
    {
        [$r, $s] = $this->current($request, $realm);
        $in = In::take($request, ['current_password' => 'required|string|max:200', 'password' => 'required|string|max:200']);
        $this->auth->changePassword($r, (int) $s->user_id, (int) $s->id, $in['current_password'], $in['password']);

        return response()->json(['data' => ['changed' => true]]);
    }

    public function sessions(Request $request, string $realm): JsonResponse
    {
        [$r, $s] = $this->current($request, $realm);
        $rows = DB::table('user_sessions')->where(['user_realm' => $r->value, 'user_id' => $s->user_id])->whereNull('revoked_at')->whereRaw('expires_at > now()')->orderByDesc('id')->limit(50)->get();

        return response()->json(['data' => $rows->map(static fn (object $x): array => ['id' => (int) $x->id, 'device' => $x->device_label, 'ip' => $x->ip, 'started_at' => Ref::iso($x->created_at),
            'last_seen_at' => Ref::iso($x->last_seen_at), 'current' => (int) $x->id === (int) $s->id])]);
    }

    public function revokeOthers(Request $request, string $realm): JsonResponse
    {
        [$r, $s] = $this->current($request, $realm);

        return response()->json(['data' => ['closed' => $this->sessions->revokeAll($r, (int) $s->user_id, (int) $s->id)]]);
    }

    public static function realm(string $name): Realm
    {
        return match ($name) {
            'agent' => Realm::Agent, 'office' => Realm::Tenant, 'admin' => Realm::Saas, default => throw DomainError::notFound()
        };
    }

    public function cookie(Realm $r, string $value, ?int $seconds = null): Cookie
    {
        $seconds ??= (int) config('lalapay.session.'.$r->value)[1];

        return Cookie::create($r->cookie(), $value, time() + $seconds, '/', null, request()->isSecure() || app()->isProduction(), true, false, Cookie::SAMESITE_LAX);
    }

    /** @return array{Realm, object} */
    private function current(Request $request, string $realm): array
    {
        $s = $request->attributes->get('lp_session');
        if ($s->impersonated_by !== null) {
            throw DomainError::because('FORBIDDEN', 'not while acting for someone else');
        }

        return [self::realm($realm), $s];
    }
}
