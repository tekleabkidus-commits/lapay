<?php

declare(strict_types=1);

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Modules\Authorization\Access;
use App\Modules\Demo\DemoWorld;
use App\Modules\Demo\OpenDemo;
use App\Modules\Identity\Auth;
use App\Modules\Identity\Realm;
use App\Modules\Presence\Presence;
use Illuminate\Support\Facades\DB;
use Tests\World;

function openDemo(): void
{
    World::make();
    DB::table('tenants')->where('is_demo', false)->update(['is_demo' => true]);
    config(['lalapay.demo' => true, 'lalapay.demo_key' => 'a-long-demo-key', 'lalapay.demo_open' => true]);
    app(DemoWorld::class)->build(fn () => null);
}

it('lets everybody into an open demo without a code', function (): void {
    openDemo();
    foreach (['agent' => 'dawit', 'office' => 'owner@habesha.invalid', 'admin' => 'owner1@lalapay.invalid'] as $realm => $login) {
        $q = $realm === 'admin' ? '' : '?company=habesha';
        $people = $this->getJson("/auth/v1/$realm/demo-people$q")->assertOk()->json('data');
        $p = collect($people)->firstWhere('login', $login);
        expect($p)->not->toBeNull();
        expect(app(Auth::class)->login(Realm::from(['agent' => 'AGENT', 'office' => 'TENANT', 'admin' => 'SAAS'][$realm]), $realm === 'admin' ? null : 'habesha', $login, $p['password'], null)['mfa'])->toBe('PASSED');
    }
    $this->get('/demo')->assertOk()->assertSee('No codes are needed')->assertDontSee('name="key"', false);
    $this->get('/demo/bet/habesha')->assertOk()->assertSee('open the agent app');
    // Opened on a second address of the demo, the browser may still go on to the payment page on the main one.
    config(['lalapay.urls.app' => 'https://main.example', 'lalapay.urls.checkout' => null]);
    expect($this->get('/demo/bet/habesha')->headers->get('Content-Security-Policy'))->toContain("form-action 'self' https://main.example");
    $this->get('/office/habesha/')->assertOk()->assertSee('data-demo="open"', false);
    $id = (int) DB::table('saas_users')->where('email', 'owner1@lalapay.invalid')->value('id');
    $session = (int) DB::table('user_sessions')->where(['user_realm' => 'SAAS', 'user_id' => $id])->orderByDesc('id')->value('id');
    DB::table('user_sessions')->where('id', $session)->update(['step_up_at' => null]);
    Ctx::as(null, function (): void {
        app(Access::class)->needFreshCode();
        config(['lalapay.demo_open' => false]);
        expect(fn () => app(Access::class)->needFreshCode())->toThrow(DomainError::class);
    }, new Actor('SAAS', $id, $session));
});

it('keeps a demo agent at work while the player page is open on the same phone', function (): void {
    openDemo();
    $t = (int) DB::table('tenants')->where('slug', 'habesha')->value('id');
    $agent = (int) DB::table('agents')->where(['tenant_id' => $t, 'display_name' => 'Dawit Haile'])->value('id');
    Ctx::as($t, function () use ($agent): void {
        $p = app(Presence::class);
        $p->beat($agent, 'phone', true, true);
        $key = (new ReflectionMethod($p, 'read'))->invoke($p, $agent);
        $key['devices']['phone']['beat'] -= 900;
        $key['devices']['phone']['interaction'] -= 900;
        (new ReflectionMethod($p, 'write'))->invoke($p, $agent, $key);
        expect($p->routable($agent))->toBeTrue();
        config(['lalapay.demo_open' => false]);
        expect($p->routable($agent))->toBeFalse();
    }, Actor::system());
});

it('closes the open demo when it is off, or when one real company exists', function (): void {
    openDemo();
    $login = fn (): string => app(Auth::class)->login(Realm::Tenant, 'habesha', 'owner@habesha.invalid', DemoWorld::password(), null)['mfa'];
    expect($login())->toBe('PASSED');
    config(['lalapay.demo_open' => false]);
    expect($login())->toBe('REQUIRED');
    $this->getJson('/auth/v1/admin/demo-people')->assertNotFound();
    $this->get('/admin/')->assertDontSee('data-demo', false);
    config(['lalapay.demo_open' => true]);
    DB::table('tenants')->where('slug', 'addis')->update(['is_demo' => false]);
    expect(OpenDemo::on())->toBeFalse()->and($login())->toBe('REQUIRED');
    $this->getJson('/auth/v1/admin/demo-people')->assertNotFound();
});
