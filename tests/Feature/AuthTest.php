<?php

declare(strict_types=1);

use App\Kernel\Security\Totp;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Identity\PasswordLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\World;

function post(string $path, array $body = [], array $cookies = [], array $headers = [])
{
    app()->forgetScopedInstances();
    Ctx::get()->begin(null, Actor::system());

    return test()->withCredentials()->withUnencryptedCookies($cookies)->postJson('/auth/v1/'.$path, $body, $headers + ['X-Requested-With' => 'LalaPay']);
}

it('signs an agent in with password and app code', function (): void {
    $w = World::make();
    $id = $w->agent();
    DB::table('agent_credentials')->where('agent_id', $id)->update(['mfa_enrolled' => 'f']);
    post('agent/login', ['company' => $w->slug, 'login' => "a$id", 'password' => 'wrong'])->assertStatus(401);
    $r = post('agent/login', ['company' => $w->slug, 'login' => "a$id", 'password' => 'correct horse battery'])->assertOk();
    $c = $r->headers->getCookies()[0];
    expect($c->isHttpOnly())->toBeTrue()->and($r->json('data.mfa'))->toBe('ENROL');
    $jar = [$c->getName() => $c->getValue()];
    test()->withCredentials()->withUnencryptedCookies($jar)->getJson('/auth/v1/agent/me')->assertOk()->assertJsonPath('data.mfa', 'ENROL')->assertJsonMissingPath('data.status');
    $e = post('agent/mfa/begin', [], $jar)->assertOk();
    $codes = post('agent/mfa/finish', ['code' => Totp::code($e->json('data.secret'))], $jar)->assertOk()->json('data.recovery_codes');
    expect(count($codes))->toBeGreaterThan(5);
    test()->withCredentials()->withUnencryptedCookies($jar)->getJson('/auth/v1/agent/me')->assertOk()->assertJsonPath('data.mfa', 'PASSED')->assertJsonPath('data.status', 'ACTIVE');
    post('agent/logout', [], $jar)->assertOk();
    test()->withCredentials()->withUnencryptedCookies($jar)->getJson('/auth/v1/agent/me')->assertStatus(401);
});

it('refuses cross-site posts and the wrong company', function (): void {
    $w = World::make();
    $id = $w->agent();
    post('agent/login', ['company' => $w->slug, 'login' => "a$id", 'password' => 'correct horse battery'], [], ['X-Requested-With' => ''])->assertStatus(403);
    post('agent/login', ['company' => $w->slug, 'login' => "a$id", 'password' => 'correct horse battery'], [], ['Origin' => 'https://evil.example'])->assertStatus(403);
    $o = World::make();
    post('agent/login', ['company' => $o->slug, 'login' => "a$id", 'password' => 'correct horse battery'])->assertStatus(401);
});

it('resets a password by e-mail once', function (): void {
    Mail::fake();
    $w = World::make();
    $id = $w->agent();
    post('agent/password/forgot', ['company' => $w->slug, 'login' => 'nobody@example.test'])->assertOk();
    Mail::assertNothingOutgoing();
    post('agent/password/forgot', ['company' => $w->slug, 'login' => "a$id@example.test"])->assertOk();
    $url = null;
    Mail::assertQueued(PasswordLink::class, function (PasswordLink $m) use (&$url) {
        $url = $m->url;

        return true;
    });
    $token = substr((string) strrchr($url, '#'), 1);
    parse_str($token, $q);
    $token = $q['token'] ?? $token;
    post('agent/password/set', ['token' => $token, 'password' => 'short'])->assertStatus(422);
    post('agent/password/set', ['token' => $token, 'password' => 'a brand new password'])->assertOk();
    post('agent/password/set', ['token' => $token, 'password' => 'another new password'])->assertStatus(422);
    post('agent/login', ['company' => $w->slug, 'login' => "a$id", 'password' => 'a brand new password'])->assertOk();
});
