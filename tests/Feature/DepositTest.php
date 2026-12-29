<?php

declare(strict_types=1);

use App\Kernel\Errors\DomainError;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\T;
use App\Modules\Approvals\Approvals;
use App\Modules\Deposits\Deposits;
use App\Modules\Providers\Executor;
use App\Modules\Recovery\Sweeps;
use Illuminate\Support\Facades\DB;
use Tests\World;

beforeEach(function (): void {
    $this->w = World::make();
    $this->deposits = app(Deposits::class);
});

test('a deposit moves the money exactly once', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->deposit('1000.00');
    expect($d->status)->toBe('AWAITING_PAYMENT')
        ->and($this->w->money($agent))->toBe(['balance' => '10000.00', 'reserved' => '1000.00', 'locked' => '0.00', 'available' => '9000.00']);

    $session = T::find('checkout_sessions', (int) $d->checkout_session_id);
    $this->deposits->submitPayment($session, 'FT-2399-AB', null);
    $this->deposits->confirm($d->reference, null, $agent);

    expect($this->w->status($d))->toBe('CONFIRMED')
        ->and($this->w->money($agent))->toBe(['balance' => '9000.00', 'reserved' => '0.00', 'locked' => '0.00', 'available' => '9000.00'])
        ->and($this->w->wallet()->balance)->toBe('101000.00');
    $this->w->assertSound();
});

test('a smaller amount than requested charges only what arrived', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->paid('1000.00');
    $this->deposits->confirm($d->reference, Money::parse('700.00', 'ETB'), $agent);
    $row = T::find('deposit_requests', (int) $d->id);
    expect($row->status)->toBe('CONFIRMED')->and($row->confirmed_amount)->toBe('700.00')->and($row->customization_type)->toBe('DOWNWARD')
        ->and($this->w->money($agent)['balance'])->toBe('9300.00');
    $this->w->assertSound();
});

test('a larger amount needs enough available balance before anything is sent', function (): void {
    $agent = $this->w->agent('1000.00');
    $d = $this->w->paid('800.00');
    expect(fn () => $this->deposits->confirm($d->reference, Money::parse('1500.00', 'ETB'), $agent))->toThrow(DomainError::class, 'INSUFFICIENT_AVAILABLE_FLOAT');
    expect($this->w->status($d))->toBe('PAYMENT_SUBMITTED')->and(T::q('provider_operations')->count())->toBe(0);
    $this->deposits->confirm($d->reference, Money::parse('1000.00', 'ETB'), $agent);
    expect($this->w->money($agent)['balance'])->toBe('0.00');
    $this->w->assertSound();
});

test('payment not found frees the money and charges nothing', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->paid();
    $this->deposits->paymentNotFound($d->reference, $agent, 'nothing arrived');
    expect($this->w->status($d))->toBe('PAYMENT_NOT_FOUND')->and($this->w->money($agent)['available'])->toBe('10000.00');
    expect(fn () => $this->deposits->confirm($d->reference, null, $agent))->toThrow(DomainError::class, 'INVALID_STATE_TRANSITION');
    $this->w->assertSound();
});

test('an unpaid deposit ends by itself and frees the money', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->deposit();
    expect($this->deposits->expire((int) $d->id))->toBeFalse();
    $this->w->warp("UPDATE deposit_requests SET expiry_at = now() - interval '1 second' WHERE id = $d->id");
    expect($this->deposits->expire((int) $d->id))->toBeTrue()
        ->and($this->w->money($agent)['reserved'])->toBe('0.00');
    expect(fn () => $this->deposits->submitPayment(T::find('checkout_sessions', (int) $d->checkout_session_id), 'LATE-1', null))->toThrow(DomainError::class, 'INVALID_STATE_TRANSITION');
});

test('without an online agent the player gets a clear end', function (): void {
    $this->w->agent('10000.00', false);
    $d = $this->w->deposit();
    expect($d->status)->toBe('NO_AGENT_AVAILABLE');
});

test('an agent without enough balance is not chosen', function (): void {
    $this->w->agent('500.00');
    expect($this->w->deposit('1000.00')->status)->toBe('NO_AGENT_AVAILABLE');
    $rich = $this->w->agent('5000.00');
    $d = $this->w->deposit('1000.00');
    expect($this->deposits->agentOf((int) $d->id))->toBe($rich);
});

test('one bank reference works only once for the same method', function (): void {
    $this->w->agent();
    $this->w->paid('100.00', 'AB 12-34');
    expect(fn () => $this->w->paid('100.00', 'ab1234'))->toThrow(DomainError::class, 'EXTERNAL_REFERENCE_ALREADY_USED');
    expect(T::q('fraud_signals')->where('rule_key', 'S1')->count())->toBe(1);
});

test('a reference of a failed deposit may be used again and is noted', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->paid('100.00', 'REUSE-1');
    $this->deposits->paymentNotFound($d->reference, $agent, null);
    $again = $this->w->paid('100.00', 'REUSE-1');
    expect($again->status)->toBe('PAYMENT_SUBMITTED')->and(T::q('fraud_signals')->where('rule_key', 'S1')->count())->toBe(1);
    expect(fn () => $this->w->paid('100.00', 'REUSE-1'))->toThrow(DomainError::class, 'EXTERNAL_REFERENCE_ALREADY_USED');
});

test('a lost answer from the betting site never credits twice', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->paid('1000.41');
    $this->deposits->confirm($d->reference, null, $agent);
    expect($this->w->status($d))->toBe('RECOVERY_PENDING')->and($this->w->money($agent)['locked'])->toBe('1000.41');
    $this->w->dueNow($d);
    app(Executor::class)->recover((int) T::q('provider_operations')->where('transaction_ref', $d->reference)->value('id'));
    expect($this->w->status($d))->toBe('CONFIRMED')->and($this->w->wallet()->balance)->toBe('101000.41')->and($this->w->money($agent)['balance'])->toBe('8999.59');
    $this->w->assertSound();
});

test('a betting site that is down is asked again until it answers', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->paid('200.42');
    $this->deposits->confirm($d->reference, null, $agent);
    $op = (int) T::q('provider_operations')->where('transaction_ref', $d->reference)->value('id');
    for ($i = 0; $i < 4 && $this->w->status($d) !== 'CONFIRMED'; $i++) {
        $this->w->dueNow($d);
        app(Executor::class)->recover($op);
    }
    expect($this->w->status($d))->toBe('CONFIRMED')->and(DB::table('sim_wallet_operations')->where('our_reference', $d->reference)->count())->toBe(1);
    $this->w->assertSound();
});

test('a refused credit gives the agent the money back', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->paid('300.43');
    $this->deposits->confirm($d->reference, null, $agent);
    expect($this->w->status($d))->toBe('FAILED_PROVIDER')->and($this->w->money($agent)['available'])->toBe('10000.00');
    $this->w->assertSound();
});

test('another agent cannot see or touch the deposit', function (): void {
    $this->w->agent();
    $d = $this->w->paid();
    $stranger = $this->w->agent();
    expect(fn () => $this->deposits->confirm($d->reference, null, $stranger))->toThrow(DomainError::class, 'RESOURCE_NOT_FOUND');
});

test('another company cannot see the deposit', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->paid();
    World::make();
    expect(fn () => $this->deposits->confirm($d->reference, null, $agent))->toThrow(DomainError::class, 'RESOURCE_NOT_FOUND');
});

test('a process that died in the middle of a call is recovered', function (): void {
    $agent = $this->w->agent();
    $d = $this->w->paid('150.00');
    config(['queue.default' => 'null']);
    $this->deposits->confirm($d->reference, null, $agent);
    expect($this->w->status($d))->toBe('PROVIDER_CREDIT_PENDING');
    T::q('provider_operations')->update(['status' => 'IN_FLIGHT', 'attempt_count' => 1, 'last_attempt_at' => DB::raw("now() - interval '10 minutes'")]);
    config(['queue.default' => 'sync']);
    app(Sweeps::class)->minute();
    $this->w->enter()->dueNow($d);
    app(Sweeps::class)->minute();
    $this->w->enter();
    expect($this->w->status($d))->toBe('CONFIRMED');
    $this->w->assertSound();
});

test('staff cannot confirm for an agent until a cap is set, and then two people are needed', function (): void {
    $this->w->agent();
    $d = $this->w->paid('1000.00');
    $ask = fn (): object => app(Approvals::class)->request('DEPOSIT_CONFIRM_ON_BEHALF', 'deposits.resolve_on_behalf_confirm', 'deposit', (int) $d->id, $d->reference, ['reference' => $d->reference, 'amount' => null, 'currency' => 'ETB'], 'agent phone is broken');
    $this->w->as('FIN');
    $first = $ask();
    expect(fn () => app(Approvals::class)->approve((int) $first->id))->toThrow(DomainError::class, 'DUAL_APPROVAL_INVALID');
    expect(fn () => $this->w->twoPeople($first))->toThrow(DomainError::class, 'LIMIT_EXCEEDED');
    $this->w->settings(['on_behalf_max' => '5000.00']);
    $this->w->as('FIN');
    $this->w->twoPeople($ask());
    $row = T::find('deposit_requests', (int) $d->id);
    expect($row->status)->toBe('CONFIRMED')->and($row->resolved_on_behalf)->toBeTrue();
    $this->w->assertSound();
});
