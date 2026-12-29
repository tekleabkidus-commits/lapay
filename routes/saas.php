<?php

declare(strict_types=1);

use App\Http\Notices;
use App\Http\Office\OfficePeople;
use App\Http\Saas\SaasPlatform;
use App\Http\Saas\SaasTenants;
use Illuminate\Support\Facades\Route;

Route::prefix('saas/v1')->middleware(['signed:SAAS', 'rate:saas,600'])->group(static function (): void {
    $get = static fn (string $uri, string $action, string $may) => Route::get($uri, $action)->middleware("may:$may");
    $post = static fn (string $uri, string $action, string $may, bool $idem = true) => Route::post($uri, $action)->middleware(["may:$may", ...($idem ? ['idem:saas.'.$action] : [])]);

    Route::controller(SaasTenants::class)->group(static function () use ($get, $post): void {
        $get('companies', 'list', 'saas.tenants.view');
        $post('companies', 'create', 'saas.tenants.manage');
        $get('companies/{ref}', 'show', 'saas.tenants.view');
        Route::post('companies/{ref}/status', 'status')->middleware('idem:saas.companyStatus');
        $post('companies/{ref}/owners', 'inviteOwner', 'saas.tenants.manage');
        $post('companies/{ref}/window', 'window', 'saas.iframe.configure', false);
        $post('companies/{ref}/features/{key}', 'feature', 'saas.feature_boundaries.manage', false);
        $post('companies/{ref}/integrations', 'connect', 'saas.providers.configure', false);
        $post('companies/{ref}/integrations/{id}', 'connection', 'saas.providers.configure', false);
        $post('companies/{ref}/agents/{agent}/unblock', 'unblock', 'saas.agents.unblock');
        $post('companies/{ref}/look', 'look', 'saas.impersonate', false);
    });
    Route::controller(SaasPlatform::class)->group(static function () use ($get, $post): void {
        $get('overview', 'overview', 'saas.tenants.view');
        $get('methods', 'methods', 'saas.tenants.view');
        $post('methods', 'saveMethod', 'saas.methods.catalog', false);
        $get('providers', 'providers', 'saas.tenants.view');
        $get('reasons', 'reasons', 'saas.tenants.view');
        $post('reasons/{code}', 'saveReason', 'saas.protected_reasons.manage', false);
        $get('rights', 'rights', 'saas.tenants.view');
        $post('rights', 'saveRight', 'saas.grant_boundaries.manage', false);
        $get('health', 'health', 'saas.health.view');
        $post('health/check', 'runCheck', 'saas.ops.manage', false);
        $post('health/retry', 'retry', 'saas.ops.manage', false);
        $get('alerts', 'alerts', 'saas.health.view');
        $post('alerts/{id}', 'decideAlert', 'saas.ops.manage', false);
        $get('messages', 'messages', 'saas.tenants.view');
        $post('messages/{id}/done', 'messageDone', 'saas.tenants.manage', false);
        $get('fraud', 'fraud', 'cross_tenant.fraud_analytics');
        $get('emergency', 'emergencies', 'saas.tenants.view');
        $post('emergency', 'pullBrake', 'saas.emergency.platform');
        $post('emergency/{id}/release', 'releaseBrake', 'saas.emergency.platform');
        $get('approvals', 'approvals', 'saas.tenants.view');
        $post('approvals/{id}', 'decideApproval', 'saas.tenants.view');
        $get('audit', 'audit', 'saas.audit.view');
    });
    Route::controller(OfficePeople::class)->group(static function () use ($get, $post): void {
        $get('people', 'list', 'saas.users.manage');
        $post('people', 'invite', 'saas.users.manage');
        $post('people/{id}/roles', 'roles', 'saas.users.manage');
        $post('people/{id}/status', 'status', 'saas.users.manage');
        $post('people/{id}/reset-mfa', 'resetMfa', 'saas.users.manage');
    });
    Route::controller(Notices::class)->group(static function (): void {
        Route::get('notifications', 'list');
        Route::post('notifications/read', 'read');
        Route::post('channel', 'channel');
    });
})->whereNumber('id');
