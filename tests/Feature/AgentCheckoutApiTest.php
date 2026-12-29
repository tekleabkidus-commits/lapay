<?php

declare(strict_types=1);

use App\Kernel\Tenancy\T;
use App\Modules\Deposits\Deposits;
use App\Modules\Tenancy\Settings;
use Illuminate\Support\Str;
use Tests\Http;
use Tests\World;

function etb(string $a): array
{
    return ['amount' => $a, 'currency' => 'ETB'];
}

/** Opens a session as the betting site does and returns the player's secret. */
function playerToken(World $w, string $direction = 'DEPOSIT', string $amount = '1000.00'): string
{
    return Http::provider($w, 'POST', '/v1/checkout-sessions', ['direction' => $direction, 'player' => ['provider_player_id' => $w->playerId, 'display_name' => 'Abebe Kebede'], 'amount_policy' => ['type' => 'FIXED', 'amount' => etb($amount)]], (string) Str::uuid())
        ->assertStatus(201)->json('session.token');
}

it('takes a deposit from the player window to the agent and back', function (): void {
    $w = World::make();
    $agent = $w->agent();
    $t = playerToken($w);
    Http::player($w, $t, 'GET', '/session')->assertOk()->assertJsonPath('data.transaction', null)->assertJsonPath('data.amount.amount.amount', '1000.00')->assertJsonCount(15, 'data.methods');
    $d = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->assertStatus(201)->assertJsonPath('data.status', 'AWAITING_PAYMENT')->json('data');
    expect($d['pay_to']['number'])->toStartWith('0911');
    // Reloading shows the same request, never a second one.
    Http::player($w, $t, 'GET', '/session')->assertJsonPath('data.transaction.reference', $d['reference']);
    Http::player($w, $t, 'POST', '/deposits/payment', ['reference' => 'CBE12345'])->assertOk()->assertJsonPath('data.status', 'PAYMENT_SUBMITTED');

    Http::agent($w, $agent, 'GET', '/home')->assertOk()->assertJsonPath('data.deposits.0.reference', $d['reference'])->assertJsonPath('data.state.waiting.deposits', 1);
    Http::agent($w, $agent, 'GET', '/deposits/'.$d['reference'])->assertOk()->assertJsonPath('data.can_answer', true);
    Http::agent($w, $agent, 'POST', '/deposits/'.$d['reference'].'/confirm', [])->assertStatus(422);
    Http::agent($w, $agent, 'POST', '/deposits/'.$d['reference'].'/confirm', ['verified' => true])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    Http::player($w, $t, 'GET', '/transaction')->assertOk()->assertJsonPath('data.status', 'CONFIRMED')->assertJsonPath('data.final', true)->assertJsonMissingPath('data.pay_to');
    expect($w->money($agent)['balance'])->toBe('9000.00');
    $w->assertSound();
});

it('tells the player to come back when nobody is there', function (): void {
    $w = World::make();
    $t = playerToken($w);
    Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->assertStatus(201)->assertJsonPath('data.status', 'FAILED')->assertJsonPath('data.ended_because', 'NO_AGENT');
});

it('pays a withdrawal through both windows', function (): void {
    $w = World::make();
    $agent = $w->agent();
    $t = playerToken($w, 'WITHDRAWAL', '700.00');
    Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->assertNotFound();
    $x = Http::player($w, $t, 'POST', '/withdrawals', ['method' => 'TELEBIRR', 'number' => '0912345678', 'holder' => 'Abebe Kebede', 'details_checked' => true])->assertStatus(201)->json('data');
    expect($x['destination']['number'])->not->toContain('12345')->and($x['status'])->toBe('PROCESSING');
    $a = Http::agent($w, $agent, 'GET', '/withdrawals/'.$x['reference'])->assertOk()->json('data');
    expect(json_encode($a))->toContain('0912345678');
    $v = $a['assignment_version'];
    Http::agent($w, $agent, 'POST', '/withdrawals/'.$x['reference'].'/start', ['assignment_version' => $v + 5])->assertStatus(409);
    Http::agent($w, $agent, 'POST', '/withdrawals/'.$x['reference'].'/start', ['assignment_version' => $v])->assertOk()->assertJsonPath('data.can_claim', true);
    Http::agent($w, $agent, 'POST', '/withdrawals/'.$x['reference'].'/claim', ['assignment_version' => $v, 'payout_reference' => 'PAY-778899'])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    expect($w->money($agent)['balance'])->toBe('10700.00');
    $w->assertSound();
});

it('keeps agents and players apart', function (): void {
    $w = World::make();
    $one = $w->agent();
    $two = $w->agent('0.00', false);
    $d = $w->paid();
    $owner = app(Deposits::class)->agentOf((int) $d->id);
    $other = $owner === $one ? $two : $one;
    foreach (['GET /deposits/', 'POST /deposits/'] as $x) {
        [$m, $p] = explode(' ', $x);
        Http::agent($w, $other, $m, $p.$d->reference.($m === 'POST' ? '/confirm' : ''), $m === 'POST' ? ['verified' => true] : null)->assertNotFound();
    }
    Http::player($w, 'cs_wrong', 'GET', '/session')->assertStatus(401);
    expect($w->status($d))->toBe('PAYMENT_SUBMITTED');
});

it('lets the player cancel only when the company allows it', function (): void {
    $w = World::make();
    $w->agent();
    $t = playerToken($w, 'WITHDRAWAL', '700.00');
    Http::player($w, $t, 'POST', '/withdrawals', ['method' => 'TELEBIRR', 'number' => '0912345678', 'holder' => 'Abebe Kebede', 'details_checked' => true])->assertStatus(201);
    T::q('tenant_features')->updateOrInsert(['tenant_id' => $w->tenant, 'key' => 'player_withdrawal_cancel'], ['enabled' => 'f', 'updated_by' => 1]);
    Http::player($w, $t, 'POST', '/withdrawals/cancel', [])->assertStatus(403);
    T::q('tenant_features')->where('key', 'player_withdrawal_cancel')->update(['enabled' => 't']);
    Http::player($w, $t, 'POST', '/withdrawals/cancel', [])->assertOk()->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.ended_because', 'PLAYER');
    expect($w->wallet()->balance)->toBe('100000.00');
});

it('serves every page of the agent portal', function (): void {
    $w = World::make();
    $a = $w->agent();
    foreach (['/home', '/sync', '/deposits?show=open', '/deposits?q=x', '/withdrawals?show=done', '/withdrawal-reasons', '/manual-deposits', '/balance', '/ledger?from=2026-01-01&to=2030-01-01', '/accounts', '/funding', '/performance', '/telegram', '/push', '/notifications', '/notifications/preferences'] as $p) {
        Http::agent($w, $a, 'GET', $p)->assertOk();
    }
    Http::agent($w, $a, 'POST', '/presence', ['device' => 'd1', 'active' => true, 'visible' => true])->assertJsonPath('data.presence', 'ACTIVE');
    Http::agent($w, $a, 'POST', '/presence/busy', ['busy' => true])->assertJsonPath('data.presence', 'BUSY');
    $w->feature('agent_cashout_requests', $a);
    Http::agent($w, $a, 'POST', '/funding', ['kind' => 'CASHOUT', 'amount' => etb('500.00')], false)->assertJsonPath('code', 'MFA_REAUTH_REQUIRED');
    $f = Http::agent($w, $a, 'POST', '/funding', ['kind' => 'CASHOUT', 'amount' => etb('500.00')])->assertStatus(201)->json('data.reference');
    Http::agent($w, $a, 'POST', "/funding/$f/withdraw")->assertOk();
    Http::agent($w, $a, 'POST', '/accounts', ['method' => 'CBE', 'holder' => 'Me Myself', 'number' => '1000123456789'])->assertStatus(201)->assertJsonCount(2, 'data');
});

it('sends a manual deposit after a fresh code', function (): void {
    $w = World::make();
    $a = $w->agent();
    $w->feature('manual_deposits', $a);
    $form = Http::agent($w, $a, 'GET', '/manual-deposits/form')->assertOk()->json('data');
    Http::agent($w, $a, 'POST', '/manual-deposits/lookup', ['player_id' => 'PLAYER-1'])->assertOk()->assertJsonMissingPath('data.integration_id');
    $code = collect($form['reasons'])->first(fn ($r) => ! str_contains(is_array($r) ? $r['code'] : $r, 'LATE'));
    $m = Http::agent($w, $a, 'POST', '/manual-deposits', ['player_id' => 'PLAYER-1', 'amount' => etb('250.00'), 'method' => 'TELEBIRR', 'external_reference' => 'MAN-0001', 'reason_code' => is_array($code) ? $code['code'] : $code])->assertStatus(201)->json('data.reference');
    Http::agent($w, $a, 'POST', "/manual-deposits/$m/submit", [], false)->assertJsonPath('code', 'MFA_REAUTH_REQUIRED');
    Http::agent($w, $a, 'POST', "/manual-deposits/$m/submit")->assertOk();
    expect($w->money($a)['balance'])->toBe('9750.00')->and(Settings::currency())->toStartWith('ETB');
    $w->assertSound();
});
