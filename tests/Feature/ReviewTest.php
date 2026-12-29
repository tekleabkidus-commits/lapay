<?php

declare(strict_types=1);

use App\Kernel\Errors\DomainError;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\Actor;
use App\Kernel\Tenancy\Ctx;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Lifecycle;
use App\Modules\Approvals\Approvals;
use App\Modules\Callbacks\Callbacks;
use App\Modules\Deposits\Deposits;
use App\Modules\FloatLedger\LedgerCommands;
use App\Modules\Funding\FundingRequests;
use App\Modules\Identity\EmailChanged;
use App\Modules\Webhooks\SafeHttp;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Http;
use Tests\World;

/** Problems a second reader found in the finished code. Each one stays fixed. */
it('changes the email of a working agent only with a second person', function (): void {
    Mail::fake();
    $w = World::make();
    $a = $w->agent();
    T::q('agent_credentials')->where('agent_id', $a)->update(['email' => 'old@agent.test']);
    $agent = T::find('agents', $a);
    $new = 'new-'.Str::lower(Str::random(6)).'@agent.test';
    $email = fn () => T::q('agent_credentials')->where('agent_id', $a)->value('email');
    $id = Http::staff($w, 'OWN', 'POST', "/agents/$agent->public_ref/edit", ['resource_version' => (int) $agent->version, 'name' => 'New Name', 'email' => $new])->assertOk()->json('data.approval.id');
    $w->enter();
    expect($id)->toBeInt()->and($email())->toBe('old@agent.test')->and(T::find('agents', $a)->display_name)->toBe('New Name');
    Http::staff($w, 'OWN', 'POST', "/approvals/$id", ['approve' => true])->assertJsonPath('code', 'DUAL_APPROVAL_INVALID');
    $w->enter();
    $w->twoPeople(DB::table('dual_approval_requests')->find($id), 'ADM');
    $w->enter();
    expect($email())->toBe($new);
    Mail::assertQueued(EmailChanged::class, fn (EmailChanged $m): bool => $m->hasTo('old@agent.test'));
});

it('never gives a withdrawal to a second agent when the betting site took the balance back', function (bool $frozenFirst): void {
    $w = World::make();
    $w->agent('0.00');
    $x = $w->processing();
    $w->agent('0.00');
    $wd = app(Withdrawals::class);
    $w->as('RSK');
    if ($frozenFirst) {
        $wd->freeze((int) $x->id, 'STAFF', 'player called');
    }
    $wd->holdRevoked((int) $x->id, 'EVT-9');
    $row = T::find('withdrawal_requests', (int) $x->id);
    expect($row->status)->toBe('FROZEN_FOR_REVIEW')->and($row->freeze_cause)->toBe('PROVIDER_HOLD_REVOKED');
    $ask = fn (string $v) => app(Approvals::class)->request('FROZEN_EXIT', 'withdrawals.resolve_frozen_paid', 'withdrawal', (int) $x->id, $x->reference, ['withdrawal_id' => (int) $x->id, 'verdict' => $v, 'payout_reference' => null], 'checked the bank');
    $first = $ask('UNPAID_REDIRECT');
    expect(fn () => $w->twoPeople($first))->toThrow(DomainError::class, 'INVALID_STATE_TRANSITION');
    $w->as('RSK');
    $w->twoPeople($ask('UNPAID_CANCEL'));
    $w->enter();
    expect($w->status($x))->toBe('CANCELLED')
        ->and(T::q('provider_operations')->where('transaction_ref', $x->reference)->whereIn('operation_type', ['releaseWithdrawal', 'refundWithdrawal'])->count())->toBe(0);
})->with([false, true]);

it('reverses a taken-out amount only with two people', function (): void {
    $w = World::make();
    $a = $w->agent('1000.00');
    $w->as('FIN');
    $l = app(LedgerCommands::class);
    $w->twoPeople($l->change('ADMIN_DEDUCTION', $a, Money::db('400.00'), 'out', 'paid out')['approval']);
    $entry = (int) T::q('agent_float_ledger_entries')->where('entry_type', 'ADMIN_DEDUCTION')->value('id');
    $w->as('RSK');
    $r = $l->reverse($entry, 'undo', 'a mistake', []);
    expect($r)->toHaveKey('approval')->and($w->money($a)['balance'])->toBe('600.00');
    $w->twoPeople($r['approval']);
    expect($w->money($a)['balance'])->toBe('1000.00');
    $w->assertSound();
});

it('compares a betting-site message with the amount the agent confirmed', function (): void {
    $w = World::make();
    $a = $w->agent();
    $d = $w->paid('1000.00');
    ['public_ref' => $ref, 'secret' => $secret] = app(Callbacks::class)->newSecret($w->integration);
    // .41: the answer of the betting site gets lost, so the deposit waits for a message.
    app(Deposits::class)->confirm($d->reference, Money::db('800.41'), $a);
    expect($w->status($d))->toBe('RECOVERY_PENDING');
    $send = fn (string $event, string $amount) => Http::callback($w, $ref, $secret, ['provider_event_ref' => $event, 'event_type' => 'player_credit.completed', 'data' => ['our_reference' => $d->reference, 'amount' => $amount, 'currency' => 'ETB']])->assertOk();
    $send('EV-A', '1000.00');
    $w->enter();
    expect($w->status($d))->toBe('RECOVERY_PENDING');
    $send('EV-B', '800.41');
    $w->enter();
    expect($w->status($d))->toBe('CONFIRMED')->and($w->money($a)['balance'])->toBe('9199.59');
    $w->assertSound();
});

it('forgets a refusal that a correct code can change, and remembers the others', function (): void {
    $w = World::make();
    $w->agent();
    $agent = T::q('agents')->value('public_ref');
    $body = ['type' => 'ADMIN_TOPUP', 'amount' => etb('100.00'), 'reason' => 'monthly settlement', 'bank_reference' => 'B-77'];
    $rows = fn () => DB::table('idempotency_records')->where('operation_type', 'office.balance')->where('tenant_id', $w->tenant)->count();
    Http::staff($w, 'FIN', 'POST', "/agents/$agent/balance", $body, false)->assertJsonPath('code', 'MFA_REAUTH_REQUIRED');
    expect($rows())->toBe(0);
    Http::staff($w, 'FIN', 'POST', "/agents/$agent/balance", $body)->assertStatus(201);
    expect($rows())->toBe(1);
});

it('keeps an unblocked agent frozen while a debt is open', function (): void {
    $w = World::make();
    $a = $w->agent('0.00');
    $w->as('FIN');
    $l = app(LedgerCommands::class);
    $entry = $l->change('ADMIN_TOPUP', $a, Money::db('500.00'), 'wrong', 'by mistake')['entry_id'];
    $w->twoPeople($l->change('ADMIN_DEDUCTION', $a, Money::db('400.00'), 'spent', 'x')['approval']);
    $w->as('RSK');
    $l->owe($entry, 'a mistake', []);
    $ref = T::find('agents', $a)->public_ref;
    $life = app(Lifecycle::class);
    $life->change($ref, 'BLOCKED', 'suspicious');
    Ctx::as($w->tenant, fn () => $life->unblock($ref, 'checked'), new Actor('SAAS', 1));
    expect(T::find('agents', $a)->status)->toBe('RISK_FROZEN');
    $w->as('FIN');
    $l->change('ADMIN_TOPUP', $a, Money::db('450.00'), 'repay', 'x');
    $w->as('RSK');
    expect($life->releaseRiskFreeze($ref, 'paid')->status)->toBe('SUSPENDED');
    $w->assertSound();
});

it('accepts one bank transfer for one top-up only', function (): void {
    $w = World::make();
    [$a, $b] = [$w->agent(), $w->agent()];
    foreach ([$a, $b] as $x) {
        $w->feature('agent_topup_requests', $x);
    }
    $f = app(FundingRequests::class);
    $w->asAgent($a);
    $r = $f->submit($a, 'TOPUP', Money::db('100.00'), 'FT-26 abc1', null);
    $w->asAgent($b);
    expect(fn () => $f->submit($b, 'TOPUP', Money::db('100.00'), 'ft26ABC1', null))->toThrow(DomainError::class, 'VALIDATION_FAILED');
    $w->as('FIN');
    $f->reject($r->reference, 'picture not readable', true);
    $w->asAgent($a);
    expect($f->submit($a, 'TOPUP', Money::db('100.00'), 'FT26ABC1', null)->status)->toBe('SUBMITTED');
});

it('knows which addresses are not public', function (): void {
    foreach (['10.0.0.1', '127.0.0.1', '169.254.169.254', '100.65.0.1', '100.100.100.200', '198.18.0.1', '224.0.0.1', '192.0.0.8'] as $ip) {
        expect(SafeHttp::isPublic($ip))->toBeFalse($ip);
    }
    expect(SafeHttp::isPublic('8.8.8.8'))->toBeTrue();
});
