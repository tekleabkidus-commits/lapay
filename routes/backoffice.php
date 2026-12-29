<?php

declare(strict_types=1);

use App\Http\Notices;
use App\Http\Office\OfficeAgents;
use App\Http\Office\OfficeConnect;
use App\Http\Office\OfficeInsight;
use App\Http\Office\OfficePeople;
use App\Http\Office\OfficeSettings;
use App\Http\Office\OfficeWork;
use Illuminate\Support\Facades\Route;

/*
 | Every route names the right it needs ("may:"). A route without one checks inside, because the right depends on what is asked;
 | tests/Feature/OfficeApiTest.php lists those few.
 */
Route::prefix('backoffice/v1')->middleware(['signed:TENANT', 'rate:office,900'])->group(static function (): void {
    $get = static fn (string $uri, string $action, string $may) => Route::get($uri, $action)->middleware("may:$may");
    $post = static fn (string $uri, string $action, string $may, bool $idem = true) => Route::post($uri, $action)->middleware(["may:$may", ...($idem ? ['idem:office.'.$action] : [])]);

    Route::controller(OfficeWork::class)->group(static function () use ($get, $post): void {
        $get('deposits', 'deposits', 'deposits.view');
        $get('deposits/{ref}', 'deposit', 'deposits.view_details');
        Route::post('deposits/{ref}/answer', 'answerDeposit')->middleware('idem:office.answerDeposit');
        $post('deposits/{ref}/reversal', 'answerReversal', 'ledger.reverse');
        $get('payment-searches', 'searches', 'deposits.view');
        $post('payment-searches/{ref}/not-found', 'searchNotFound', 'deposits.resolve_on_behalf_pnf');
        $get('manual-deposits', 'manuals', 'manual_deposits.view');
        $get('manual-deposits/{ref}', 'manual', 'manual_deposits.view');
        $get('withdrawals', 'withdrawals', 'withdrawals.view');
        $get('withdrawals/{ref}', 'withdrawal', 'withdrawals.view_details');
        $post('withdrawals/{ref}/reveal', 'revealDestination', 'withdrawals.view_sensitive', false);
        $post('withdrawals/{ref}/cancel', 'cancelWithdrawal', 'withdrawals.cancel');
        $post('withdrawals/{ref}/reassign', 'reassignWithdrawal', 'withdrawals.reassign');
        $post('withdrawals/{ref}/freeze', 'freezeWithdrawal', 'withdrawals.freeze');
        Route::post('withdrawals/{ref}/frozen', 'resolveFrozen')->middleware('idem:office.resolveFrozen');
        $post('withdrawals/{ref}/exception', 'resolveException', 'withdrawals.resolve_post_payout_exception');
        $post('withdrawals/{ref}/retry-release', 'retryRelease', 'withdrawals.cancel');
        $get('support/search', 'search', 'support_lookup.view');
        $get('support/history/{ref}', 'history', 'support_lookup.view');
        $post('support/history/{ref}/notes', 'note', 'support_lookup.view');
        Route::post('uploads', 'upload')->middleware('rate:upload,30,300');
        Route::get('files/{ref}', 'file');
    });

    Route::controller(OfficeAgents::class)->group(static function () use ($get, $post): void {
        $get('agents', 'list', 'agents.view');
        $post('agents', 'create', 'agents.create');
        $get('agents/{ref}', 'show', 'agents.view');
        $post('agents/{ref}/edit', 'edit', 'agents.edit');
        Route::post('agents/{ref}/status', 'status')->middleware('idem:office.agentStatus');
        $post('agents/{ref}/release-risk-freeze', 'release', 'agents.release_risk_freeze');
        $post('agents/{ref}/move', 'move', 'agents.reparent');
        $post('agents/{ref}/access', 'access', 'agents.edit');
        $post('agents/{ref}/features', 'allow', 'settings.features.edit', false);
        $post('agents/{ref}/limits', 'limits', 'agents.limits.override');
        $post('agents/{ref}/accounts', 'addAccount', 'agent_payment_accounts.add');
        Route::post('agents/{ref}/balance', 'change')->middleware('idem:office.balance');
        $get('accounts', 'accounts', 'agent_payment_accounts.view');
        Route::post('accounts/{id}/status', 'accountStatus')->whereNumber('id');
        $post('accounts/{id}/reveal', 'revealAccount', 'withdrawals.view_sensitive', false);
        $post('account-approvals/{id}', 'decideAccount', 'agent_payment_accounts.approve');
        $get('ledger', 'ledger', 'agents.view_ledger');
        $post('ledger/{id}/reverse', 'reverse', 'ledger.reverse');
        $get('debts', 'debts', 'agents.view_ledger');
        $post('debts', 'addDebt', 'ledger.create_pending_reversal');
        $post('commission', 'commission', 'commission.post');
        $get('funding', 'fundings', 'funding_requests.view');
        Route::post('funding/{ref}/decide', 'decideFunding')->middleware('idem:office.funding');
        Route::get('approvals', 'approvals');
        Route::post('approvals/{id}', 'decideApproval')->middleware('idem:office.approval')->whereNumber('id');
    });

    Route::controller(OfficeInsight::class)->group(static function () use ($get, $post): void {
        Route::get('dashboard', 'dashboard');
        $get('ranking', 'ranking', 'ranking.view');
        $post('ranking/simulate', 'simulateRanking', 'ranking.simulate', false);
        Route::post('ranking/policy', 'saveRanking');
        $post('ranking/run', 'runRanking', 'ranking.run_now');
        $post('ranking/corrections', 'correctRanking', 'ranking.override_agent');
        $post('ranking/corrections/{id}/remove', 'uncorrectRanking', 'ranking.remove_override');
        $get('presence', 'presence', 'presence.view');
        $get('fraud/signals', 'fraud', 'fraud.overview.view');
        $get('fraud/flags', 'flags', 'fraud.overview.view');
        Route::post('fraud/flags', 'flag')->middleware('idem:office.flag');
        $post('fraud/flags/{id}', 'decideFlag', 'fraud.flag_transaction');
        $get('fraud/rules', 'fraudRules', 'fraud.rules.view');
        $post('fraud/rules/{key}', 'saveFraudRule', 'fraud.rules.edit', false);
        Route::get('reports', 'reports');
        Route::get('report-files', 'exports');
        $get('reports/float-control', 'floatControl', 'reports.float_control.view');
        Route::get('reports/{id}', 'report');
        Route::post('reports/{id}/export', 'export')->middleware('idem:office.export');
        Route::get('audit', 'audit');
    });

    Route::controller(OfficeSettings::class)->group(static function () use ($get, $post): void {
        Route::get('settings', 'show');
        Route::post('settings/groups/{group}', 'change');
        Route::get('limits', 'limits');
        $post('limits', 'saveLimits', 'settings.limits.edit');
        Route::get('methods', 'methods');
        $post('methods/{code}', 'saveMethod', 'settings.financial.edit', false);
        $get('reasons', 'reasonList', 'withdrawal_reasons.view');
        Route::post('reasons', 'saveReason');
        Route::post('reasons/{id}', 'saveReason')->whereNumber('id');
        Route::get('branding', 'branding');
        $post('branding', 'saveBranding', 'settings.branding.edit', false);
        Route::get('features', 'features');
        $post('features/{key}', 'saveFeature', 'settings.features.edit', false);
        $get('routing', 'routing', 'routing.view');
        Route::post('routing', 'saveRouting');
        Route::get('emergency', 'emergencies');
        $post('emergency', 'pullBrake', 'emergency.activate');
        $post('emergency/stop-withdrawals', 'stopWithdrawals', 'emergency.activate');
        $post('emergency/{id}/release', 'releaseBrake', 'emergency.deactivate');
        $get('telegram', 'telegram', 'telegram.view_configuration');
        $post('telegram/bot', 'saveBot', 'telegram.edit_bot', false);
        Route::delete('telegram/connections/{id}', 'dropTelegram')->middleware('may:telegram.disconnect_agent')->whereNumber('id');
        $post('telegram/defaults', 'saveDefault', 'notifications.configure', false);
    });

    Route::controller(OfficePeople::class)->group(static function () use ($get, $post): void {
        $get('people', 'list', 'users.manage');
        $post('people', 'invite', 'users.manage');
        $post('people/{id}/roles', 'roles', 'users.manage');
        $post('people/{id}/exceptions', 'exception', 'users.manage_overrides');
        $post('people/{id}/status', 'status', 'users.manage');
        $post('people/{id}/reset-mfa', 'resetMfa', 'users.manage');
        $post('roles', 'saveRole', 'roles.manage');
        $post('roles/{id}', 'saveRole', 'roles.manage');
    });

    Route::controller(OfficeConnect::class)->group(static function () use ($get, $post): void {
        $get('integrations', 'list', 'integrations.view');
        $post('integrations/{id}/status', 'status', 'integrations.disable,integrations.edit');
        // Answers with secrets are never kept for replay.
        $post('integrations/{id}/keys', 'newKey', 'integrations.credentials.rotate', false);
        $post('keys/{id}/revoke', 'revokeKey', 'integrations.credentials.revoke', false);
        $post('integrations/{id}/callback-secret', 'newCallbackSecret', 'integrations.credentials.rotate', false);
        $post('integrations/{id}/result-secret', 'newResultSecret', 'integrations.credentials.rotate', false);
        $post('integrations/{id}/result-address', 'resultAddress', 'integrations.edit', false);
        $get('integrations/{id}/results', 'results', 'integrations.logs.view');
        $post('integrations/{id}/results/{message}/again', 'resultAgain', 'integrations.webhooks.edit', false)->whereNumber('message');
        $post('integrations/{id}/webhooks', 'addWebhook', 'integrations.webhooks.edit', false);
        $post('webhooks/{id}/secret', 'newWebhookSecret', 'integrations.webhooks.edit', false);
        $post('webhooks/{id}/status', 'webhookStatus', 'integrations.webhooks.edit', false);
        $get('webhook-log', 'webhookLog', 'integrations.webhooks.view');
        $post('webhook-log/redeliver', 'redeliver', 'integrations.webhooks.edit');
        $get('api-log', 'logs', 'integrations.logs.view');
        $get('integrations/{id}/sandbox', 'flows', 'integrations.test');
        $post('integrations/{id}/sandbox/play', 'play', 'integrations.test');
        $post('integrations/{id}/sandbox/session', 'testSession', 'integrations.test', false);
        $post('integrations/{id}/sandbox/callback', 'simulateCallback', 'integrations.test');
        $post('integrations/{id}/sandbox/reset', 'reset', 'integrations.test');
    });

    Route::controller(Notices::class)->group(static function (): void {
        Route::get('notifications', 'list');
        Route::post('notifications/read', 'read');
        Route::get('notifications/preferences', 'preferences');
        Route::post('notifications/preferences', 'setPreference');
        Route::post('channel', 'channel');
    });
})->whereNumber('id');
