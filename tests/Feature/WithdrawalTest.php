<?php

declare(strict_types=1);

use App\Kernel\Errors\DomainError;
use App\Kernel\Tenancy\T;
use App\Modules\Agents\Lifecycle;
use App\Modules\Approvals\Approvals;
use App\Modules\Recovery\Sweeps;
use App\Modules\Withdrawals\Reasons;
use App\Modules\Withdrawals\Withdrawals;
use Illuminate\Support\Facades\DB;
use Tests\World;

beforeEach(function (): void {
    $this->w = World::make();
    $this->wd = app(Withdrawals::class);
});

function reason(string $code): object
{
    return Reasons::current($code);
}

test('a withdrawal pays the agent back after the betting site confirms', function (): void {
    $agent = $this->w->agent('1000.00');
    $w = $this->w->withdrawal('500.00');
    expect($w->status)->toBe('AGENT_ASSIGNED')->and($this->w->wallet()->held)->toBe('500.00')->and($this->w->money($agent)['balance'])->toBe('1000.00');
    $this->wd->startProcessing($agent, $w->reference, 1);
    $this->wd->claimPayout($agent, $w->reference, 1, 'PAYOUT-1', null);
    expect($this->w->status($w))->toBe('CONFIRMED')->and($this->w->money($agent)['balance'])->toBe('1500.00')
        ->and($this->w->wallet()->held)->toBe('0.00')->and($this->w->wallet()->balance)->toBe('99500.00');
    $this->w->assertSound();
});

test('without a proven hold no agent sees the withdrawal', function (): void {
    $this->w->agent();
    expect($this->w->withdrawal('500.51')->status)->toBe('HOLD_FAILED');
    expect($this->w->withdrawal('500.41')->status)->toBe('HOLD_PENDING');
    expect(T::q('withdrawal_assignments')->count())->toBe(0);
});

test('a redirect goes to a new agent and the old one is locked out', function (): void {
    $a = $this->w->agent();
    $w = $this->w->processing();
    $b = $this->w->agent();
    $r = reason('AGENT_UNABLE_TO_PROCESS');
    expect(fn () => $this->wd->reportIssue($a, $w->reference, 1, (int) $r->id, 1, false))->toThrow(DomainError::class, 'UNPAID_CONFIRMATION_REQUIRED');
    $this->w->asAgent($a);
    $this->wd->reportIssue($a, $w->reference, 1, (int) $r->id, 1, true);
    $now = T::find('withdrawal_requests', (int) $w->id);
    expect($now->status)->toBe('AGENT_ASSIGNED')->and($this->w->assignee($now))->toBe($b)->and((int) $now->assignment_version)->toBe(2);
    expect(fn () => $this->wd->claimPayout($a, $w->reference, 1, 'LATE', null))->toThrow(DomainError::class, 'STALE_ASSIGNMENT_VERSION');
    // Nobody left who did not have it before: cancelled, player gets the money back.
    $this->w->asAgent($b);
    $this->wd->reportIssue($b, $w->reference, 2, (int) $r->id, 1, false);
    expect($this->w->status($w))->toBe('CANCELLED')->and($this->w->wallet()->balance)->toBe('100000.00')->and($this->w->wallet()->held)->toBe('0.00');
    $this->w->assertSound();
});

test('a changed reason list must be read again', function (): void {
    $a = $this->w->agent();
    $w = $this->w->withdrawal();
    $r = reason('INVALID_ACCOUNT_NUMBER');
    T::q('tenant_withdrawal_reasons')->where('id', $r->id)->update(['version' => 2]);
    expect(fn () => $this->wd->reportIssue($a, $w->reference, 1, (int) $r->id, 1, false))->toThrow(DomainError::class, 'REASON_CONFIGURATION_CHANGED');
    $this->wd->reportIssue($a, $w->reference, 1, (int) $r->id, 2, false);
    expect($this->w->status($w))->toBe('CANCELLED');
});

test('the player can cancel until the agent starts', function (): void {
    $a = $this->w->agent();
    $w = $this->w->withdrawal();
    $this->wd->cancelByPlayer(T::find('checkout_sessions', (int) $w->checkout_session_id));
    expect($this->w->status($w))->toBe('CANCELLED')->and($this->w->wallet()->balance)->toBe('100000.00');
    $w2 = $this->w->processing();
    expect(fn () => $this->wd->cancelByPlayer(T::find('checkout_sessions', (int) $w2->checkout_session_id)))->toThrow(DomainError::class, 'INVALID_STATE_TRANSITION');
    $this->w->assertSound();
});

test('after the agent paid, a lost answer never cancels and never pays twice', function (): void {
    $agent = $this->w->agent('0.00');
    // .41 loses the first answer of every call, so the hold must be recovered first.
    $w = $this->w->withdrawal('500.41');
    $this->w->dueNow($w);
    app(Sweeps::class)->minute();
    $this->w->enter()->online($agent);
    $this->wd->route((int) $w->id);
    $this->wd->startProcessing($agent, $w->reference, 1);
    $this->wd->claimPayout($agent, $w->reference, 1, 'PAID-41', null);
    expect($this->w->status($w))->toBe('RECOVERY_PENDING')->and($this->w->money($agent)['balance'])->toBe('0.00');
    expect(fn () => $this->wd->cancelByStaff($w->reference, 'x'))->toThrow(DomainError::class, 'INVALID_STATE_TRANSITION');
    $this->w->dueNow($w);
    app(Sweeps::class)->minute();
    $this->w->enter();
    expect($this->w->status($w))->toBe('CONFIRMED')->and($this->w->money($agent)['balance'])->toBe('500.41');
    $this->w->assertSound();
});

test('blocking an agent freezes what they are paying and moves what they have not started', function (): void {
    $a = $this->w->agent();
    $paying = $this->w->processing();
    $waiting = $this->w->withdrawal();
    $b = $this->w->agent();
    $this->w->as('RSK');
    app(Lifecycle::class)->change(T::find('agents', $a)->public_ref, 'BLOCKED', 'suspicious');
    $this->w->enter();
    expect($this->w->status($paying))->toBe('FROZEN_FOR_REVIEW')->and($this->w->assignee($waiting))->toBe($b);
    $this->w->assertSound();
});

test('a frozen withdrawal has exactly three ways out and needs two people', function (string $verdict, string $end): void {
    $a = $this->w->agent('0.00');
    $w = $this->w->processing();
    $b = $this->w->agent('0.00');
    $this->w->as('RSK');
    $this->wd->freeze((int) $w->id, 'STAFF', 'player called');
    $approval = app(Approvals::class)->request('FROZEN_EXIT', 'withdrawals.resolve_frozen_paid', 'withdrawal', (int) $w->id, $w->reference, ['withdrawal_id' => (int) $w->id, 'verdict' => $verdict, 'payout_reference' => 'BANKPROOF-1'], 'checked the bank', ['FL-1']);
    $this->w->twoPeople($approval);
    $this->w->enter();
    $now = T::find('withdrawal_requests', (int) $w->id);
    expect($now->status)->toBe($end);
    if ($verdict === 'PAID') {
        expect($this->w->money($a)['balance'])->toBe('500.00');
    }
    if ($verdict === 'UNPAID_REDIRECT') {
        expect($this->w->assignee($now))->toBe($b);
    }
    $this->w->assertSound();
})->with([['PAID', 'CONFIRMED'], ['UNPAID_REDIRECT', 'AGENT_ASSIGNED'], ['UNPAID_CANCEL', 'CANCELLED']]);

test('when the hold is gone after the agent paid, people decide and the agent is paid once', function (): void {
    $a = $this->w->agent('0.00');
    $w = $this->w->processing('500.53');
    $this->wd->claimPayout($a, $w->reference, 1, 'PAID-53', null);
    $row = T::find('withdrawal_requests', (int) $w->id);
    expect($row->status)->toBe('EXCEPTION_REVIEW')->and($row->hold_disposition)->toBe('LAPSED_OR_NOT_FOUND');
    $this->w->as('RSK');
    $approval = app(Approvals::class)->request('POST_PAYOUT_EXCEPTION', 'withdrawals.resolve_post_payout_exception', 'withdrawal', (int) $w->id, $w->reference, ['withdrawal_id' => (int) $w->id, 'verdict' => 'CREDIT_AGENT'], 'agent sent the bank slip');
    $this->w->twoPeople($approval);
    expect($this->w->status($w))->toBe('EXCEPTION_RESOLVED_CREDIT_AGENT')->and($this->w->money($a)['balance'])->toBe('500.53')
        ->and(T::q('agent_float_ledger_entries')->where('transaction_reference', $w->reference)->value('entry_type'))->toBe('WITHDRAWAL_EXCEPTION_CREDIT');
});

test('a withdrawal nobody accepts moves on, and one near the end of its hold is given back', function (): void {
    $a = $this->w->agent();
    $w = $this->w->withdrawal();
    $this->w->warp("UPDATE withdrawal_assignments SET assigned_at = now() - interval '10 minutes' WHERE withdrawal_id = $w->id");
    $b = $this->w->agent();
    app(Sweeps::class)->minute();
    $this->w->enter();
    expect($this->w->assignee($w))->toBe($b);
    $this->w->warp("UPDATE withdrawal_requests SET hold_expires_at = now() + interval '5 minutes' WHERE id = $w->id");
    app(Sweeps::class)->minute();
    $this->w->enter();
    expect($this->w->status($w))->toBe('CANCELLED');
    $this->w->assertSound();
});

test('with nobody online it waits, then gives the money back', function (): void {
    $w = $this->w->withdrawal();
    expect($w->status)->toBe('PLAYER_BALANCE_HELD');
    T::q('withdrawal_requests')->where('id', $w->id)->update(['routing_started_at' => DB::raw("now() - interval '11 minutes'")]);
    $this->wd->route((int) $w->id);
    expect($this->w->status($w))->toBe('CANCELLED')->and($this->w->wallet()->balance)->toBe('100000.00');
});

test('the betting site can take back a hold before the agent pays', function (): void {
    $this->w->agent();
    $w = $this->w->withdrawal();
    $this->wd->holdRevoked((int) $w->id, 'EVT-1');
    $row = T::find('withdrawal_requests', (int) $w->id);
    expect($row->status)->toBe('CANCELLED')->and($row->provider_finality_ref)->toBe('EVT-1');
});
