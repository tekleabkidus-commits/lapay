<?php

declare(strict_types=1);

use App\Kernel\Errors\DomainError;
use App\Kernel\Money\Money;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Lifecycle;
use App\Modules\Approvals\Approvals;
use App\Modules\FloatLedger\LedgerCommands;
use App\Modules\Funding\FundingRequests;
use App\Modules\ManualDeposits\ManualDeposits;
use App\Modules\Tenancy\Methods;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\World;

beforeEach(function (): void {
    $this->w = World::make();
    $this->ledger = app(LedgerCommands::class);
});

$etb = static fn (string $a): Money => Money::parse($a, 'ETB');

test('one person may add balance, two people are needed to take it', function (string $type, bool $two) use ($etb): void {
    $agent = $this->w->agent('1000.00');
    $this->w->as('FIN');
    $r = $this->ledger->change($type, $agent, $etb('100.00'), 'op-1', 'test');
    expect(isset($r['approval']))->toBe($two);
    if ($two) {
        expect($this->w->money($agent)['balance'])->toBe('1000.00');
        $this->w->twoPeople($r['approval']);
        expect($this->w->money($agent)['balance'])->toBe('900.00');
    } else {
        expect($this->w->money($agent)['balance'])->toBe('1100.00');
    }
    $this->w->as('FIN');
    expect(fn () => $this->ledger->change($type, $agent, $etb('100.00'), 'op-1', 'again'))->toThrow(DomainError::class, 'INVALID_STATE_TRANSITION');
    $this->w->assertSound();
})->with([['ADMIN_TOPUP', false], ['COMMISSION_CREDIT', false], ['ADJUSTMENT_CREDIT', false], ['ADMIN_DEDUCTION', true], ['ADJUSTMENT_DEBIT', true]]);

test('large additions need two people when the company wants that', function () use ($etb): void {
    $agent = $this->w->agent('0.00');
    $this->w->settings(['dual_credit_threshold' => '1000.00']);
    $this->w->as('FIN');
    expect($this->ledger->change('ADMIN_TOPUP', $agent, $etb('1000.00'), 'a', 'x'))->toHaveKey('entry_id')
        ->and($this->ledger->change('ADMIN_TOPUP', $agent, $etb('1000.01'), 'b', 'x'))->toHaveKey('approval');
});

test('reserved money cannot be taken out', function () use ($etb): void {
    $agent = $this->w->agent('1000.00');
    $this->w->deposit('800.00');
    $this->w->as('FIN');
    expect(fn () => $this->ledger->change('ADMIN_DEDUCTION', $agent, $etb('300.00'), 'a', 'x'))->toThrow(DomainError::class, 'INSUFFICIENT_AVAILABLE_FLOAT');
});

test('a debt stops the agent and is paid first by the next credit', function () use ($etb): void {
    $agent = $this->w->agent('0.00');
    $this->w->as('FIN');
    $entry = $this->ledger->change('ADMIN_TOPUP', $agent, $etb('500.00'), 'wrong', 'by mistake')['entry_id'];
    $this->w->twoPeople($this->ledger->change('ADMIN_DEDUCTION', $agent, $etb('400.00'), 'spent', 'x')['approval']);
    $this->w->as('RSK');
    $this->ledger->owe($entry, 'top-up was a mistake', []);
    $ref = T::find('agents', $agent)->public_ref;
    expect(T::find('agents', $agent)->status)->toBe('RISK_FROZEN')->and($this->w->money($agent)['balance'])->toBe('100.00');
    expect(fn () => app(Lifecycle::class)->releaseRiskFreeze($ref, 'ok'))->toThrow(DomainError::class, 'INVALID_STATE_TRANSITION');
    $this->w->as('FIN');
    $this->ledger->change('ADMIN_TOPUP', $agent, $etb('450.00'), 'repay', 'x');
    expect($this->w->money($agent)['balance'])->toBe('50.00')->and(T::q('pending_reversals')->value('status'))->toBe('POSTED');
    $this->w->as('RSK');
    expect(app(Lifecycle::class)->releaseRiskFreeze($ref, 'paid')->status)->toBe('ACTIVE');
    $this->w->assertSound();
});

test('a cash-out needs two people who are both not the reviewer', function () use ($etb): void {
    $agent = $this->w->agent('1000.00');
    T::put('tenant_features', ['key' => 'agent_cashout_requests', 'enabled' => 't', 'updated_by' => 1]);
    T::put('agent_feature_allowances', ['agent_id' => $agent, 'key' => 'agent_cashout_requests', 'enabled' => 't', 'granted_by' => 1]);
    $f = app(FundingRequests::class);
    $r = $this->w->asAgent($agent) ? $f->submit($agent, 'CASHOUT', $etb('600.00'), null, null) : null;
    expect(fn () => $f->submit($agent, 'CASHOUT', $etb('10.00'), null, null))->toThrow(DomainError::class);
    $this->w->as('FIN');
    $f->review($r->reference);
    expect(fn () => $f->approve($r->reference, 'ok'))->toThrow(DomainError::class, 'DUAL_APPROVAL_INVALID');
    $other = $this->w->enter()->user('Finance Manager');
    $this->w->asUser($other);
    $approval = $f->approve($r->reference, 'ok')['approval'];
    $this->w->as('FIN');
    expect(fn () => app(Approvals::class)->approve((int) $approval->id))->toThrow(DomainError::class, 'DUAL_APPROVAL_INVALID');
    $this->w->twoPeople($approval);
    expect($this->w->status($r))->toBe('EXECUTED')->and($this->w->money($agent)['balance'])->toBe('400.00');
    $this->w->assertSound();
});

test('a refused second approval sends the cash-out back to review', function () use ($etb): void {
    $agent = $this->w->agent('1000.00');
    foreach (['agent_cashout_requests'] as $k) {
        T::put('tenant_features', ['key' => $k, 'enabled' => 't', 'updated_by' => 1]);
        T::put('agent_feature_allowances', ['agent_id' => $agent, 'key' => $k, 'enabled' => 't', 'granted_by' => 1]);
    }
    $f = app(FundingRequests::class);
    $this->w->asAgent($agent);
    $r = $f->submit($agent, 'CASHOUT', $etb('600.00'), null, null);
    $this->w->as('FIN');
    $approval = $f->approve($r->reference, 'ok')['approval'];
    $this->w->as('OWN');
    app(Approvals::class)->reject((int) $approval->id, 'no');
    expect($this->w->status($r))->toBe('UNDER_REVIEW')->and($this->w->money($agent)['balance'])->toBe('1000.00');
});

test('a manual deposit charges the agent and credits the player once', function () use ($etb): void {
    $agent = $this->w->agent('1000.00');
    $m = app(ManualDeposits::class);
    $in = ['player_id' => $this->w->playerId, 'amount' => $etb('250.00'), 'method' => Methods::byCode('CBE'), 'external_reference' => 'CBE-9', 'reason_code' => 'CORRECTION', 'related_deposit_ref' => null];
    expect(fn () => $m->draft($agent, $in))->toThrow(DomainError::class, 'FEATURE_DISABLED');
    T::put('tenant_features', ['key' => 'manual_deposits', 'enabled' => 't', 'updated_by' => 1]);
    T::put('agent_feature_allowances', ['agent_id' => $agent, 'key' => 'manual_deposits', 'enabled' => 't', 'granted_by' => 1]);
    $this->w->asAgent($agent);
    expect(fn () => $m->draft($agent, ['reason_code' => 'LATE_PAYMENT'] + $in))->toThrow(DomainError::class, 'VALIDATION_FAILED');
    $md = $m->draft($agent, $in);
    $m->submit($agent, $md->reference);
    expect($this->w->status($md))->toBe('CONFIRMED')->and($this->w->money($agent)['balance'])->toBe('750.00')->and($this->w->wallet()->balance)->toBe('100250.00');
    expect(fn () => $m->submit($agent, $md->reference))->toThrow(DomainError::class, 'INVALID_STATE_TRANSITION');
    $this->w->assertSound();
});

test('the everyday database login cannot rewrite the ledger', function (): void {
    $this->w->agent();
    expect(fn () => DB::transaction(fn () => DB::update('UPDATE agent_float_ledger_entries SET amount = 1')))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::delete('DELETE FROM audit_events')))->toThrow(QueryException::class);
});

test('limits stop a request with the right name', function (): void {
    $agent = $this->w->agent('500000.00');
    expect(fn () => $this->w->deposit('125000.01'))->toThrow(DomainError::class, 'LIMIT_EXCEEDED');
    expect(fn () => $this->w->deposit('99.99'))->toThrow(DomainError::class, 'LIMIT_EXCEEDED');
    expect($this->w->deposit('125000.00')->status)->toBe('AWAITING_PAYMENT');
    T::put('tenant_limits', ['limit_key' => 'max_concurrent_requests', 'value_int' => 1]);
    expect($this->w->deposit('100.00')->status)->toBe('NO_AGENT_AVAILABLE');
});
