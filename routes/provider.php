<?php

declare(strict_types=1);

use App\Http\Provider\ProviderApi;
use App\Http\Provider\SignedByKey;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->controller(ProviderApi::class)->group(static function (): void {
    Route::post('callbacks/{integration}', 'callback')->middleware('rate:callback,1200');
    Route::middleware([SignedByKey::class, 'rate:provider,'.config('lalapay.rates.provider_key')])->group(static function (): void {
        Route::post('checkout-sessions', 'createSession')->middleware('idem:checkout_session.create');
        Route::get('checkout-sessions/{ref}', 'session');
        Route::post('checkout-sessions/{ref}/revoke', 'revoke');
        Route::post('withdrawals', 'createWithdrawal')->middleware('idem:withdrawal.create');
        Route::post('withdrawals/{ref}/cancel', 'cancelWithdrawal');
        Route::get('orders', 'order');
        Route::get('methods', 'methods');
        Route::post('payment-searches', 'searchPayment')->middleware('idem:payment_search.create');
        Route::get('payment-searches/{ref}', 'paymentSearch');
        Route::get('transactions', 'feed');
        Route::get('transactions/{ref}', 'transaction');
        Route::get('statements/{day}', 'statement');
        Route::get('health', 'health');
    });
});
