<?php

declare(strict_types=1);

use App\Kernel\Errors\DomainError;
use App\Kernel\Money\Money;
use App\Kernel\Security\SecretStore;
use App\Kernel\Tenancy\T;
use App\Modules\Checkout\CheckoutSessions;
use App\Modules\Checkout\Credentials;
use App\Modules\Deposits\Deposits;
use App\Modules\ManualDeposits\ManualDeposits;
use App\Modules\Providers\Fake\FakeProviderAdapter;
use App\Modules\Providers\Setup;
use App\Modules\Providers\Standard\ResultMessages;
use App\Modules\Providers\Standard\StandardAdapter;
use App\Modules\Providers\Standard\TestSite;
use App\Modules\Recovery\Sweeps;
use App\Modules\Sandbox\Sandbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http as Net;
use Illuminate\Support\Str;
use Tests\Http;
use Tests\World;

/** A test company on the standard connection: its betting site changes the balance itself and is told the result. */
function standard(): World
{
    $w = World::make();
    DB::table('tenants')->where('id', $w->tenant)->update(['is_demo' => 't']);
    $w->integration = app(Setup::class)->connect('STANDARD', 'SANDBOX')['id'];
    $key = app(Credentials::class)->issue($w->integration);
    $w->credential = T::byRef('api_credentials', $key['key_id'], 'public_key_id');
    T::put('iframe_allowed_origins', ['origin' => 'https://bet.example']);
    FakeProviderAdapter::wallet($w->integration, $w->playerId, 'Abebe Kebede', '5000.00');

    return $w;
}

/** @return array<string, mixed> */
function order(World $w, string $order, string $direction = 'DEPOSIT', string $amount = '1000.00', array $more = []): array
{
    if ($direction === 'WITHDRAWAL') {
        expect(TestSite::take($w->integration, $w->playerId, Money::parse($amount, 'ETB'), $order))->toBeTrue();
    }

    return Http::provider($w, 'POST', '/v1/checkout-sessions', $more + ['direction' => $direction, 'player' => ['provider_player_id' => $w->playerId, 'display_name' => 'Abebe Kebede'], 'amount_policy' => ['type' => 'FIXED', 'amount' => etb($amount)],
        'provider_intent_reference' => $order, 'return_url' => 'https://bet.example/cashier?order='.$order, 'return_context' => ['desk' => 'web']], (string) Str::uuid())->assertStatus(201)->json('session');
}

/** @return array<string, mixed>|null */
function told(World $w, string $order): ?array
{
    return Http::provider($w, 'GET', '/v1/orders?provider_intent_reference='.$order)->assertOk()->json('result_message');
}

const BANK = ['method' => 'TELEBIRR', 'number' => '0912345678', 'holder' => 'Abebe Kebede', 'details_checked' => true];

it('tells the site about a deposit, and the site adds the balance one time', function (): void {
    $w = standard();
    $agent = $w->agent();
    $t = order($w, 'A-1')['token'];
    Http::player($w, $t, 'GET', '/session')->assertOk()->assertJsonPath('data.player_id', $w->playerId)->assertJsonPath('data.order_number', 'A-1')->assertJsonPath('data.site_keeps_balance', true)
        ->assertJsonPath('data.return_url', 'https://bet.example/cashier?order=A-1')->assertJsonPath('data.direct_open', true)->assertJsonPath('data.proof', ['code' => true, 'picture' => 'MAY']);
    $ref = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->assertStatus(201)->json('data.reference');
    Http::player($w, $t, 'POST', '/deposits/payment', ['reference' => 'BANK-0001'])->assertOk();
    expect(told($w, 'A-1'))->toBeNull();
    Http::agent($w, $agent, 'POST', "/deposits/$ref/confirm", ['verified' => true, 'amount' => etb('900.00')])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    $m = told($w, 'A-1');
    expect($m)->toMatchArray(['type' => 'deposit.result', 'result' => 'SUCCESS', 'reason' => null, 'provider_intent_reference' => 'A-1', 'reference' => $ref, 'player_id' => $w->playerId, 'requested_amount' => etb('1000.00'), 'final_amount' => etb('900.00'), 'method' => 'TELEBIRR', 'return_context' => ['desk' => 'web']])
        ->and($m['delivery']['state'])->toBe('ACCEPTED')
        ->and($w->wallet()->balance)->toBe('5900.00')
        ->and($w->money($agent)['balance'])->toBe('9100.00');
});

it('repeats the same message until the site answers, and the money moves once', function (): void {
    $w = standard();
    $agent = $w->agent();
    foreach (['41' => 1, '42' => 2] as $cents => $lost) {
        $t = order($w, "B-$cents", 'DEPOSIT', "100.$cents")['token'];
        $ref = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
        Http::player($w, $t, 'POST', '/deposits/payment', ['reference' => "BANK-B$cents"])->assertOk();
        Http::agent($w, $agent, 'POST', "/deposits/$ref/confirm", ['verified' => true])->assertOk();
        $first = told($w, "B-$cents");
        expect($first['delivery'])->toMatchArray(['state' => 'TRYING', 'attempts' => 1]);
        for ($i = 0; $i < $lost; $i++) {
            $w->dueNow(T::byRef('deposit_requests', $ref));
            app(Sweeps::class)->minute();
        }
        $last = told($w, "B-$cents");
        expect($last['delivery'])->toMatchArray(['state' => 'ACCEPTED', 'attempts' => $lost + 1])->and($last['message_id'])->toBe($first['message_id'])
            ->and($w->status(T::byRef('deposit_requests', $ref)))->toBe('CONFIRMED');
    }
    expect($w->wallet()->balance)->toBe('5200.83')->and($w->money($agent)['balance'])->toBe('9799.17');
});

it('lets the site refuse a deposit, and warns', function (): void {
    $w = standard();
    $agent = $w->agent();
    $t = order($w, 'C-1', 'DEPOSIT', '100.43')['token'];
    $ref = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
    Http::player($w, $t, 'POST', '/deposits/payment', ['reference' => 'BANK-C1'])->assertOk();
    Http::agent($w, $agent, 'POST', "/deposits/$ref/confirm", ['verified' => true])->assertOk();
    expect($w->status(T::byRef('deposit_requests', $ref)))->toBe('FAILED_PROVIDER')->and(told($w, 'C-1')['delivery'])->toMatchArray(['state' => 'REFUSED', 'answer' => 'SITE_REFUSED:PLAYER_BLOCKED'])
        ->and($w->money($agent)['balance'])->toBe('10000.00')->and($w->wallet()->balance)->toBe('5000.00')
        ->and(DB::table('ops_alerts')->where(['tenant_id' => $w->tenant, 'code' => 'result_refused', 'severity' => 'P1'])->count())->toBe(1);
});

it('tells why a deposit ended without money', function (): void {
    $w = standard();
    $t = order($w, 'D-1')['token'];
    Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->assertJsonPath('data.ended_because', 'NO_AGENT');
    expect(told($w, 'D-1'))->toMatchArray(['result' => 'FAILED', 'reason' => 'NO_AGENT', 'final_amount' => null]);
    $agent = $w->agent();
    $t = order($w, 'D-2')['token'];
    $ref = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
    Http::player($w, $t, 'POST', '/deposits/payment', ['reference' => 'BANK-D2'])->assertOk();
    Http::agent($w, $agent, 'POST', "/deposits/$ref/payment-not-found", ['note' => null])->assertOk();
    expect(told($w, 'D-2'))->toMatchArray(['result' => 'FAILED', 'reason' => 'PAYMENT_NOT_FOUND']);
    $t = order($w, 'D-3')['token'];
    $ref = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
    app(Deposits::class)->expire((int) T::byRef('deposit_requests', $ref)->id, 'test', true);
    expect(told($w, 'D-3'))->toMatchArray(['result' => 'EXPIRED', 'reason' => 'NOT_PAID']);
    expect($w->wallet()->balance)->toBe('5000.00');
});

it('pays a withdrawal on our page after the site took the balance', function (): void {
    $w = standard();
    $agent = $w->agent();
    $t = order($w, 'E-1', 'WITHDRAWAL', '700.00')['token'];
    expect($w->wallet()->balance)->toBe('4300.00');
    $x = Http::player($w, $t, 'POST', '/withdrawals', BANK)->assertStatus(201)->json('data');
    $v = Http::agent($w, $agent, 'GET', '/withdrawals/'.$x['reference'])->json('data.assignment_version');
    Http::agent($w, $agent, 'POST', '/withdrawals/'.$x['reference'].'/start', ['assignment_version' => $v])->assertOk();
    Http::agent($w, $agent, 'POST', '/withdrawals/'.$x['reference'].'/claim', ['assignment_version' => $v, 'payout_reference' => 'PAY-E1'])->assertOk()->assertJsonPath('data.status', 'CONFIRMED');
    expect(told($w, 'E-1'))->toMatchArray(['type' => 'withdrawal.result', 'result' => 'SUCCESS', 'final_amount' => etb('700.00')])
        ->and($w->wallet()->balance)->toBe('4300.00')->and($w->money($agent)['balance'])->toBe('10700.00');
});

it('gives the balance back when the player leaves, cancels, or the time is over', function (): void {
    $w = standard();
    $w->agent();
    $s = order($w, 'F-1', 'WITHDRAWAL', '300.00');
    Http::player($w, $s['token'], 'POST', '/close', [])->assertOk()->assertJsonPath('data.status', 'REVOKED');
    Http::player($w, $s['token'], 'POST', '/withdrawals', BANK)->assertStatus(401);
    // Loading the page again still tells the player what happened.
    Http::player($w, $s['token'], 'GET', '/session')->assertOk()->assertJsonPath('data.closed_by', 'PLAYER');
    expect(told($w, 'F-1'))->toMatchArray(['result' => 'CANCELLED', 'reason' => 'PLAYER_LEFT', 'reference' => null, 'session_ref' => $s['token_ref']])->and($w->wallet()->balance)->toBe('5000.00');

    $s = order($w, 'F-2', 'WITHDRAWAL', '300.00');
    expect(strtotime($s['expires_at']) - time())->toBeLessThanOrEqual(900);
    T::q('checkout_sessions')->where('token_ref', $s['token_ref'])->update(['expires_at' => DB::raw("now() - interval '1 second'")]);
    expect($w->wallet()->balance)->toBe('4700.00');
    app(Sweeps::class)->minute();
    expect(told($w, 'F-2'))->toMatchArray(['result' => 'EXPIRED', 'reason' => 'NOT_STARTED'])->and($w->wallet()->balance)->toBe('5000.00');

    $s = order($w, 'F-3', 'WITHDRAWAL', '300.00');
    Http::player($w, $s['token'], 'POST', '/withdrawals', BANK)->assertStatus(201)->assertJsonPath('data.cancellable', true);
    Http::player($w, $s['token'], 'POST', '/withdrawals/cancel', [])->assertOk()->assertJsonPath('data.ended_because', 'PLAYER');
    expect(told($w, 'F-3'))->toMatchArray(['result' => 'CANCELLED', 'reason' => 'PLAYER_CANCELLED'])->and($w->wallet()->balance)->toBe('5000.00');

    $s = order($w, 'F-4', 'WITHDRAWAL', '300.00');
    Http::provider($w, 'POST', '/v1/checkout-sessions/'.$s['token_ref'].'/revoke')->assertOk()->assertJsonPath('status', 'REVOKED')->assertJsonPath('result_message.reason', 'CLOSED_BY_SITE');
    $s = order($w, 'F-5', 'WITHDRAWAL', '300.00');
    app(Credentials::class)->revoke((int) $w->credential->id);
    expect(ResultMessages::last(T::byRef('checkout_sessions', $s['token_ref'], 'token_ref')))->toMatchArray(['result' => 'CANCELLED', 'reason' => 'KEY_STOPPED'])->and($w->wallet()->balance)->toBe('5000.00');
});

it('takes a withdrawal from the own form of the site', function (): void {
    $w = standard();
    $agent = $w->agent();
    $body = ['provider_intent_reference' => 'G-1', 'player' => ['provider_player_id' => $w->playerId], 'amount' => etb('400.00'), 'method' => 'TELEBIRR', 'destination' => ['account_number' => '0912345678', 'account_holder' => 'Abebe Kebede']];
    Http::provider($w, 'POST', '/v1/withdrawals', ['destination' => ['account_number' => '12', 'account_holder' => 'Abebe Kebede']] + $body, 'g0')->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    // A refused request leaves nothing behind, so the order number is still free.
    expect(app(CheckoutSessions::class)->ofOrder($w->integration, 'G-1'))->toBeNull();
    $r = Http::provider($w, 'POST', '/v1/withdrawals', $body, 'g1')->assertStatus(201)->assertJsonPath('provider_intent_reference', 'G-1')->json();
    $ref = $r['transaction']['public_ref'];
    // The same order again, even with another key for repeats, never pays twice.
    expect(Http::provider($w, 'POST', '/v1/withdrawals', $body, 'g2')->assertStatus(201)->json('transaction.public_ref'))->toBe($ref);
    Http::provider($w, 'POST', '/v1/withdrawals', ['amount' => etb('500.00')] + $body, 'g3')->assertStatus(409)->assertJsonPath('code', 'EXTERNAL_REFERENCE_ALREADY_USED');
    expect(T::q('withdrawal_requests')->count())->toBe(1);
    expect(json_encode(Http::agent($w, $agent, 'GET', "/withdrawals/$ref")->assertOk()->json('data.destination')))->toContain('0912345678');
    // Nobody can read the bank account in the log.
    expect(DB::table('api_logs')->where('tenant_id', $w->tenant)->where('request', 'like', '%0912345678%')->count())->toBe(0);
    Http::provider($w, 'POST', "/v1/withdrawals/$ref/cancel")->assertOk()->assertJsonPath('transaction.status', 'CANCELLED')->assertJsonPath('result_message.result', 'CANCELLED');
    Http::provider($w, 'POST', "/v1/withdrawals/$ref/cancel")->assertStatus(409);
    $ref = Http::provider($w, 'POST', '/v1/withdrawals', ['provider_intent_reference' => 'G-2'] + $body, 'g4')->json('transaction.public_ref');
    $v = Http::agent($w, $agent, 'GET', "/withdrawals/$ref")->json('data.assignment_version');
    Http::agent($w, $agent, 'POST', "/withdrawals/$ref/start", ['assignment_version' => $v])->assertOk();
    Http::provider($w, 'POST', "/v1/withdrawals/$ref/cancel")->assertStatus(409);
});

it('keeps the own form for the standard connection', function (): void {
    $w = World::make();
    Http::provider($w, 'POST', '/v1/withdrawals', ['provider_intent_reference' => 'H-1', 'player' => ['provider_player_id' => 'P'], 'amount' => etb('400.00'), 'method' => 'TELEBIRR', 'destination' => ['account_number' => '0912345678', 'account_holder' => 'Abebe Kebede']], 'h1')->assertStatus(403);
});

it('wants an order number, a fixed withdrawal amount and a saved website', function (): void {
    $w = standard();
    $w->agent();
    $body = ['direction' => 'WITHDRAWAL', 'player' => ['provider_player_id' => $w->playerId], 'amount_policy' => ['type' => 'FIXED', 'amount' => etb('400.00')]];
    Http::provider($w, 'POST', '/v1/checkout-sessions', $body, 'i1')->assertStatus(422)->assertJsonPath('fields.provider_intent_reference', 'REQUIRED');
    Http::provider($w, 'POST', '/v1/checkout-sessions', ['amount_policy' => ['type' => 'RANGE', 'min' => etb('100.00'), 'max' => etb('400.00')], 'provider_intent_reference' => 'I-2'] + $body, 'i2')->assertStatus(422);
    foreach (['https://evil.example/x' => 'WEBSITE_NOT_SAVED', 'javascript:alert(1)' => 'FORMAT', 'https://bet.example@evil.example/' => 'FORMAT'] as $url => $why) {
        Http::provider($w, 'POST', '/v1/checkout-sessions', ['return_url' => $url, 'provider_intent_reference' => 'I-3'] + $body, 'i3'.md5($url))->assertStatus(422)->assertJsonPath('fields.return_url', $why);
    }
});

it('lists banks and limits', function (): void {
    $w = standard();
    $w->agent();
    $m = Http::provider($w, 'GET', '/v1/methods?direction=DEPOSIT')->assertOk()->assertJsonPath('currency', 'ETB')->json('methods');
    expect($m)->toHaveCount(15)->and(array_column(array_filter($m, fn (array $x): bool => $x['available']), 'code'))->toBe(['TELEBIRR']);
    expect(array_filter(Http::provider($w, 'GET', '/v1/methods?direction=WITHDRAWAL')->json('methods'), fn (array $x): bool => $x['available']))->toHaveCount(15);
    Http::provider($w, 'GET', '/v1/orders?provider_intent_reference=UNKNOWN')->assertNotFound();
});

it('searches a missing payment: the agent finds it and the player gets it', function (): void {
    $w = standard();
    $agent = $w->agent();
    $w->feature('manual_deposits', $agent);
    $t = order($w, 'J-1')['token'];
    $ref = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
    Http::provider($w, 'POST', '/v1/payment-searches', ['provider_intent_reference' => 'J-1', 'external_reference' => 'FT-J1'], 'j0')->assertStatus(409);
    app(Deposits::class)->expire((int) T::byRef('deposit_requests', $ref)->id, 'test', true);
    Http::provider($w, 'POST', '/v1/payment-searches', ['provider_intent_reference' => 'J-1'], 'j1')->assertStatus(422);
    $png = base64_encode((string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $p = Http::provider($w, 'POST', '/v1/payment-searches', ['provider_intent_reference' => 'J-1', 'external_reference' => 'FT-J1', 'pictures' => [$png]], 'j2')->assertStatus(201)->assertJsonPath('status', 'OPEN')->json('reference');
    expect(Http::provider($w, 'POST', '/v1/payment-searches', ['provider_intent_reference' => 'J-1', 'external_reference' => 'FT-J1'], 'j3')->json('reference'))->toBe($p);
    $row = Http::agent($w, $agent, 'GET', '/payment-searches?show=open')->assertOk()->assertJsonPath('data.0.reference', $p)->assertJsonPath('data.0.bank_reference', 'FT-J1')->json('data.0');
    expect($row['pictures'])->toHaveCount(1)->and(Http::agent($w, $agent, 'GET', '/sync')->json('data.waiting.searches'))->toBe(1);
    $other = $w->agent();
    expect(Http::agent($w, $other, 'GET', '/payment-searches')->json('data'))->toBe([]);
    Http::agent($w, $other, 'POST', "/payment-searches/$p/not-here", ['note' => null])->assertNotFound();
    // The agent never types the player's number: it comes from the earlier deposit.
    Http::agent($w, $agent, 'POST', '/manual-deposits/lookup', ['deposit' => $ref])->assertOk()->assertJsonMissing(['player_id' => $w->playerId]);
    Http::agent($w, $other, 'POST', '/manual-deposits/lookup', ['deposit' => $ref])->assertStatus(403);
    $m = Http::agent($w, $agent, 'POST', '/manual-deposits', ['player_id' => null, 'amount' => etb('1000.00'), 'method' => 'TELEBIRR', 'external_reference' => 'FT-J1', 'reason_code' => 'LATE_PAYMENT', 'related_deposit_ref' => $ref])->assertStatus(201)->json('data.reference');
    Http::agent($w, $agent, 'POST', "/manual-deposits/$m/submit")->assertOk();
    Http::provider($w, 'GET', "/v1/payment-searches/$p")->assertOk()->assertJsonPath('status', 'FOUND')->assertJsonPath('found.public_ref', $m);
    expect(told($w, 'J-1'))->toMatchArray(['type' => 'deposit.result', 'result' => 'SUCCESS', 'reason' => 'ADDED_BY_HAND', 'reference' => $m, 'related_reference' => $ref, 'search_reference' => $p, 'final_amount' => etb('1000.00')])
        ->and($w->wallet()->balance)->toBe('6000.00')->and($w->money($agent)['balance'])->toBe('9000.00');
    Http::provider($w, 'POST', '/v1/payment-searches', ['provider_intent_reference' => 'J-1', 'external_reference' => 'FT-J1'], 'j4')->assertStatus(409);
});

it('searches a missing payment: only staff can say that it is not there', function (): void {
    $w = standard();
    $agent = $w->agent();
    $t = order($w, 'K-1')['token'];
    $ref = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
    app(Deposits::class)->expire((int) T::byRef('deposit_requests', $ref)->id, 'test', true);
    $p = Http::provider($w, 'POST', '/v1/payment-searches', ['reference' => $ref, 'external_reference' => 'FT-K1', 'note' => 'player is angry'], 'k1')->assertStatus(201)->json('reference');
    Http::agent($w, $agent, 'POST', "/payment-searches/$p/not-here", ['note' => 'nothing'])->assertOk();
    Http::provider($w, 'GET', "/v1/payment-searches/$p")->assertJsonPath('status', 'OPEN');
    expect(told($w, 'K-1'))->toMatchArray(['type' => 'deposit.result', 'result' => 'EXPIRED']);
    Http::staff($w, 'OWN', 'GET', '/payment-searches?status=open')->assertOk()->assertJsonPath('data.0.agent_note', 'nothing');
    Http::staff($w, 'OWN', 'POST', "/payment-searches/$p/not-found", ['reason' => 'asked the bank too'])->assertOk()->assertJsonPath('data.status', 'NOT_FOUND');
    $last = T::q('provider_operations')->where('transaction_ref', $p)->first();
    expect(ResultMessages::for($last))->toMatchArray(['type' => 'payment_search.result', 'result' => 'FAILED', 'provider_intent_reference' => 'K-1', 'related_reference' => $ref])->and($last->status)->toBe('SUCCESS');
});

it('asks the player for a code, a picture, or both', function (): void {
    $w = standard();
    $agent = $w->agent();
    $v = Http::staff($w, 'OWN', 'GET', '/settings')->json('data.version');
    $set = fn (int $v, bool $code, bool $picture) => Http::staff($w, 'OWN', 'POST', '/settings/groups/financial', ['version' => $v, 'values' => ['deposit_code_required' => $code, 'deposit_picture_required' => $picture]]);
    $set($v, false, false)->assertStatus(422)->assertJsonPath('fields.deposit_code_required', 'ONE_NEEDED');
    $set($v, false, true)->assertOk();
    $picture = function (string $order, string $code) use ($w, $agent): string {
        $s = order($w, $order);
        Http::player($w, $s['token'], 'GET', '/session')->assertJsonPath('data.proof', ['code' => false, 'picture' => 'MUST']);
        $ref = Http::player($w, $s['token'], 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
        Http::player($w, $s['token'], 'POST', '/deposits/payment', ['reference' => null, 'proof_upload_id' => null])->assertStatus(422)->assertJsonPath('fields.proof_upload_id', 'REQUIRED');
        $id = (int) T::byRef('checkout_sessions', $s['token_ref'], 'token_ref')->id;
        $file = T::insert('files', ['public_ref' => 'F-'.Str::random(20), 'class' => 'DEPOSIT_PROOF', 'owner_realm' => 'PLAYER', 'owner_id' => $id, 'object_key' => 'x/'.Str::random(8), 'mime' => 'image/png', 'size_bytes' => 10, 'digest' => hash('sha256', $order), 'status' => 'AVAILABLE']);
        Http::player($w, $s['token'], 'POST', '/deposits/payment', ['reference' => null, 'proof_upload_id' => T::find('files', $file)->public_ref])->assertOk()->assertJsonPath('data.status', 'PAYMENT_SUBMITTED');
        // The agent reads the code from the picture, so one payment still counts one time.
        Http::agent($w, $agent, 'POST', "/deposits/$ref/confirm", ['verified' => true])->assertStatus(422)->assertJsonPath('fields.bank_reference', 'REQUIRED');

        return $ref;
    };
    $one = $picture('L-1', 'PIC-1');
    Http::agent($w, $agent, 'POST', "/deposits/$one/confirm", ['verified' => true, 'bank_reference' => 'PIC-1'])->assertOk()->assertJsonPath('data.status', 'CONFIRMED')->assertJsonPath('data.payment_reference', 'PIC-1');
    $two = $picture('L-2', 'PIC-1');
    Http::agent($w, $agent, 'POST', "/deposits/$two/confirm", ['verified' => true, 'bank_reference' => 'pic-1'])->assertStatus(409)->assertJsonPath('code', 'EXTERNAL_REFERENCE_ALREADY_USED');
    expect($w->status(T::byRef('deposit_requests', $two)))->toBe('PAYMENT_SUBMITTED');
});

it('saves an address for results only when the server there checks signatures', function (): void {
    $w = standard();
    $url = 'https://203.0.113.9/lalapay';
    $secret = app(SecretStore::class)->get(T::json(T::find('tenant_provider_integrations', $w->integration)->endpoint_config)['result_secret_ref']);
    $say = 'careful';
    Net::fake(['*' => function ($r) use (&$say, $secret) {
        $good = hash_equals(hash_hmac('sha256', $r->header('X-Timestamp')[0].'.'.$r->body(), $secret), $r->header('X-Signature')[0]);

        return match ($say) {
            'careful' => $good ? Net::response(['status' => 'OK']) : Net::response(['status' => 'ERROR'], 401), 'trusting' => Net::response(['status' => 'OK']), default => Net::response('hello')
        };
    }]);
    $set = fn (?string $u) => Http::staff($w, 'ADM', 'POST', "/integrations/$w->integration/result-address", ['url' => $u]);
    $set('http://203.0.113.9/x')->assertStatus(422)->assertJsonPath('fields.url', 'HTTPS');
    $say = 'trusting';
    $set($url)->assertStatus(422)->assertJsonPath('fields.url', 'SIGNATURE_NOT_CHECKED');
    $say = 'nothing';
    $set($url)->assertStatus(422)->assertJsonPath('fields.url', 'NOT_OK');
    $say = 'careful';
    $set($url)->assertOk();
    $mine = fn () => collect(Http::staff($w, 'ADM', 'GET', '/integrations')->assertOk()->json('data.integrations'))->firstWhere('id', $w->integration);
    expect($mine()['results'])->toBe(['url' => $url, 'trying' => 0]);
    $new = Http::staff($w, 'ADM', 'POST', "/integrations/$w->integration/result-secret")->assertStatus(201)->json('data.secret');
    expect($new)->toStartWith('res_')->and($new)->not->toBe($secret)->and(json_encode($mine()))->not->toContain('res_');
    $set(null)->assertOk();
    expect($mine()['results']['url'])->toBeNull();
});

it('understands only a clear yes and a clear no', function (int $status, string $body, string $kind, ?string $code): void {
    $r = StandardAdapter::understand($status, $body, 'msg_1');
    expect($r->kind)->toBe($kind)->and($r->code)->toBe($code);
})->with([[200, '{"status":"OK"}', 'SUCCESS', null], [200, '{"status":"ok","transaction_id":"T-9"}', 'SUCCESS', null], [200, '{"status":"REFUSED","reason":"player blocked!"}', 'FAILED', 'SITE_REFUSED:PLAYERBLOCKED'], [200, 'OK', 'AMBIGUOUS', 'ANSWER_NOT_UNDERSTOOD'],
    [200, '{"success":true}', 'AMBIGUOUS', 'ANSWER_NOT_UNDERSTOOD'], [500, '{"status":"OK"}', 'AMBIGUOUS', 'HTTP_500'], [0, '', 'AMBIGUOUS', 'NO_ANSWER']]);

it('shows the result messages in the office and sends one again', function (): void {
    $w = standard();
    $agent = $w->agent();
    $t = order($w, 'M-1', 'DEPOSIT', '100.42')['token'];
    $ref = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
    Http::player($w, $t, 'POST', '/deposits/payment', ['reference' => 'BANK-M1'])->assertOk();
    Http::agent($w, $agent, 'POST', "/deposits/$ref/confirm", ['verified' => true])->assertOk();
    $on = "/integrations/$w->integration/results";
    $id = Http::staff($w, 'ADM', 'GET', "$on?state=TRYING")->assertOk()->assertJsonPath('data.0.message.provider_intent_reference', 'M-1')->assertJsonPath('data.0.delivery.answer', 'HTTP_503')->json('data.0.id');
    Http::staff($w, 'ADM', 'POST', "$on/$id/again")->assertOk()->assertJsonPath('data.state', 'TRYING');
    Http::staff($w, 'ADM', 'POST', "$on/$id/again")->assertOk()->assertJsonPath('data.state', 'ACCEPTED');
    Http::staff($w, 'ADM', 'POST', "$on/$id/again")->assertStatus(409);
    Http::staff($w, 'OWN', 'GET', '/support/search?q=M-1')->assertOk()->assertJsonPath('data.deposits.0.reference', $ref);
});

it('sends a refused message about an order without money again', function (): void {
    $w = standard();
    $w->agent();
    $s = order($w, 'N-1', 'WITHDRAWAL', '300.00');
    Http::player($w, $s['token'], 'POST', '/close', [])->assertOk();
    $op = T::q('provider_operations')->where('transaction_ref', $s['token_ref'])->first();
    $again = fn () => Http::staff($w, 'ADM', 'POST', "/integrations/$w->integration/results/$op->id/again");
    $again()->assertStatus(409);
    T::q('provider_operations')->where('id', $op->id)->update(['status' => 'FAILED', 'failure_code' => 'SITE_REFUSED:BUG']);
    Http::staff($w, 'ADM', 'GET', "/integrations/$w->integration/results?state=REFUSED")->assertJsonPath('data.0.can_send_again', true);
    $again()->assertOk()->assertJsonPath('data.state', 'ACCEPTED');
    expect($w->wallet()->balance)->toBe('5000.00');
});

it('shows the orders of a stopped key to the next key of the same site', function (): void {
    $w = standard();
    $w->agent();
    $body = ['provider_intent_reference' => 'O-1', 'player' => ['provider_player_id' => $w->playerId], 'amount' => etb('400.00'), 'method' => 'TELEBIRR', 'destination' => ['account_number' => '0912345678', 'account_holder' => 'Abebe Kebede']];
    $ref = Http::provider($w, 'POST', '/v1/withdrawals', $body, 'o1')->assertStatus(201)->json('transaction.public_ref');
    app(Credentials::class)->revoke((int) $w->credential->id);
    $w->credential = T::byRef('api_credentials', app(Credentials::class)->issue($w->integration)['key_id'], 'public_key_id');
    Http::provider($w, 'GET', '/v1/orders?provider_intent_reference=O-1')->assertOk()->assertJsonPath('transaction.public_ref', $ref);
    Http::provider($w, 'GET', "/v1/transactions/$ref")->assertOk();
    expect(Http::provider($w, 'POST', '/v1/withdrawals', $body, 'o1')->assertStatus(201)->json('transaction.public_ref'))->toBe($ref);
    Http::provider($w, 'POST', "/v1/withdrawals/$ref/cancel")->assertOk();
});

it('pauses new orders for a minute only when the site does not answer', function (): void {
    $w = standard();
    $w->agent();
    $set = fn (string $ago) => T::q('tenant_provider_integrations')->where('id', $w->integration)->update(['circuit_state' => 'OPEN', 'circuit_opened_at' => DB::raw("now() - interval '$ago'")]);
    $body = ['direction' => 'DEPOSIT', 'player' => ['provider_player_id' => $w->playerId], 'amount_policy' => ['type' => 'FIXED', 'amount' => etb('400.00')], 'provider_intent_reference' => 'Q-1'];
    $set('5 seconds');
    Http::provider($w, 'POST', '/v1/checkout-sessions', $body, 'q1')->assertStatus(503)->assertJsonPath('code', 'PROVIDER_UNAVAILABLE');
    $set('2 minutes');
    $s = Http::provider($w, 'POST', '/v1/checkout-sessions', $body, 'q1')->assertStatus(201)->json('session');
    Http::player($w, $s['token'], 'POST', '/close', [])->assertOk();
    // The site answered, so everything is normal again.
    expect(T::find('tenant_provider_integrations', $w->integration)->circuit_state)->toBe('CLOSED');
});

it('never says "not there" while the found money is on its way', function (): void {
    $w = standard();
    $agent = $w->agent();
    $w->feature('manual_deposits', $agent);
    $t = order($w, 'R-1')['token'];
    $ref = Http::player($w, $t, 'POST', '/deposits', ['method' => 'TELEBIRR'])->json('data.reference');
    app(Deposits::class)->expire((int) T::byRef('deposit_requests', $ref)->id, 'test', true);
    $p = Http::provider($w, 'POST', '/v1/payment-searches', ['reference' => $ref, 'external_reference' => 'FT-R1'], 'r1')->assertStatus(201)->json('reference');
    Http::staff($w, 'OWN', 'GET', '/payment-searches?status=open')->assertJsonPath('data.0.agent_may_add', true);
    $m = Http::agent($w, $agent, 'POST', '/manual-deposits', ['player_id' => null, 'amount' => etb('100.42'), 'method' => 'TELEBIRR', 'external_reference' => 'FT-R1', 'reason_code' => 'LATE_PAYMENT', 'related_deposit_ref' => $ref])->assertStatus(201)->json('data.reference');
    Http::agent($w, $agent, 'POST', "/manual-deposits/$m/submit")->assertOk();
    Http::staff($w, 'OWN', 'POST', "/payment-searches/$p/not-found", ['reason' => 'nobody saw it'])->assertStatus(409);
    for ($i = 0; $i < 2; $i++) {
        $w->dueNow((object) ['reference' => $m]);
        app(Sweeps::class)->minute();
    }
    Http::provider($w, 'GET', "/v1/payment-searches/$p")->assertOk()->assertJsonPath('status', 'FOUND');
    // This company has the older connection too. The player belongs to the one they used last.
    expect(app(ManualDeposits::class)->lookup($agent, $w->playerId)['integration_id'])->toBe($w->integration);
});

it('plays every story of the standard connection', function (string $flow, string $ends, ?string $result): void {
    $w = standard();
    $r = Http::staff($w, 'ADM', 'POST', "/integrations/$w->integration/sandbox/play", ['flow' => $flow])->assertOk()->json('data');
    for ($i = 0; $i < 3 && ($r['message']['delivery']['state'] ?? '') === 'TRYING' && $r['status'] !== $ends; $i++) {
        $w->dueNow((object) ['reference' => $r['reference']]);
        app(Sweeps::class)->minute();
        $r['status'] = T::byRef('deposit_requests', $r['reference'])->status;
    }
    expect($r['status'])->toBe($ends)->and($r['message']['result'])->toBe($result);
    // Whatever happened, the player has exactly what the messages say.
    $wallet = DB::table('sim_wallets')->where(['integration_id' => $w->integration, 'player_id' => $r['player']])->value('balance');
    $moved = ['deposit_ok' => '1001000.00', 'deposit_less' => '1000500.00', 'deposit_answer_lost' => '1001000.41', 'deposit_site_down' => '1001000.42', 'deposit_taken_back' => '1001000.00', 'withdrawal_ok' => '999500.00', 'withdrawal_own_form' => '999500.00'];
    expect($wallet)->toBe($moved[$flow] ?? '1000000.00');
})->with([['deposit_ok', 'CONFIRMED', 'SUCCESS'], ['deposit_less', 'CONFIRMED', 'SUCCESS'], ['deposit_not_found', 'PAYMENT_NOT_FOUND', 'FAILED'], ['deposit_expired', 'EXPIRED', 'EXPIRED'], ['deposit_player_leaves', 'REVOKED', 'CANCELLED'],
    ['deposit_answer_lost', 'CONFIRMED', 'SUCCESS'], ['deposit_site_down', 'CONFIRMED', 'SUCCESS'], ['deposit_refused', 'FAILED_PROVIDER', 'SUCCESS'], ['deposit_taken_back', 'CONFIRMED', 'SUCCESS'], ['payment_search', 'PAYMENT_NOT_FOUND', 'FAILED'],
    ['withdrawal_ok', 'CONFIRMED', 'SUCCESS'], ['withdrawal_own_form', 'CONFIRMED', 'SUCCESS'], ['withdrawal_other_agent', 'CANCELLED', 'FAILED'], ['withdrawal_details_wrong', 'CANCELLED', 'FAILED'], ['withdrawal_player_cancels', 'CANCELLED', 'CANCELLED'], ['withdrawal_player_leaves', 'REVOKED', 'CANCELLED'], ['withdrawal_time_over', 'EXPIRED', 'EXPIRED']]);

it('has a tested story for everything the developer can press', function (): void {
    expect(array_keys(Sandbox::STANDARD))->toHaveCount(17);
});

it('starts a live standard connection only with an address for results', function (): void {
    $w = World::make();
    $id = app(Setup::class)->connect('STANDARD', 'PRODUCTION')['id'];
    expect(fn () => app(Setup::class)->status($id, 'ENABLED', 'go live now'))->toThrow(DomainError::class)
        ->and(T::find('tenant_provider_integrations', $id)->status)->toBe('TESTING');
});
