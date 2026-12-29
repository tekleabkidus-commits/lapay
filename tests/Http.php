<?php

declare(strict_types=1);

namespace Tests;

use App\Kernel\Security\SecretStore;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Identity\Realm;
use App\Modules\Identity\Sessions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Calls the application the way browsers and betting sites do. */
final class Http
{
    /** @param array<string, mixed>|null $body */
    public static function provider(World $w, string $method, string $path, ?array $body = null, ?string $idem = null, ?int $at = null, ?string $secret = null): TestResponse
    {
        $raw = $body === null ? '' : (string) json_encode($body);
        $ts = (string) ($at ?? time());
        $sig = hash_hmac('sha256', implode("\n", [$method, $path, $ts, hash('sha256', $raw)]), $secret ?? app(SecretStore::class)->get($w->credential->key_ref));

        return self::send($w, $method, $path, $raw, ['X-LalaPay-Key-Id' => $w->credential->public_key_id, 'X-LalaPay-Timestamp' => $ts, 'X-LalaPay-Signature' => $sig] + ($idem === null ? [] : ['Idempotency-Key' => $idem]));
    }

    /** @param array<string, mixed> $body */
    public static function callback(World $w, string $ref, string $secret, array $body, ?int $at = null): TestResponse
    {
        $raw = (string) json_encode($body);
        $ts = (string) ($at ?? time());

        return self::send($w, 'POST', "/v1/callbacks/$ref", $raw, ['X-Timestamp' => $ts, 'X-Signature' => hash_hmac('sha256', $ts.'.'.$raw, $secret)]);
    }

    /** @param array<string, mixed>|null $body */
    public static function staff(World $w, string $role, string $method, string $path, ?array $body = null, bool $fresh = true): TestResponse
    {
        return self::cookie($w, Realm::Tenant, $w->staff[$role], $w->tenant, $method, '/backoffice/v1'.$path, $body, $fresh);
    }

    /** @param array<string, mixed>|null $body */
    public static function agent(World $w, int $agent, string $method, string $path, ?array $body = null, bool $fresh = true): TestResponse
    {
        return self::cookie($w, Realm::Agent, $agent, $w->tenant, $method, '/agent/v1'.$path, $body, $fresh);
    }

    /** @param array<string, mixed>|null $body */
    public static function saas(World $w, string $method, string $path, ?array $body = null, string $role = 'Platform Owner', bool $fresh = true): TestResponse
    {
        static $ids = [];
        $key = DB::connection()->getDatabaseName().$role;
        $ids[$key] ??= self::saasUser($role);

        return self::cookie($w, Realm::Saas, $ids[$key], null, $method, '/saas/v1'.$path, $body, $fresh);
    }

    public static function saasUser(string $role = 'Platform Owner'): int
    {
        $id = (int) DB::table('saas_users')->insertGetId(['email' => strtolower(Str::random(12)).'@example.test', 'display_name' => $role, 'password_hash' => 'x', 'mfa_enrolled' => 't']);
        DB::table('user_roles')->insert(['user_realm' => 'SAAS', 'user_id' => $id, 'role_id' => DB::table('roles')->whereNull('tenant_id')->where('name', $role)->value('id'), 'granted_by' => $id]);

        return $id;
    }

    /** @param array<string, mixed>|null $body */
    public static function player(World $w, string $token, string $method, string $path, ?array $body = null, ?string $idem = null): TestResponse
    {
        return self::send($w, $method, '/checkout/v1'.$path, $body === null ? '' : (string) json_encode($body), ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => $idem ?? (string) Str::uuid()]);
    }

    /** @param array<string, mixed>|null $body */
    private static function cookie(World $w, Realm $realm, int $user, ?int $tenant, string $method, string $path, ?array $body, bool $fresh): TestResponse
    {
        Ctx::get()->begin($tenant, Actor::system());
        [$token] = app(Sessions::class)->open($realm, $user, $tenant, true, 'test');
        DB::table('user_sessions')->where(['user_realm' => $realm->value, 'user_id' => $user])->update(['step_up_at' => $fresh ? now() : null]);

        return self::send($w, $method, $path, $body === null ? '' : (string) json_encode($body), ['X-Requested-With' => 'LalaPay', 'Idempotency-Key' => (string) Str::uuid()], [$realm->cookie() => $token]);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $cookies
     */
    private static function send(World $w, string $method, string $path, string $raw, array $headers, array $cookies = []): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        app()->forgetScopedInstances();
        $r = test()->call($method, $path, [], $cookies, [], $server, $raw);
        // Requests leave no trace of who asked; the test goes on as the system.
        app()->forgetScopedInstances();
        $w->enter();

        return $r;
    }
}
