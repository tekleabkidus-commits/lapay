<?php

declare(strict_types=1);

use App\Http\Checkout\CheckoutApi;
use App\Http\Checkout\PlayerSession;
use Illuminate\Support\Facades\Route;

Route::prefix('checkout/v1')->middleware(['rate:checkout-address,'.config('lalapay.rates.checkout_address'), PlayerSession::class, 'rate:checkout,'.config('lalapay.rates.checkout_session')])->controller(CheckoutApi::class)->group(static function (): void {
    Route::get('session', 'session');
    Route::get('transaction', 'transaction');
    Route::post('close', 'close')->middleware('rate:checkout-close,10,600');
    Route::post('deposits', 'createDeposit')->middleware(['rate:checkout-create,30', 'idem:checkout.deposit']);
    Route::post('deposits/payment', 'submitPayment')->middleware(['rate:checkout-create,30', 'idem:checkout.payment']);
    Route::post('uploads', 'upload')->middleware('rate:checkout-upload,6,600');
    Route::post('withdrawals', 'createWithdrawal')->middleware(['rate:checkout-create,30', 'idem:checkout.withdrawal']);
    Route::post('withdrawals/cancel', 'cancel')->middleware(['rate:checkout-cancel,5,3600', 'idem:checkout.cancel']);
});
