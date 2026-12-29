<?php

declare(strict_types=1);

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\T;
use App\Modules\Deposits\Deposits;
use App\Modules\Fraud\Rules;
use App\Modules\Fraud\Watch;
use App\Modules\Reconciliation\Reconciliation;
use App\Modules\Reports\Catalogue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Http;
use Tests\World;

/** A company with one of everything in it. */
function busyWorld(): array
{
    $w = World::make();
    $a = $w->agent('50000.00');
    $d = $w->paid('1000.00');
    app(Deposits::class)->confirm($d->reference, null, $a);
    $w->paid('700.00', 'WAITING-1');
    $x = $w->processing('500.00');

    return [$w, $a, $d, $x];
}

it('protects every back office and platform door with a right', function (): void {
    // These decide inside, because the right depends on what is asked, or because everybody signed in may see them.
    $inside = ['answerDeposit', 'resolveFrozen', 'upload', 'file', 'status', 'change', 'accountStatus', 'decideFunding', 'approvals', 'decideApproval', 'dashboard', 'saveRanking', 'flag', 'reports', 'exports', 'report', 'export', 'audit',
        'show', 'limits', 'methods', 'saveReason', 'branding', 'features', 'saveRouting', 'emergencies', 'list', 'read', 'preferences', 'setPreference', 'channel'];
    $open = [];
    foreach (Route::getRoutes() as $r) {
        if (preg_match('#^(backoffice|saas)/v1#', $r->uri()) === 1 && ! collect($r->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'may:'))) {
            $open[] = $r->getActionMethod();
        }
    }
    expect(array_values(array_diff($open, $inside)))->toBe([]);
});

it('shows every page and every report to the owner', function (): void {
    [$w, , $d, $x] = busyWorld();
    $agent = T::q('agents')->value('public_ref');
    $i = $w->integration;
    $pages = ['/dashboard', '/deposits?show=open', '/deposits?show=customized', '/deposits/'.$d->reference, '/manual-deposits', '/withdrawals?show=open&agent='.$agent, '/withdrawals/'.$x->reference, '/support/search?q=PLAYER-1', '/support/history/'.$d->reference, '/agents?q=agent', "/agents/$agent", '/accounts?waiting=1', "/accounts?agent=$agent",
        '/ledger', '/debts', '/funding', '/approvals', '/ranking', '/presence', '/fraud/signals', '/fraud/flags', '/fraud/rules', '/reports', '/report-files', '/reports/float-control', '/audit', '/audit?group=financial&q=ledger', '/settings', '/limits', '/methods', '/reasons', '/branding', '/features', '/routing', '/emergency', '/telegram', '/people', '/integrations', '/webhook-log', '/api-log', '/notifications', '/notifications/preferences'];
    foreach ([...$pages, ...array_map(fn ($id) => "/reports/$id", array_keys(Catalogue::all()))] as $p) {
        $r = Http::staff($w, 'OWN', 'GET', $p);
        expect($r->getStatusCode())->toBe(200, $p.' '.substr($r->getContent(), 0, 300));
    }
    expect($i)->toBeInt();
});

it('hides what a read-only person may not see', function (): void {
    [$w, , $d] = busyWorld();
    Http::staff($w, 'RO', 'GET', '/deposits/'.$d->reference)->assertOk()->assertJsonMissingPath('data.proof');
    Http::staff($w, 'RO', 'GET', '/ledger')->assertStatus(403);
    Http::staff($w, 'RO', 'GET', '/people')->assertStatus(403);
    Http::staff($w, 'RO', 'POST', '/limits', ['limits' => ['deposit_max' => '5.00']])->assertStatus(403);
    $agent = T::q('agents')->value('public_ref');
    Http::staff($w, 'RO', 'POST', "/agents/$agent/balance", ['type' => 'ADMIN_TOPUP', 'amount' => ['amount' => '10.00', 'currency' => 'ETB'], 'reason' => 'please'])->assertStatus(403);
});

it('takes money from an agent only with two people', function (): void {
    [$w, $a] = busyWorld();
    $agent = T::find('agents', $a)->public_ref;
    $body = fn ($t) => ['type' => $t, 'amount' => ['amount' => '100.00', 'currency' => 'ETB'], 'reason' => 'monthly settlement', 'bank_reference' => 'B-1'];
    Http::staff($w, 'FIN', 'POST', "/agents/$agent/balance", $body('ADMIN_TOPUP'), false)->assertJsonPath('code', 'MFA_REAUTH_REQUIRED');
    Http::staff($w, 'FIN', 'POST', "/agents/$agent/balance", $body('ADMIN_TOPUP'))->assertStatus(201);
    $before = $w->money($a)['balance'];
    $id = Http::staff($w, 'FIN', 'POST', "/agents/$agent/balance", $body('ADMIN_DEDUCTION'))->assertStatus(202)->json('data.approval.id');
    expect($w->money($a)['balance'])->toBe($before);
    Http::staff($w, 'FIN', 'POST', "/approvals/$id", ['approve' => true])->assertJsonPath('code', 'DUAL_APPROVAL_INVALID');
    Http::staff($w, 'OWN', 'GET', '/approvals')->assertJsonPath('data.0.id', $id);
    Http::staff($w, 'OWN', 'POST', "/approvals/$id", ['approve' => true])->assertOk()->assertJsonPath('data.status', 'EXECUTED');
    expect($w->money($a)['balance'])->not->toBe($before);
    $w->assertSound();
});

it('answers a deposit on behalf only under the limit the company set', function (): void {
    $w = World::make();
    $a = $w->agent();
    $d = $w->paid('400.00');
    $ask = fn () => Http::staff($w, 'FIN', 'POST', '/deposits/'.$d->reference.'/answer', ['answer' => 'CONFIRM', 'reason' => 'agent is ill, bank statement checked']);
    $ask()->assertJsonPath('code', 'LIMIT_EXCEEDED')->assertJsonPath('limit_key', 'on_behalf_max');
    $w->settings(['on_behalf_max' => '1000.00']);
    $id = $ask()->assertStatus(202)->json('data.approval.id');
    expect($w->status($d))->toBe('PAYMENT_SUBMITTED');
    Http::staff($w, 'OWN', 'POST', "/approvals/$id", ['approve' => true])->assertOk();
    expect($w->status($d))->toBe('CONFIRMED')->and($w->money($a)['balance'])->toBe('9600.00');
    $w->assertSound();
});

it('settles a frozen withdrawal with proof and two people', function (): void {
    [$w, $a, , $x] = busyWorld();
    $ref = $x->reference;
    Http::staff($w, 'RSK', 'POST', "/withdrawals/$ref/freeze", ['reason' => 'player says nothing arrived'])->assertOk()->assertJsonPath('data.status', 'FROZEN_FOR_REVIEW');
    $id = Http::staff($w, 'RSK', 'POST', "/withdrawals/$ref/frozen", ['verdict' => 'PAID', 'payout_reference' => 'BANK-7788', 'reason' => 'bank statement shows it'])->assertStatus(202)->json('data.approval.id');
    Http::staff($w, 'OWN', 'POST', "/approvals/$id", ['approve' => true])->assertOk();
    expect($w->status($x))->toBe('CONFIRMED');
    Http::staff($w, 'RSK', 'POST', "/withdrawals/$ref/cancel", ['reason' => 'too late now'])->assertStatus(409);
    expect($a)->toBeInt();
    $w->assertSound();
});

it('makes the company confirm its limits before it can start', function (): void {
    $w = World::make();
    DB::table('tenants')->where('id', $w->tenant)->update(['limits_confirmed_at' => null]);
    Http::staff($w, 'OWN', 'GET', '/limits')->assertJsonPath('data.confirmed_at', null)->assertJsonPath('data.limits.deposit_max.value', '125000.00')->assertJsonPath('data.limits.max_concurrent_requests.value', null);
    Http::staff($w, 'OWN', 'POST', '/limits', ['limits' => ['deposit_min' => '100.00'], 'confirm' => true])->assertStatus(422);
    $all = ['deposit_min' => '50.00', 'deposit_max' => null, 'withdrawal_min' => '100.00', 'withdrawal_max' => '9000.00', 'max_concurrent_requests' => 7];
    Http::staff($w, 'OWN', 'POST', '/limits', ['limits' => ['deposit_min' => '200000.00'] + $all, 'confirm' => true])->assertOk();
    Http::staff($w, 'OWN', 'POST', '/limits', ['limits' => ['withdrawal_min' => '9500.00']])->assertStatus(422);
    $r = Http::staff($w, 'OWN', 'POST', '/limits', ['limits' => $all, 'confirm' => true])->assertOk();
    // An empty value means "no limit", and that is not the same as "never decided".
    expect($r->json('data.limits.deposit_max'))->toMatchArray(['set' => true, 'value' => null])->and($r->json('data.limits.max_concurrent_requests.value'))->toBe(7)->and($r->json('data.confirmed_at'))->not->toBeNull();
});

it('changes settings, reasons, methods, features and branding', function (): void {
    $w = World::make();
    $v = Http::staff($w, 'OWN', 'GET', '/settings')->json('data.version');
    Http::staff($w, 'OWN', 'POST', '/settings/groups/financial', ['version' => $v, 'values' => ['dual_credit_threshold' => '5000.00', 'deposit_expiry_seconds' => 900, 'funding_full_cashout_only' => true]])->assertOk()->assertJsonPath('data.groups.financial.values.dual_credit_threshold', '5000.00')->assertJsonPath('data.groups.financial.values.funding_full_cashout_only', true);
    Http::staff($w, 'OWN', 'POST', '/settings/groups/financial', ['version' => $v, 'values' => ['deposit_expiry_seconds' => 900]])->assertJsonPath('code', 'STALE_RESOURCE_VERSION');
    Http::staff($w, 'OWN', 'POST', '/settings/groups/presence', ['version' => $v + 1, 'values' => ['presence_idle_seconds' => 5000]])->assertStatus(422);
    Http::staff($w, 'OWN', 'POST', '/settings/groups/financial', ['version' => $v + 1, 'values' => ['telegram_token_ref' => 'x']])->assertStatus(422);
    Http::staff($w, 'OWN', 'POST', '/methods/TELEBIRR', ['active' => true, 'deposits' => true, 'withdrawals' => false, 'maintenance' => false, 'max' => '900.00'])->assertOk();
    $r = Http::staff($w, 'OWN', 'POST', '/reasons', ['label' => 'Bank closed today', 'category' => 'NETWORK', 'action' => 'REDIRECT', 'impact' => 'NONE', 'active' => true])->assertOk()->json('data');
    $p = collect($r)->firstWhere('code', 'INVALID_ACCOUNT_NUMBER');
    Http::staff($w, 'OWN', 'POST', '/reasons/'.$p['id'], ['label' => 'x wrong number', 'category' => $p['category'], 'action' => 'REDIRECT', 'impact' => 'NONE', 'active' => true, 'version' => $p['version']])->assertStatus(403);
    Http::staff($w, 'OWN', 'POST', '/reasons/'.$p['id'], ['label' => 'Wrong number', 'category' => $p['category'], 'action' => 'CANCEL', 'impact' => 'NONE', 'active' => true, 'version' => $p['version']])->assertOk();
    Http::staff($w, 'OWN', 'POST', '/features/telegram_notifications', ['on' => true])->assertJsonPath('missing', 'telegram_bot');
    Http::staff($w, 'OWN', 'POST', '/features/manual_deposits', ['on' => true])->assertOk();
    Http::staff($w, 'OWN', 'POST', '/branding', ['brand_name' => 'Star Bet', 'primary_color' => '#112233'])->assertOk()->assertJsonPath('data.brand_name', 'Star Bet');
    Http::staff($w, 'OWN', 'POST', '/branding', ['primary_color' => 'red'])->assertStatus(422);
    $rv = Http::staff($w, 'OWN', 'GET', '/routing')->json('data.version');
    Http::staff($w, 'OWN', 'POST', '/routing', ['version' => $rv, 'policy' => ['deposit' => ['rank_weight' => 70]]])->assertOk()->assertJsonPath('data.policy.deposit.rank_weight', 70)->assertJsonPath('data.mode', 'CUSTOM');
    Http::staff($w, 'OWN', 'POST', '/routing', ['version' => $rv + 1])->assertOk()->assertJsonPath('data.mode', 'INHERIT');
});

it('stops and releases with the emergency brake', function (): void {
    $w = World::make();
    $w->agent();
    $id = Http::staff($w, 'RSK', 'POST', '/emergency', ['scope' => 'DIRECTION', 'direction' => 'DEPOSITS', 'reason' => 'bank problem', 'minutes' => 30])->assertStatus(201)->json('data.id');
    Http::provider($w, 'POST', '/v1/checkout-sessions', ['direction' => 'DEPOSIT', 'player' => ['provider_player_id' => 'PLAYER-1'], 'amount_policy' => ['type' => 'FIXED', 'amount' => ['amount' => '500.00', 'currency' => 'ETB']]], 'k')->assertStatus(201);
    expect(fn () => $w->deposit())->toThrow(DomainError::class);
    Http::staff($w, 'RSK', 'POST', "/emergency/$id/release", ['reason' => 'bank works again'])->assertOk()->assertJsonPath('data.0.status', 'DEACTIVATED');
    expect($w->deposit()->status)->not->toBeNull();
});

it('publishes and corrects a ranking', function (): void {
    [$w, $a] = busyWorld();
    $w->agent('0.00');
    $r = Http::staff($w, 'OWN', 'POST', '/ranking/run')->assertOk()->json('data.boards.DEPOSIT');
    expect($r)->toHaveCount(2);
    $ref = T::find('agents', $a)->public_ref;
    $c = collect(Http::staff($w, 'OWN', 'POST', '/ranking/corrections', ['agent' => $ref, 'domain' => 'DEPOSIT', 'score' => 99, 'rank' => 1, 'reason' => 'data was missing'])->assertOk()->json('data.boards.DEPOSIT'))->firstWhere('ref', $ref);
    expect($c['score'])->toEqual(99)->and($c['corrected'])->not->toBeNull();
    Http::staff($w, 'OWN', 'POST', '/ranking/corrections/'.$c['corrected']['id'].'/remove', ['reason' => 'not needed'])->assertOk();
    Http::staff($w, 'OWN', 'POST', '/ranking/simulate', ['policy' => ['DEPOSIT' => ['median_time' => 100]]])->assertOk();
    $v = Http::staff($w, 'OWN', 'GET', '/ranking')->json('data.version');
    Http::staff($w, 'OWN', 'POST', '/ranking/policy', ['version' => $v, 'policy' => ['DEPOSIT' => ['median_time' => 60], 'confidence' => ['min_days' => 1]]])->assertOk()->assertJsonPath('data.mode', 'CUSTOM');
});

it('runs every fraud rule and every money check', function (): void {
    [$w] = busyWorld();
    app(Watch::class)->scan();
    foreach (array_keys(Rules::ALL) as $k) {
        Http::staff($w, 'OWN', 'POST', "/fraud/rules/$k", ['active' => true, 'severity' => 'LOW', 'values' => Rules::ALL[$k]['config']])->assertOk();
    }
    app(Watch::class)->scan();
    $r = app(Reconciliation::class);
    foreach (['quarter', 'hour', 'night'] as $often) {
        $r->every($often);
    }
    expect(DB::table('reconciliation_mismatches')->where('tenant_id', $w->tenant)->get()->all())->toBe([])->and(DB::table('reconciliation_runs')->whereNotNull('error')->count())->toBe(0);
    Http::staff($w, 'RSK', 'POST', '/fraud/flags', ['subject_type' => 'PLAYER', 'subject' => 'PLAYER-1', 'note' => 'looks strange'])->assertStatus(201);
    $id = Http::staff($w, 'RSK', 'GET', '/fraud/flags')->json('data.0.id');
    Http::staff($w, 'RSK', 'POST', "/fraud/flags/$id", ['status' => 'RESOLVED_CLEARED', 'note' => 'normal player'])->assertOk();
});

it('makes a file from a report', function (): void {
    [$w] = busyWorld();
    Http::staff($w, 'OWN', 'POST', '/reports/deposits/export', ['from' => now('Africa/Addis_Ababa')->toDateString()])->assertStatus(202);
    $f = Http::staff($w, 'OWN', 'GET', '/report-files')->assertJsonPath('data.0.status', 'READY')->json('data.0.file.ref');
    Http::staff($w, 'OWN', 'GET', "/files/$f")->assertOk();
    Http::staff($w, 'FIN', 'GET', "/files/$f")->assertNotFound();
});

it('opens an agent, pays commission and answers requests', function (): void {
    $w = World::make();
    $ref = Http::staff($w, 'AGM', 'POST', '/agents', ['name' => 'Sara T', 'email' => 'sara@example.test'])->assertStatus(201)->json('data.ref');
    Http::staff($w, 'AGM', 'POST', "/agents/$ref/status", ['to' => 'ACTIVE', 'reason' => 'papers complete'])->assertOk()->assertJsonPath('data.status', 'ACTIVE');
    Http::staff($w, 'AGM', 'POST', "/agents/$ref/status", ['to' => 'BLOCKED', 'reason' => 'not allowed for me'])->assertStatus(403);
    $c = Http::staff($w, 'FIN', 'POST', '/commission', ['csv' => "agent,period,amount\n$ref,2026-11,150\n$ref,2026-11,150\nAG-NOBODY,2026-11,5\n", 'reason' => 'november commission'])->assertOk()->json('data');
    expect(array_column($c, 'result'))->toBe(['POSTED', 'ALREADY_POSTED', 'RESOURCE_NOT_FOUND']);
    $id = (int) T::byRef('agents', $ref, 'public_ref')->id;
    expect($w->money($id)['balance'])->toBe('150.00');
    $w->feature('agent_cashout_requests', $id);
    $f = Http::agent($w, $id, 'POST', '/funding', ['kind' => 'CASHOUT', 'amount' => ['amount' => '100.00', 'currency' => 'ETB']])->assertStatus(201)->json('data.reference');
    $ap = Http::staff($w, 'FIN', 'POST', "/funding/$f/decide", ['action' => 'APPROVE', 'reason' => 'paid by bank'])->assertStatus(202)->json('data.approval.id');
    Http::staff($w, 'FIN', 'POST', "/approvals/$ap", ['approve' => true])->assertJsonPath('code', 'DUAL_APPROVAL_INVALID');
    Http::staff($w, 'OWN', 'POST', "/approvals/$ap", ['approve' => true])->assertOk();
    expect($w->money($id)['balance'])->toBe('50.00');
    Http::staff($w, 'AGM', 'POST', "/agents/$ref/limits", ['limits' => ['deposit_max' => '500.00'], 'reason' => 'new agent'])->assertOk()->assertJsonPath('data.deposit_max.effective', '500.00');
    $w->assertSound();
});

it('invites staff but never lets anyone give more than they have', function (): void {
    $w = World::make();
    $p = Http::staff($w, 'ADM', 'GET', '/people')->assertOk()->json('data');
    $role = fn ($n) => collect($p['roles'])->firstWhere('name', $n)['id'];
    Http::staff($w, 'ADM', 'POST', '/people', ['name' => 'New Owner', 'email' => 'o2@example.test', 'roles' => [$role('Tenant Owner')]])->assertStatus(403);
    $id = Http::staff($w, 'OWN', 'POST', '/people', ['name' => 'New Person', 'email' => 'n@example.test', 'roles' => [$role('Support')]])->assertStatus(201)->json('data.id');
    Http::staff($w, 'OWN', 'POST', "/people/$id/exceptions", ['permission' => 'agents.view_balance', 'effect' => 'DENY', 'reason' => 'not needed'])->assertOk();
    Http::staff($w, 'OWN', 'POST', "/people/$id/status", ['active' => false, 'reason' => 'left the company'])->assertOk();
    Http::staff($w, 'OWN', 'POST', '/people/'.$w->staff['OWN'].'/status', ['active' => false, 'reason' => 'me myself'])->assertStatus(403);
    Http::staff($w, 'OWN', 'POST', '/roles', ['name' => 'Night shift', 'permissions' => ['deposits.view', 'deposits.view_details']])->assertOk();
});
