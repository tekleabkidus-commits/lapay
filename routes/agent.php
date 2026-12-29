<?php

declare(strict_types=1);

use App\Http\Agent\AgentSelf;
use App\Http\Agent\AgentWork;
use App\Http\Notices;
use Illuminate\Support\Facades\Route;

Route::prefix('agent/v1')->middleware(['signed:AGENT', 'rate:agent,600'])->group(static function (): void {
    Route::controller(AgentWork::class)->group(static function (): void {
        Route::get('home', 'home');
        Route::get('sync', 'sync');
        Route::get('deposits', 'deposits');
        Route::get('deposits/{ref}', 'deposit');
        Route::post('deposits/{ref}/confirm', 'confirm')->middleware('idem:deposit.confirm');
        Route::post('deposits/{ref}/payment-not-found', 'notFound')->middleware('idem:deposit.payment_not_found');
        Route::get('withdrawals', 'withdrawals');
        Route::get('withdrawals/{ref}', 'withdrawal');
        Route::post('withdrawals/{ref}/start', 'start')->middleware('idem:withdrawal.start');
        Route::post('withdrawals/{ref}/report', 'report')->middleware('idem:withdrawal.report');
        Route::post('withdrawals/{ref}/claim', 'claim')->middleware('idem:withdrawal.claim');
        Route::get('withdrawal-reasons', 'reasons');
        Route::post('uploads', 'upload')->middleware('rate:upload,30,300');
        Route::get('files/{ref}', 'file');
        Route::get('payment-searches', 'searches');
        Route::post('payment-searches/{ref}/not-here', 'searchNo')->middleware('idem:payment_search.no');
        Route::get('manual-deposits', 'manuals');
        Route::get('manual-deposits/form', 'manualForm');
        Route::post('manual-deposits/lookup', 'manualLookup')->middleware('rate:lookup,30,300');
        Route::post('manual-deposits', 'manualDraft')->middleware('idem:manual.draft');
        Route::post('manual-deposits/{ref}/submit', 'manualSubmit')->middleware('idem:manual.submit');
    });
    Route::controller(AgentSelf::class)->group(static function (): void {
        Route::get('balance', 'balance');
        Route::get('ledger', 'ledger');
        Route::get('accounts', 'accounts');
        Route::post('accounts', 'addAccount')->middleware('idem:account.add');
        Route::post('accounts/{id}/versions', 'editAccount')->middleware('idem:account.edit')->whereNumber('id');
        Route::post('accounts/{id}/status', 'accountStatus')->whereNumber('id');
        Route::get('funding', 'fundings');
        Route::post('funding', 'askFunding')->middleware('idem:funding.ask');
        Route::post('funding/{ref}/withdraw', 'withdrawFunding');
        Route::get('performance', 'performance');
        Route::post('presence', 'beat');
        Route::post('presence/busy', 'busy');
        Route::get('telegram', 'telegram');
        Route::post('telegram/link', 'linkTelegram');
        Route::delete('telegram/{id}', 'unlinkTelegram')->whereNumber('id');
        Route::get('push', 'pushKey');
        Route::post('push', 'subscribePush');
    });
    Route::controller(Notices::class)->group(static function (): void {
        Route::get('notifications', 'list');
        Route::post('notifications/read', 'read');
        Route::get('notifications/preferences', 'preferences');
        Route::post('notifications/preferences', 'setPreference');
        Route::post('channel', 'channel');
    });
});
