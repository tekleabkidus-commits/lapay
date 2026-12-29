<?php

declare(strict_types=1);

use App\Http\Ops\OpsController;
use Illuminate\Support\Facades\Route;

Route::prefix('internal')->controller(OpsController::class)->group(static function (): void {
    Route::get('health/ready', 'ready');
    Route::get('health/deep', 'deep')->middleware('rate:internal,60');
    Route::get('metrics', 'metrics')->middleware('rate:internal,60');
    Route::post('telegram/{key}', 'telegram')->middleware('rate:telegram,600');
});
