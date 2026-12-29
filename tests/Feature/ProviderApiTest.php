<?php

declare(strict_types=1);

use App\Kernel\Tenancy\T;
use App\Modules\Callbacks\Callbacks;
use App\Modules\Checkout\Credentials;
use App\Modules\Deposits\Deposits;
use App\Modules\Tenancy\Settings;
use App\Modules\Webhooks\Webhooks;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http as Net;
use Tests\Http;
use Tests\World;

function sessionBody(string $amount = '1000.00', string $direction = 'DEPOSIT'): array
{
    return ['direction' => $direction, 'player' => ['provider_player_id' => 'PLAYER-1', 'display_name' => 'Abebe Kebede'], 'amount_policy' => ['type' => 'FIXED', 'amount' => ['amount' => $amount, 'currency' => 'ETB']],
        'provider_intent_reference' => null, 'return_context' => ['basket' => '77']];
}

it('opens a checkout session and answers a repeat with the same session', function (): void {
    $w = World::make();
    $a = Http::provider($w, 'POST', '/v1/checkout-sessions', sessionBody(), 'k1')->assertStatus(201);
    $b = Http::provider($w, 'POST', '/v1/checkout-sessions', sessionBody(), 'k1')->assertStatus(201);
    expect($b->json('session.token'))->toBe($a->json('session.token'))->and($b->headers->get('Idempotent-Replay'))->toBe('true')
        ->and($a->json('session.embed_url'))->toContain('/checkout/'.$w->slug.'#cs_')->and($a->json('session.methods'))->toHaveCount(15);
    Http::provider($w, 'POST', '/v1/checkout-sessions', sessionBody('900.00'), 'k1')->assertStatus(422)->assertJsonPath('code', 'IDEMPOTENCY_PAYLOAD_MISMATCH');
    Http::provider($w, 'POST', '/v1/checkout-sessions', sessionBody())->assertStatus(400)->assertJsonPath('code', 'IDEMPOTENCY_KEY_REQUIRED');
    // The secret link must never reach the request log.
    expect(DB::table('api_logs')->where('tenant_id', $w->tenant)->pluck('response')->implode(' '))->not->toContain($a->json('session.token'));
});

it('binds an intent reference for ever', function (): void {
    $w = World::make();
    $body = ['provider_intent_reference' => 'ORDER-9'] + sessionBody();
    $a = Http::provider($w, 'POST', '/v1/checkout-sessions', $body, 'a')->assertStatus(201);
    $b = Http::provider($w, 'POST', '/v1/checkout-sessions', $body, 'b')->assertStatus(201);
    expect($b->json('session.token_ref'))->toBe($a->json('session.token_ref'))->and($b->json('session.token'))->toBe($a->json('session.token'));
    Http::provider($w, 'POST', '/v1/checkout-sessions', ['provider_intent_reference' => 'ORDER-9'] + sessionBody('5000.00'), 'c')->assertStatus(409)->assertJsonPath('code', 'EXTERNAL_REFERENCE_ALREADY_USED');
});

it('refuses wrong signatures, old requests and foreign keys', function (): void {
    $w = World::make();
    $other = World::make();
    $w->enter();
    Http::provider($w, 'GET', '/v1/health', secret: 'wrong')->assertStatus(401);
    Http::provider($w, 'GET', '/v1/health', at: time() - 400)->assertStatus(400);
    Http::provider($w, 'GET', '/v1/health')->assertOk()->assertJsonPath('integration_status', 'OK');
    $w->agent();
    $d = $w->deposit();
    Http::provider($w, 'GET', '/v1/transactions/'.$d->reference)->assertOk()->assertJsonPath('status', 'AWAITING_PAYMENT');
    Http::provider($other, 'GET', '/v1/transactions/'.$d->reference)->assertNotFound();
});

it('stops new work until the company set its limits', function (): void {
    $w = World::make();
    DB::table('tenants')->where('id', $w->tenant)->update(['limits_confirmed_at' => null]);
    Http::provider($w, 'POST', '/v1/checkout-sessions', sessionBody(), 'k')->assertJsonPath('code', 'LIMITS_NOT_CONFIRMED');
    DB::table('tenants')->where('id', $w->tenant)->update(['limits_confirmed_at' => now()]);
    Http::provider($w, 'POST', '/v1/checkout-sessions', sessionBody('125000.01'), 'k2')->assertStatus(422)->assertJsonPath('code', 'LIMIT_EXCEEDED');
    Http::provider($w, 'POST', '/v1/checkout-sessions', sessionBody('99.99'), 'k3')->assertStatus(422);
    Http::provider($w, 'POST', '/v1/checkout-sessions', sessionBody('125000.00'), 'k4')->assertStatus(201);
});

it('changes keys with an overlap', function (): void {
    $w = World::make();
    $agent = $w->agent();
    $d = $w->deposit();
    $new = app(Credentials::class)->issue($w->integration, (int) $w->credential->id);
    Http::provider($w, 'GET', '/v1/health')->assertOk();
    DB::table('api_credentials')->where('id', $w->credential->id)->update(['overlap_until' => now()->subSecond()]);
    Http::provider($w, 'GET', '/v1/health')->assertStatus(401);
    $w->credential = T::q('api_credentials')->where('public_key_id', $new['key_id'])->first();
    // The new key still sees what the old one started.
    Http::provider($w, 'GET', '/v1/transactions/'.$d->reference)->assertOk();
    expect($agent)->toBeInt();
});

it('lists finished work and seals each day', function (): void {
    $w = World::make();
    $a = $w->agent('50000.00');
    $refs = [];
    foreach (['1000.00', '2000.00', '3000.00'] as $x) {
        $d = $w->paid($x);
        app(Deposits::class)->confirm($d->reference, null, $a);
        $refs[] = $d->reference;
    }
    $wd = $w->processing('700.00');
    app(Withdrawals::class)->claimPayout($a, $wd->reference, (int) $wd->assignment_version, 'OUT12345', null);
    $refs[] = $wd->reference;
    $from = rawurlencode(now()->subHour()->toIso8601ZuluString());
    $seen = [];
    $cursor = '';
    do {
        $r = Http::provider($w, 'GET', "/v1/transactions?finalized_from=$from&limit=2".$cursor)->assertOk();
        array_push($seen, ...array_column($r->json('data'), 'public_ref'));
        $cursor = '&cursor='.rawurlencode((string) $r->json('meta.next_cursor'));
    } while ($r->json('meta.has_more'));
    expect($seen)->toBe($refs);
    $day = Settings::capDay();
    $s = Http::provider($w, 'GET', "/v1/statements/$day")->assertOk();
    expect($s->json('totals.deposits.confirmed_amount'))->toBe('6000.00')->and($s->json('totals.withdrawals.confirmed_amount'))->toBe('700.00')->and($s->json('row_count'))->toBe(4)->and($s->json('closed'))->toBeFalse();
    expect(Http::provider($w, 'GET', "/v1/statements/$day")->json('digest'))->toBe($s->json('digest'));
    Http::provider($w, 'GET', '/v1/statements/2999-01-01')->assertStatus(422);
    $w->assertSound();
});

it('sends signed webhooks, tries again and stops a dead address', function (): void {
    $w = World::make();
    $a = $w->agent();
    $made = app(Webhooks::class)->register($w->integration, 'https://bet.example/hook', []);
    $sent = [];
    $answer = 200;
    Net::fake(function ($r) use (&$sent, &$answer) {
        $sent[] = $r;

        return Net::response('x', $answer);
    });
    $d = $w->paid();
    app(Deposits::class)->confirm($d->reference, null, $a);
    $types = array_map(fn ($r) => $r->data()['event_type'], $sent);
    expect($types)->toBe(['deposit.awaiting_payment', 'deposit.payment_submitted', 'deposit.confirmed']);
    $last = end($sent);
    expect($last->header('X-Signature')[0])->toBe(hash_hmac('sha256', $last->header('X-Timestamp')[0].'.'.$last->body(), $made['secret']));

    $answer = 500;
    app(Webhooks::class)->redeliver($last->data()['event_id']);
    $row = T::q('webhook_deliveries')->orderByDesc('id')->first();
    expect($row->final_state)->toBe('PENDING')->and((int) $row->attempt_no)->toBe(3)->and(count($sent))->toBe(4);
    DB::table('webhook_endpoints')->where('id', $made['endpoint']->id)->update(['consecutive_failures' => 29]);
    app(Webhooks::class)->redeliver($last->data()['event_id']);
    expect(T::find('webhook_endpoints', (int) $made['endpoint']->id)->active)->toBeFalse();
});

it('believes only signed messages from the betting site, once', function (): void {
    $w = World::make();
    $a = $w->agent();
    ['public_ref' => $ref, 'secret' => $secret] = app(Callbacks::class)->newSecret($w->integration);
    $d = $w->paid('1500.00');
    app(Deposits::class)->confirm($d->reference, null, $a);
    $body = fn (array $over = []) => ['provider_event_ref' => 'EV-1', 'event_type' => 'player_credit.reversed', 'data' => $over + ['our_reference' => $d->reference, 'amount' => '1500.00', 'currency' => 'ETB', 'reason_code' => 'CHARGEBACK']];
    Http::callback($w, $ref, 'wrong', $body())->assertStatus(401);
    Http::callback($w, $ref, $secret, $body(), time() - 1000)->assertStatus(400);
    expect(T::q('inbound_provider_callbacks')->count())->toBe(0);
    Http::callback($w, $ref, $secret, ['provider_event_ref' => 'EV-0'] + $body(['amount' => '1.00']))->assertOk();
    expect(T::q('inbound_provider_callbacks')->value('processing_result'))->toBe('MISMATCH')->and(T::find('deposit_requests', (int) $d->id)->provider_reversal_status)->toBe('NONE');
    Http::callback($w, $ref, $secret, $body())->assertOk()->assertJsonPath('result', 'ACCEPTED');
    Http::callback($w, $ref, $secret, $body())->assertOk()->assertJsonPath('result', 'DUPLICATE');
    $now = T::find('deposit_requests', (int) $d->id);
    // The deposit stays confirmed and the ledger is untouched; people decide.
    expect($now->provider_reversal_status)->toBe('REPORTED')->and($now->status)->toBe('CONFIRMED')->and($w->money($a)['balance'])->toBe('8500.00');
});
