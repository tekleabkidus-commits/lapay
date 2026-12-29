<?php

declare(strict_types=1);

use App\Http\Auth\AuthController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth/v1')->controller(AuthController::class)->group(static function (): void {
    Route::get('brand/{slug}', 'brand')->middleware('rate:brand,120');
    foreach (['agent' => 'AGENT', 'office' => 'TENANT', 'admin' => 'SAAS'] as $name => $realm) {
        Route::prefix($name)->group(static function () use ($name, $realm): void {
            $with = static fn ($route) => $route->defaults('realm', $name);
            $with(Route::post('login', 'login')->middleware('rate:login,20,300'));
            $with(Route::get('demo-people', 'demoPeople')->middleware('rate:demo-people,60'));
            $with(Route::post('logout', 'logout'));
            $with(Route::post('password/forgot', 'forgot')->middleware('rate:forgot,5,900'));
            $with(Route::post('password/set', 'setPassword')->middleware('rate:set-password,10,900'));
            Route::middleware("signed:$realm,partial")->group(static function () use ($with): void {
                $with(Route::get('me', 'me'));
                $with(Route::post('mfa/begin', 'beginMfa')->middleware('rate:mfa,20,300'));
                $with(Route::post('mfa/finish', 'finishMfa')->middleware('rate:mfa,20,300'));
                $with(Route::post('mfa/verify', 'verifyMfa')->middleware('rate:mfa,20,300'));
            });
            Route::middleware("signed:$realm")->group(static function () use ($with): void {
                $with(Route::post('mfa/recovery-codes', 'newRecoveryCodes'));
                $with(Route::post('password/change', 'changePassword')->middleware('rate:password,10,900'));
                $with(Route::get('sessions', 'sessions'));
                $with(Route::post('sessions/close-others', 'revokeOthers'));
            });
        });
    }
});
