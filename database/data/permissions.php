<?php

declare(strict_types=1);

/*
 | Permission catalogue and default role templates.
 | Source: security/13 §4 (role matrix) and §7 (register), with the danger flag being the stricter of security/03 and security/13.
 | Row: [category, dangerous, [permission keys], [roles]]. "*" = every tenant role.
*/

$all = ['OWN', 'ADM', 'FIN', 'AGM', 'RSK', 'SUP', 'RPT', 'RO'];

$fraudPages = ['overview', 'agent_signals', 'player_signals', 'customized', 'manual', 'duplicate_refs', 'payment_not_found', 'withdrawal_reasons',
    'payout_refs', 'velocity', 'amount_patterns', 'payment_accounts', 'concentration', 'circular_flows', 'presence', 'provider_anomalies',
    'flagged_agents', 'flagged_players', 'flagged_transactions', 'reports'];

$reports = [
    'deposits' => 'financial', 'withdrawals' => 'financial', 'customized_deposits' => 'operations', 'manual_deposits' => 'operations',
    'payment_not_found' => 'operations', 'agent_balances' => 'financial', 'agent_ledger' => 'financial', 'agent_performance' => 'performance',
    'ranking_history' => 'performance', 'agent_activity' => 'performance', 'payment_account_history' => 'operations', 'agent_hierarchy' => 'performance',
    'fraud_signals' => 'risk', 'integration_health' => 'operations', 'closing' => 'financial', 'funding' => 'financial', 'corrections' => 'financial',
    'commission' => 'financial', 'staff_resolutions' => 'risk', 'provider_reversals' => 'risk',
];
$reportRoles = [
    'financial' => ['OWN', 'ADM', 'FIN', 'RPT', 'RO'], 'operations' => ['OWN', 'ADM', 'SUP', 'RPT', 'RO'],
    'performance' => ['OWN', 'ADM', 'AGM', 'RPT', 'RO'], 'risk' => ['OWN', 'ADM', 'RSK', 'RPT', 'RO'],
];

$rows = [
    ['deposits', false, ['deposits.view', 'deposits.view_details', 'deposits.view_pending', 'deposits.view_confirmed', 'deposits.view_expired', 'deposits.view_payment_not_found'], $all],
    ['deposits', true, ['deposits.view_player_details', 'deposits.view_payment_proof'], ['OWN', 'RSK', 'SUP']],
    ['deposits', true, ['deposits.export', 'customized_deposits.export', 'manual_deposits.export'], ['OWN', 'FIN', 'RPT']],
    ['deposits', true, ['deposits.resolve_on_behalf_confirm'], ['OWN', 'FIN', 'RSK']],
    ['deposits', true, ['deposits.resolve_on_behalf_pnf'], ['OWN', 'RSK', 'SUP']],
    ['deposits', false, ['customized_deposits.view', 'customized_deposits.view_details', 'manual_deposits.view', 'manual_deposits.view_related_transaction'], $all],
    ['withdrawals', false, ['withdrawals.view', 'withdrawals.view_details', 'withdrawals.view_pending', 'withdrawals.view_confirmed', 'withdrawals.view_cancelled'], $all],
    ['withdrawals', true, ['withdrawals.view_sensitive'], ['OWN', 'RSK', 'SUP']],
    ['withdrawals', true, ['withdrawals.export'], ['OWN', 'FIN', 'RPT']],
    ['withdrawals', true, ['withdrawals.cancel', 'withdrawals.reassign'], ['OWN', 'AGM', 'RSK', 'SUP']],
    ['withdrawals', true, ['withdrawals.freeze'], ['OWN', 'RSK', 'SUP']],
    ['withdrawals', true, ['withdrawals.resolve_frozen_paid', 'withdrawals.resolve_frozen_unpaid_redirect', 'withdrawals.resolve_frozen_unpaid_cancel', 'withdrawals.resolve_post_payout_exception'], ['OWN', 'FIN', 'RSK']],
    ['reasons', false, ['withdrawal_reasons.view'], $all],
    ['reasons', false, ['withdrawal_reasons.create', 'withdrawal_reasons.edit', 'withdrawal_reasons.activate_deactivate', 'withdrawal_reasons.reorder'], ['OWN', 'ADM', 'AGM']],
    ['reasons', true, ['withdrawal_reasons.configure_action', 'withdrawal_reasons.configure_performance_impact'], ['OWN', 'RSK']],
    ['agents', false, ['agents.view', 'agents.view_activity', 'agents.view_performance'], $all],
    ['agents', false, ['agents.create', 'agents.edit', 'agents.activate', 'agents.suspend'], ['OWN', 'ADM', 'AGM']],
    ['agents', true, ['agents.block', 'agents.risk_freeze', 'agents.release_risk_freeze'], ['OWN', 'RSK']],
    ['agents', false, ['agents.view_balance'], ['OWN', 'FIN', 'AGM', 'RSK', 'SUP', 'RPT']],
    ['agents', false, ['agents.view_ledger'], ['OWN', 'FIN', 'AGM', 'RSK', 'RPT']],
    ['money', true, ['agents.topup_balance', 'agents.deduct_balance'], ['OWN', 'FIN']],
    ['agents', true, ['agents.reparent'], ['OWN', 'AGM']],
    ['agents', true, ['agents.limits.override'], ['OWN', 'AGM', 'RSK']],
    ['payment_accounts', false, ['agent_payment_accounts.view', 'agent_payment_accounts.view_history'], ['OWN', 'ADM', 'AGM', 'RSK', 'SUP']],
    ['payment_accounts', false, ['agent_payment_accounts.add', 'agent_payment_accounts.edit', 'agent_payment_accounts.remove', 'agent_payment_accounts.activate', 'agent_payment_accounts.deactivate'], ['OWN', 'AGM']],
    ['payment_accounts', true, ['agent_payment_accounts.approve'], ['OWN', 'RSK']],
    ['money', true, ['ledger.adjust'], ['OWN', 'FIN']],
    ['money', true, ['ledger.reverse', 'ledger.create_pending_reversal'], ['OWN', 'RSK']],
    ['money', true, ['ledger.export'], ['OWN', 'FIN', 'RPT']],
    ['money', false, ['commission.view'], ['OWN', 'FIN', 'AGM', 'RPT']],
    ['money', true, ['commission.post'], ['OWN', 'FIN']],
    ['ranking', false, ['ranking.view'], ['OWN', 'ADM', 'AGM', 'RSK', 'RPT', 'RO']],
    ['ranking', false, ['ranking.view_scores', 'ranking.view_history', 'ranking.simulate'], ['OWN', 'ADM', 'AGM', 'RSK', 'RPT']],
    ['ranking', true, ['ranking.configure_weights', 'ranking.configure_schedule', 'ranking.configure_timezone', 'ranking.configure_confidence', 'ranking.restore_defaults'], ['OWN', 'ADM']],
    ['ranking', true, ['ranking.run_now', 'ranking.override_agent', 'ranking.remove_override'], ['OWN', 'AGM']],
    ['ranking', false, ['ranking.export'], ['OWN', 'AGM', 'RPT']],
    ['routing', false, ['routing.view', 'presence.view'], ['OWN', 'ADM', 'AGM', 'RSK', 'SUP', 'RPT', 'RO']],
    ['routing', true, ['routing.configure_deposit', 'routing.configure_withdrawal', 'routing.configure_capacity', 'routing.configure_timeouts', 'routing.configure_reassignment', 'routing.restore_defaults'], ['OWN', 'ADM', 'AGM']],
    ['routing', false, ['presence.configure'], ['OWN', 'ADM', 'AGM']],
    ['fraud', false, array_merge(['fraud.rules.view'], array_map(static fn (string $p): string => "fraud.$p.view", $fraudPages)), ['OWN', 'AGM', 'RSK', 'SUP', 'RPT']],
    ['fraud', true, ['fraud.rules.edit', 'fraud.thresholds.edit'], ['OWN', 'RSK']],
    ['fraud', false, ['fraud.flag_agent'], ['OWN', 'RSK']],
    ['fraud', false, ['fraud.flag_transaction'], ['OWN', 'RSK', 'SUP']],
    ['fraud', true, ['fraud.export'], ['OWN', 'RSK', 'RPT']],
    ['audit', false, ['audit.view_operational'], ['OWN', 'AGM', 'RSK', 'SUP']],
    ['audit', false, ['audit.view_financial'], ['OWN', 'FIN', 'RSK']],
    ['audit', false, ['audit.view_permission', 'audit.view_api'], ['OWN', 'ADM']],
    ['audit', false, ['audit.view_configuration'], ['OWN', 'ADM', 'AGM']],
    ['audit', false, ['audit.view_ranking'], ['OWN', 'AGM']],
    ['support', false, ['support_lookup.view'], ['OWN', 'FIN', 'AGM', 'RSK', 'SUP']],
    ['support', true, ['support_lookup.view_sensitive'], ['OWN', 'RSK', 'SUP']],
    ['integrations', false, ['integrations.view', 'integrations.logs.view', 'integrations.test', 'integrations.credentials.view_metadata', 'integrations.webhooks.view'], ['OWN', 'ADM']],
    ['integrations', true, ['integrations.create', 'integrations.edit', 'integrations.disable', 'integrations.credentials.rotate', 'integrations.credentials.revoke', 'integrations.webhooks.edit'], ['OWN', 'ADM']],
    ['telegram', false, ['telegram.view_configuration', 'telegram.test_bot', 'telegram.view_agent_connections', 'telegram.view_delivery_logs'], ['OWN', 'ADM', 'AGM', 'SUP']],
    ['telegram', false, ['telegram.edit_bot', 'telegram.configure_notifications'], ['OWN', 'ADM']],
    ['telegram', false, ['telegram.disconnect_agent'], ['OWN', 'ADM', 'AGM', 'SUP']],
    ['settings', false, ['notifications.configure'], ['OWN', 'ADM']],
    ['settings', false, ['settings.branding.view', 'settings.financial.view', 'settings.routing.view', 'settings.presence.view', 'settings.limits.view', 'settings.notifications.view'], ['OWN', 'ADM', 'FIN', 'AGM', 'RSK', 'SUP', 'RO']],
    ['settings', true, ['settings.branding.edit', 'settings.notifications.edit'], ['OWN', 'ADM']],
    ['settings', true, ['settings.financial.edit'], ['OWN', 'FIN']],
    ['settings', true, ['settings.routing.edit', 'settings.presence.edit'], ['OWN', 'ADM', 'AGM']],
    ['settings', true, ['settings.limits.edit'], ['OWN', 'FIN', 'AGM']],
    ['organisation', true, ['roles.manage', 'users.manage', 'users.manage_overrides'], ['OWN', 'ADM']],
    ['emergency', true, ['emergency.activate', 'emergency.deactivate'], ['OWN', 'ADM', 'RSK']],
    ['settings', true, ['settings.features.edit'], ['OWN', 'ADM']],
    ['reports', false, ['reports.float_control.view'], ['OWN', 'FIN', 'RSK', 'RPT']],
    ['reports', true, ['reports.float_control.export'], ['OWN', 'FIN', 'RPT']],
    ['money', false, ['funding_requests.view'], $all],
    ['money', false, ['funding_requests.review'], ['OWN', 'FIN', 'AGM', 'SUP']],
    ['money', true, ['funding_requests.approve'], ['OWN', 'FIN']],
    // Granted to an individual agent, never to a staff role.
    ['agent_realm', true, ['manual_deposits.create', 'funding_requests.create'], []],
];
foreach ($reports as $id => $family) {
    $rows[] = ['reports', false, ["reports.$id.view"], $reportRoles[$family]];
    $rows[] = ['reports', true, ["reports.$id.export"], $family === 'financial' ? ['OWN', 'FIN', 'RPT'] : ['OWN', 'RPT']];
}

return [
    'roles' => ['OWN' => 'Tenant Owner', 'ADM' => 'Tenant Admin', 'FIN' => 'Finance Manager', 'AGM' => 'Agent Manager',
        'RSK' => 'Risk/Fraud Manager', 'SUP' => 'Support', 'RPT' => 'Reporting User', 'RO' => 'Read Only'],
    'saas_roles' => ['SAAS_OWNER' => 'Platform Owner', 'SAAS_ADMIN' => 'Platform Admin', 'SAAS_SUPPORT' => 'Platform Support'],
    'tenant' => $rows,
    'reports' => $reports,
    'fraud_pages' => $fraudPages,
    // [dangerous, key, saas roles]
    'saas' => [
        [false, 'saas.tenants.view', ['SAAS_OWNER', 'SAAS_ADMIN', 'SAAS_SUPPORT']],
        [true, 'saas.tenants.manage', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [true, 'saas.tenants.offboard', ['SAAS_OWNER']],
        [true, 'saas.grant_boundaries.manage', ['SAAS_OWNER']],
        [true, 'saas.feature_boundaries.manage', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [true, 'saas.iframe.configure', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [true, 'saas.methods.catalog', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [true, 'saas.providers.configure', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [true, 'saas.protected_reasons.manage', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [true, 'saas.users.manage', ['SAAS_OWNER']],
        [true, 'saas.agents.unblock', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [false, 'cross_tenant.fraud_analytics', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [true, 'saas.impersonate', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [false, 'saas.health.view', ['SAAS_OWNER', 'SAAS_ADMIN', 'SAAS_SUPPORT']],
        [true, 'saas.ops.manage', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [true, 'saas.emergency.platform', ['SAAS_OWNER', 'SAAS_ADMIN']],
        [false, 'saas.audit.view', ['SAAS_OWNER', 'SAAS_ADMIN']],
    ],
];
