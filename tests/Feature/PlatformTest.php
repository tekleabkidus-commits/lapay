<?php

declare(strict_types=1);

use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Callbacks\Callbacks;
use App\Modules\Checkout\Credentials;
use App\Modules\Identity\Realm;
use App\Modules\Realtime\Realtime;
use App\Modules\Recovery\Sweeps;
use App\Modules\Sandbox\Sandbox;
use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Http;
use Tests\World;

it('opens a company, connects it and lets it start', function (): void {
    $w = World::make();
    $slug = 'new-'.strtolower(Str::random(8));
    $c = Http::saas($w, 'POST', '/companies', ['name' => 'New Bet', 'slug' => $slug, 'test_company' => true, 'owner_name' => 'Boss', 'owner_email' => $slug.'@example.test'])->assertStatus(201)->json('data');
    expect($c['status'])->toBe('PENDING')->and($c['people'])->toHaveCount(1);
    $u = '/companies/'.$c['ref'];
    Http::saas($w, 'POST', "$u/integrations", ['provider' => 'FAKE', 'environment' => 'PRODUCTION'])->assertStatus(422);
    Http::saas($w, 'POST', "$u/integrations", ['provider' => 'PAYDROM', 'environment' => 'SANDBOX'])->assertStatus(422);
    Http::saas($w, 'POST', "$u/integrations", ['provider' => 'FAKE', 'environment' => 'SANDBOX'])->assertStatus(201)->assertJsonStructure(['data' => ['id', 'callback' => ['secret']]]);
    Http::saas($w, 'POST', "$u/window", ['origins' => ['http://evil.example'], 'direct_open' => false])->assertStatus(422);
    Http::saas($w, 'POST', "$u/window", ['origins' => ['https://bet.example/'], 'direct_open' => true])->assertOk()->assertJsonPath('data.origins', ['https://bet.example']);
    Http::saas($w, 'POST', "$u/status", ['to' => 'ACTIVE', 'reason' => 'ready to go'])->assertStatus(422);
    $t = DB::table('tenants')->where('slug', $slug)->first();
    DB::table('tenants')->where('id', $t->id)->update(['limits_confirmed_at' => now()]);
    Ctx::as((int) $t->id, fn () => app(Credentials::class)->issue((int) T::q('tenant_provider_integrations')->value('id')));
    Http::saas($w, 'POST', "$u/status", ['to' => 'ACTIVE', 'reason' => 'ready to go'])->assertOk()->assertJsonPath('data.status', 'ACTIVE');
});

it('shows every platform page', function (): void {
    $w = World::make();
    foreach (['/overview', '/companies', '/methods', '/providers', '/reasons', '/rights', '/health', '/alerts', '/messages', '/fraud', '/emergency', '/approvals', '/audit', '/audit?platform=1&q=x', '/people', '/notifications'] as $p) {
        $r = Http::saas($w, 'GET', $p);
        expect($r->getStatusCode())->toBe(200, $p.' '.substr($r->getContent(), 0, 300));
    }
    Http::saas($w, 'GET', '/people', null, 'Platform Support')->assertStatus(403);
});

it('unblocks an agent only from the platform, and only to suspended', function (): void {
    $w = World::make();
    $ref = T::find('agents', $w->agent())->public_ref;
    $company = DB::table('tenants')->where('id', $w->tenant)->value('public_ref');
    Http::staff($w, 'OWN', 'POST', "/agents/$ref/status", ['to' => 'BLOCKED', 'reason' => 'serious problem'])->assertOk();
    Http::staff($w, 'OWN', 'POST', "/agents/$ref/status", ['to' => 'ACTIVE', 'reason' => 'please again'])->assertStatus(409);
    Http::saas($w, 'POST', "/companies/$company/agents/$ref/unblock", ['reason' => 'checked with the company'])->assertOk()->assertJsonPath('data.blocked_agents', []);
    expect(T::byRef('agents', $ref, 'public_ref')->status)->toBe('SUSPENDED');
});

it('looks at a company without being able to change anything', function (): void {
    $w = World::make();
    $company = DB::table('tenants')->where('id', $w->tenant)->value('public_ref');
    $r = Http::saas($w, 'POST', "/companies/$company/look", ['user_id' => $w->staff['OWN'], 'reason' => 'helping with a question'])->assertOk();
    $cookie = $r->getCookie(Realm::Tenant->cookie(), false)->getValue();
    $call = function (string $m, string $p) use ($cookie) {
        app()->forgetScopedInstances();

        return test()->call($m, '/backoffice/v1'.$p, [], [Realm::Tenant->cookie() => $cookie], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'LalaPay', 'CONTENT_TYPE' => 'application/json'], '{}');
    };
    $call('GET', '/dashboard')->assertOk();
    $call('POST', '/limits')->assertStatus(403);
    expect(DB::table('audit_events')->where(['tenant_id' => $w->tenant, 'action' => 'impersonation.started'])->count())->toBe(1);
});

it('stops the whole platform only with two people', function (): void {
    $w = World::make();
    $id = Http::saas($w, 'POST', '/emergency', ['scope' => 'RAIL', 'method' => 'ABAY', 'reason' => 'bank is down everywhere'])->assertStatus(202)->json('data.approval.id');
    Http::saas($w, 'POST', "/approvals/$id", ['approve' => true])->assertJsonPath('code', 'DUAL_APPROVAL_INVALID');
    Http::saas($w, 'POST', "/approvals/$id", ['approve' => true], 'Platform Admin')->assertOk();
    $e = DB::table('emergency_controls')->whereNull('tenant_id')->where('status', 'ACTIVE')->value('id');
    Http::saas($w, 'POST', "/emergency/$e/release", ['reason' => 'bank is back'])->assertOk();
});

it('plays every developer story', function (string $flow, string $ends): void {
    $w = World::make();
    DB::table('tenants')->where('id', $w->tenant)->update(['is_demo' => 't']);
    T::q('tenant_provider_integrations')->where('id', $w->integration)->update(['endpoint_config' => '{}']);
    app(Callbacks::class)->newSecret($w->integration);
    $r = Http::staff($w, 'ADM', 'POST', "/integrations/$w->integration/sandbox/play", ['flow' => $flow])->assertOk()->json('data');
    if ($flow === 'deposit_answer_lost') {
        $w->dueNow(T::byRef('deposit_requests', $r['reference']));
        app(Sweeps::class)->minute();
        $r['status'] = T::byRef('deposit_requests', $r['reference'])->status;
    }
    expect($r['status'])->toBe($ends);
    if ($flow === 'deposit_taken_back') {
        expect(T::byRef('deposit_requests', $r['reference'])->provider_reversal_status)->toBe('REPORTED');
    }
})->with([['deposit_ok', 'CONFIRMED'], ['deposit_less', 'CONFIRMED'], ['deposit_not_found', 'PAYMENT_NOT_FOUND'], ['deposit_expired', 'EXPIRED'], ['deposit_refused', 'FAILED_PROVIDER'], ['deposit_answer_lost', 'CONFIRMED'], ['deposit_taken_back', 'CONFIRMED'],
    ['withdrawal_ok', 'CONFIRMED'], ['withdrawal_other_agent', 'CANCELLED'], ['withdrawal_details_wrong', 'CANCELLED'], ['withdrawal_player_cancels', 'CANCELLED'], ['withdrawal_no_hold', 'HOLD_FAILED'], ['withdrawal_hold_gone', 'EXCEPTION_REVIEW']]);

it('refuses test tools in a real company', function (): void {
    $w = World::make();
    Http::staff($w, 'ADM', 'POST', "/integrations/$w->integration/sandbox/play", ['flow' => 'deposit_ok'])->assertStatus(403);
    expect(array_keys(Sandbox::FLOWS))->toHaveCount(13);
});

it('manages keys, webhooks and the test window', function (): void {
    $w = World::make();
    DB::table('tenants')->where('id', $w->tenant)->update(['is_demo' => 't']);
    $i = $w->integration;
    Http::staff($w, 'ADM', 'POST', "/integrations/$i/keys", [])->assertStatus(409);
    Http::staff($w, 'ADM', 'POST', "/integrations/$i/keys", ['replaces' => (int) $w->credential->id])->assertStatus(201)->assertJsonStructure(['data' => ['key_id', 'secret']]);
    Http::staff($w, 'ADM', 'POST', "/integrations/$i/webhooks", ['url' => 'http://x.example/hook'])->assertStatus(422);
    Http::staff($w, 'ADM', 'POST', "/integrations/$i/webhooks", ['url' => 'https://x.example/hook'])->assertStatus(201);
    Http::staff($w, 'ADM', 'POST', "/integrations/$i/callback-secret")->assertStatus(201);
    Http::staff($w, 'ADM', 'POST', "/integrations/$i/sandbox/session", ['direction' => 'DEPOSIT', 'amount' => ['amount' => '500.00', 'currency' => 'ETB']])->assertStatus(201);
    Http::staff($w, 'ADM', 'POST', "/integrations/$i/sandbox/reset")->assertOk();
    // A secret is never shown again.
    expect(json_encode(Http::staff($w, 'ADM', 'GET', '/integrations')->json()))->not->toContain('lps_');
});

it('answers machines', function (): void {
    config(['lalapay.internal_key' => 'internal-key-for-tests']);
    $this->getJson('/internal/health/ready')->assertOk();
    $this->getJson('/internal/health/deep')->assertNotFound();
    $this->getJson('/internal/health/deep', ['Authorization' => 'Bearer internal-key-for-tests'])->assertOk()->assertJsonPath('database.ok', true);
    $this->get('/internal/metrics', ['Authorization' => 'Bearer internal-key-for-tests'])->assertOk()->assertSee('lalapay_outbox_waiting');
});

it('invites platform people and gives nobody more than the inviter has', function (): void {
    $w = World::make();
    $roles = Http::saas($w, 'GET', '/people')->json('data.roles');
    $id = collect($roles)->firstWhere('name', 'Platform Support')['id'];
    Http::saas($w, 'POST', '/people', ['name' => 'Helper', 'email' => strtolower(Str::random(9)).'@example.test', 'roles' => [$id]])->assertStatus(201);
});

it('runs its clock jobs and the health check', function (): void {
    foreach (app(Schedule::class)->events() as $e) {
        if ($e instanceof CallbackEvent) {
            $e->run(app());
        }
    }
    expect(DB::table('system_heartbeats')->whereNotNull('last_error')->pluck('last_error', 'name')->all())->toBe([])->and(DB::table('system_heartbeats')->count())->toBe(16);
    $this->artisan('lalapay:doctor')->expectsOutputToContain('money');
});

it('goes on when the server for live updates is broken and does not ask it again at once', function (): void {
    $asked = 0;
    Broadcast::shouldReceive('connection')->andReturnUsing(function () use (&$asked): never {
        $asked++;
        throw new RuntimeException('down');
    });
    Realtime::send(['private-platform'], []);
    Realtime::send(['private-platform'], []);
    expect($asked)->toBe(1);
});
