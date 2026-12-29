<?php

declare(strict_types=1);

use App\Http\Site\Pages;
use App\Modules\Demo\DemoWorld;
use App\Modules\Identity\Auth;
use App\Modules\Identity\Realm;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;
use Tests\Http;
use Tests\World;

it('shows the website and its messages arrive once', function (): void {
    foreach (array_keys(Pages::ALL) as $p) {
        $this->get('/'.$p)->assertOk();
    }
    $this->get('/nothing-here')->assertNotFound();
    $form = ['name' => 'Test Person', 'email' => 'person@example.test', 'topic' => 'demo', 'message' => 'Please show me the system. '.uniqid()];
    $origin = ['Origin' => config('app.url')];
    $this->post('/contact', $form, $origin)->assertRedirect('/contact?sent=1');
    $this->post('/contact', ['website' => 'http://spam.test', 'message' => 'I am a program that fills in all'] + $form, $origin)->assertRedirect('/contact?sent=1');
    $this->post('/contact', ['message' => 'short'] + $form, $origin)->assertStatus(422);
    $this->post('/contact', $form, ['Origin' => 'https://elsewhere.test'])->assertForbidden();
    expect(DB::table('contact_messages')->where('message', $form['message'])->count())->toBe(1)
        ->and(DB::table('contact_messages')->where('message', 'like', 'I am a program%')->count())->toBe(0);
});

it('hides everything for demos when demo mode is off', function (): void {
    config(['lalapay.demo' => false]);
    foreach (['/demo', '/demo/bet/habesha'] as $p) {
        $this->get($p)->assertNotFound();
    }
    $this->post('/demo', ['key' => 'x'], ['Origin' => config('app.url')])->assertNotFound();
});

it('lets only the saved websites show the payment window', function (): void {
    $w = World::make();
    $csp = (string) $this->get('/checkout/'.DB::table('tenants')->where('id', $w->tenant)->value('slug'))->assertOk()->headers->get('Content-Security-Policy');
    expect($csp)->toContain('frame-ancestors')->not->toContain('frame-ancestors *');
    foreach (['/admin', '/developers'] as $p) {
        expect((string) $this->get($p)->assertOk()->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
    }
});

it('offers for deposits only banks where an active agent has an account', function (): void {
    $w = World::make();
    $codes = fn (string $direction): array => array_column(Http::player($w, playerToken($w, $direction), 'GET', '/session')->assertOk()->json('data.methods'), 'code');
    expect($codes('DEPOSIT'))->toBe([])->and($codes('WITHDRAWAL'))->toHaveCount(15);
    $a = $w->agent();
    expect($codes('DEPOSIT'))->toBe(['TELEBIRR']);
    $w->enter();
    DB::table('agents')->where('id', $a)->update(['status' => 'SUSPENDED']);
    expect($codes('DEPOSIT'))->toBe([]);
});

it('publishes an API file that fits the real API', function (): void {
    $api = Yaml::parseFile(public_path('openapi.yaml'));
    $published = $real = [];
    foreach ($api['paths'] as $path => $methods) {
        foreach (array_keys($methods) as $m) {
            $published[] = strtoupper($m).' '.$path;
        }
    }
    foreach (Route::getRoutes() as $r) {
        if (str_starts_with($r->uri(), 'v1/')) {
            $real[] = $r->methods()[0].' /'.$r->uri();
        }
    }
    sort($published);
    sort($real);
    expect($published)->toBe($real);

    $w = World::make();
    $w->agent();
    $fits = function (string $schema, array $got) use ($api): void {
        $s = $api['components']['schemas'][$schema];
        expect(array_diff($s['required'], array_keys($got)))->toBe([], "$schema: missing")->and(array_diff(array_keys($got), array_keys($s['properties'])))->toBe([], "$schema: not published");
    };
    $made = Http::provider($w, 'POST', '/v1/checkout-sessions', ['direction' => 'DEPOSIT', 'player' => ['provider_player_id' => $w->playerId], 'amount_policy' => ['type' => 'FIXED', 'amount' => etb('500.00')]], uniqid())->assertStatus(201)->json('session');
    $fits('Session', $made);
    $ref = Http::player($w, $made['token'], 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
    $fits('SessionState', Http::provider($w, 'GET', '/v1/checkout-sessions/'.$made['token_ref'])->assertOk()->json());
    $fits('Transaction', Http::provider($w, 'GET', '/v1/transactions/'.$ref)->assertOk()->json());
    $fits('Statement', Http::provider($w, 'GET', '/v1/statements/'.now('Africa/Addis_Ababa')->subDay()->format('Y-m-d'))->assertOk()->json());
    $fits('Problem', Http::provider($w, 'GET', '/v1/transactions/DP-NONE')->assertNotFound()->json());
});

it('opens the demo payment window on a new address too', function (): void {
    config(['lalapay.demo' => true, 'lalapay.demo_key' => 'a-long-demo-key']);
    World::make();
    DB::table('tenants')->where('is_demo', false)->update(['is_demo' => true]);
    app(DemoWorld::class)->build(fn () => null);
    config(['lalapay.urls.app' => 'https://new.example.test']);
    app(DemoWorld::class)->build(fn () => null);
    app(DemoWorld::class)->build(fn () => null);
    $id = DB::table('tenants')->where('slug', 'habesha')->value('id');
    expect(DB::table('iframe_allowed_origins')->where(['tenant_id' => $id, 'origin' => 'https://new.example.test'])->count())->toBe(1);
});

it('gives the first demo administrator the name and password from the settings, and keeps the code', function (): void {
    World::make();
    DB::table('tenants')->where('is_demo', false)->update(['is_demo' => true]);
    config(['lalapay.demo' => true, 'lalapay.demo_key' => 'a-long-demo-key']);
    app(DemoWorld::class)->build(fn () => null);
    $id = DB::table('saas_users')->where('email', 'owner1@lalapay.invalid')->value('id');
    config(['lalapay.demo_admin' => ['login' => 'Me@example.test', 'password' => '1234']]);
    app(DemoWorld::class)->build(fn () => null);
    app(DemoWorld::class)->build(fn () => null);
    expect(DB::table('saas_users')->where('email', 'me@example.test')->value('id'))->toBe($id)
        ->and(DB::table('saas_users')->where('email', 'owner1@lalapay.invalid')->exists())->toBeFalse()
        ->and(array_column(DemoWorld::accounts()['admin'], 'login'))->toContain('me@example.test')
        ->and(app(Auth::class)->login(Realm::Saas, null, 'me@example.test', '1234', null)['mfa'])->toBe('REQUIRED');
    config(['lalapay.demo' => false]);
    expect(DemoWorld::ownAdmin())->toBe([null, null]);
});
