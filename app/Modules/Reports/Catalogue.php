<?php

declare(strict_types=1);

namespace App\Modules\Reports;

/**
 * Every report: title, what the amounts mean, which moment counts as "when", and the query.
 * Player and bank details stay masked. :a and :b are the start and the end of the chosen days in the company's time zone.
 */
final class Catalogue
{
    private const PLAYER = "left(p.provider_player_id, 2) || '***' || right(p.provider_player_id, 2)";

    /** @return array<string, array{title: string, amounts: string, time: string, sql: string}> */
    public static function all(): array
    {
        $player = self::PLAYER;
        $method = 'JOIN tenant_payment_methods m ON m.id = d.payment_method_id JOIN payment_methods_catalog c ON c.id = m.catalog_id JOIN player_refs p ON p.id = d.player_ref_id';
        $dep = "FROM deposit_requests d $method LEFT JOIN deposit_assignments x ON x.deposit_id = d.id LEFT JOIN agents a ON a.id = x.agent_id WHERE d.tenant_id = :t AND d.finalized_at >= :a AND d.finalized_at < :b";
        $ledger = 'FROM agent_float_ledger_entries l JOIN agent_float_accounts f ON f.id = l.float_account_id JOIN agents a ON a.id = f.agent_id WHERE l.tenant_id = :t AND l.created_at >= :a AND l.created_at < :b';

        return [
            'deposits' => ['title' => 'Deposits', 'amounts' => 'Requested and confirmed amounts. Manual deposits are not included.', 'time' => 'When the deposit became final',
                'sql' => "SELECT d.finalized_at AS final_at, d.reference, d.status, a.display_name AS agent, $player AS player, c.code AS method, d.requested_amount, d.confirmed_amount, d.customization_type AS changed, d.resolved_on_behalf AS confirmed_by_staff $dep ORDER BY d.finalized_at DESC, d.id DESC"],
            'withdrawals' => ['title' => 'Withdrawals', 'amounts' => 'Amounts the agents paid out.', 'time' => 'When the withdrawal became final',
                'sql' => "SELECT d.finalized_at AS final_at, d.reference, d.status, a.display_name AS agent, $player AS player, c.code AS method, d.amount, d.redirect_count AS redirects, d.cancel_origin AS cancelled_by, d.resolved_by_staff
                    FROM withdrawal_requests d $method LEFT JOIN withdrawal_assignments x ON x.withdrawal_id = d.id AND x.revoked_at IS NULL LEFT JOIN agents a ON a.id = x.agent_id WHERE d.tenant_id = :t AND d.finalized_at >= :a AND d.finalized_at < :b ORDER BY d.finalized_at DESC, d.id DESC"],
            'customized_deposits' => ['title' => 'Deposits confirmed with another amount', 'amounts' => 'Requested and confirmed amounts.', 'time' => 'When the deposit became final',
                'sql' => "SELECT d.finalized_at AS final_at, d.reference, a.display_name AS agent, $player AS player, c.code AS method, d.requested_amount, d.confirmed_amount, d.confirmed_amount - d.requested_amount AS difference, d.customization_type AS direction $dep AND d.status = 'CONFIRMED' AND d.customization_type <> 'NONE' ORDER BY d.finalized_at DESC, d.id DESC"],
            'manual_deposits' => ['title' => 'Manual deposits', 'amounts' => 'Amounts credited to players by agents without a request.', 'time' => 'When the deposit became final',
                'sql' => "SELECT d.finalized_at AS final_at, d.reference, d.status, a.display_name AS agent, $player AS player, c.code AS method, d.amount, d.reason_code AS reason, r.reference AS earlier_deposit
                    FROM manual_deposits d $method JOIN agents a ON a.id = d.agent_id LEFT JOIN deposit_requests r ON r.id = d.related_deposit_id WHERE d.tenant_id = :t AND d.finalized_at >= :a AND d.finalized_at < :b ORDER BY d.finalized_at DESC, d.id DESC"],
            'payment_not_found' => ['title' => 'Payment not found', 'amounts' => 'Requested amounts. Nothing was credited.', 'time' => 'When the deposit became final',
                'sql' => "SELECT d.finalized_at AS final_at, d.reference, a.display_name AS agent, $player AS player, c.code AS method, d.requested_amount, d.resolved_on_behalf AS answered_by_staff $dep AND d.status = 'PAYMENT_NOT_FOUND' ORDER BY d.finalized_at DESC, d.id DESC"],
            'agent_balances' => ['title' => 'Agent balances', 'amounts' => 'Balances at this moment.', 'time' => 'Now; the chosen days are ignored',
                'sql' => "SELECT a.display_name AS agent, a.public_ref AS agent_ref, a.status, f.ledger_balance AS balance, x.reserved, y.locked, f.ledger_balance - x.reserved - y.locked AS available, z.debt FROM agent_float_accounts f JOIN agents a ON a.id = f.agent_id
                    CROSS JOIN LATERAL (SELECT coalesce(sum(amount), 0) AS reserved FROM routing_exposures WHERE float_account_id = f.id AND status = 'ACTIVE') x CROSS JOIN LATERAL (SELECT coalesce(sum(amount), 0) AS locked FROM float_holds WHERE float_account_id = f.id AND status = 'ACTIVE') y
                    CROSS JOIN LATERAL (SELECT coalesce(sum(amount), 0) AS debt FROM pending_reversals WHERE float_account_id = f.id AND status = 'OUTSTANDING') z WHERE f.tenant_id = :t AND :a IS NOT NULL AND :b IS NOT NULL ORDER BY a.display_name, a.id", ],
            'agent_ledger' => ['title' => 'Balance entries', 'amounts' => 'Plus adds to the agent balance, minus takes away.', 'time' => 'When the entry was written',
                'sql' => "SELECT l.created_at AS at, a.display_name AS agent, l.entry_type AS type, l.amount, l.balance_after, coalesce(l.transaction_reference, l.operation_reference) AS reference, l.reason, l.bank_ref AS bank_reference $ledger ORDER BY l.id DESC"],
            'corrections' => ['title' => 'Corrections and reversals', 'amounts' => 'Plus adds to the agent balance, minus takes away.', 'time' => 'When the entry was written',
                'sql' => "SELECT l.created_at AS at, a.display_name AS agent, l.entry_type AS type, l.amount, l.operation_reference AS reference, l.reason, l.reversal_of AS corrects_entry, u.display_name AS staff FROM agent_float_ledger_entries l JOIN agent_float_accounts f ON f.id = l.float_account_id JOIN agents a ON a.id = f.agent_id
                    LEFT JOIN tenant_users u ON u.id = l.actor_id AND l.actor_type = 'TENANT_USER' WHERE l.tenant_id = :t AND l.created_at >= :a AND l.created_at < :b AND l.entry_type IN ('ADJUSTMENT_CREDIT','ADJUSTMENT_DEBIT','REVERSAL') ORDER BY l.id DESC", ],
            'commission' => ['title' => 'Commission paid', 'amounts' => 'Commission added to agent balances.', 'time' => 'When the entry was written',
                'sql' => "SELECT l.created_at AS at, a.display_name AS agent, l.amount, l.operation_reference AS reference, l.reason $ledger AND l.entry_type = 'COMMISSION_CREDIT' ORDER BY l.id DESC"],
            'funding' => ['title' => 'Top-up and cash-out requests', 'amounts' => 'Requested amounts. Only EXECUTED requests changed a balance.', 'time' => 'When the agent asked',
                'sql' => 'SELECT r.created_at AS asked_at, r.reference, r.kind, r.status, a.display_name AS agent, r.amount, r.agent_bank_ref AS bank_reference, v.display_name AS reviewer, u.display_name AS decided_by, r.executed_at FROM float_funding_requests r JOIN agents a ON a.id = r.agent_id
                    LEFT JOIN tenant_users v ON v.id = r.reviewer_id LEFT JOIN tenant_users u ON u.id = r.decided_by WHERE r.tenant_id = :t AND r.created_at >= :a AND r.created_at < :b ORDER BY r.id DESC', ],
            'closing' => ['title' => 'Daily closing per agent', 'amounts' => 'Opening + movements = closing, from the balance entries.', 'time' => 'When the entries were written',
                'sql' => "SELECT a.display_name AS agent, a.public_ref AS agent_ref, coalesce(sum(l.amount) FILTER (WHERE l.created_at < :a), 0) AS opening, coalesce(sum(l.amount) FILTER (WHERE l.created_at >= :a AND l.entry_type IN ('DEPOSIT_DEBIT','MANUAL_DEPOSIT_DEBIT')), 0) AS deposits,
                    coalesce(sum(l.amount) FILTER (WHERE l.created_at >= :a AND l.entry_type LIKE 'WITHDRAWAL%'), 0) AS withdrawals, coalesce(sum(l.amount) FILTER (WHERE l.created_at >= :a AND l.entry_type = 'ADMIN_TOPUP'), 0) AS top_ups,
                    coalesce(sum(l.amount) FILTER (WHERE l.created_at >= :a AND l.entry_type = 'ADMIN_DEDUCTION'), 0) AS cash_outs, coalesce(sum(l.amount) FILTER (WHERE l.created_at >= :a AND l.entry_type = 'COMMISSION_CREDIT'), 0) AS commission,
                    coalesce(sum(l.amount) FILTER (WHERE l.created_at >= :a AND l.entry_type IN ('ADJUSTMENT_CREDIT','ADJUSTMENT_DEBIT','REVERSAL')), 0) AS corrections, coalesce(sum(l.amount), 0) AS closing
                    FROM agent_float_accounts f JOIN agents a ON a.id = f.agent_id LEFT JOIN agent_float_ledger_entries l ON l.float_account_id = f.id AND l.created_at < :b WHERE f.tenant_id = :t GROUP BY a.id ORDER BY a.display_name, a.id", ],
            'agent_performance' => ['title' => 'Agent work', 'amounts' => 'Sums of confirmed amounts.', 'time' => 'When the transaction became final',
                'sql' => "SELECT a.display_name AS agent, d.*, w.* FROM agents a CROSS JOIN LATERAL (SELECT count(*) FILTER (WHERE d.status = 'CONFIRMED') AS deposits_confirmed, coalesce(sum(d.confirmed_amount), 0) AS deposit_amount, count(*) FILTER (WHERE d.status = 'PAYMENT_NOT_FOUND') AS payment_not_found,
                      count(*) FILTER (WHERE d.sla_alerted_at IS NOT NULL) AS answered_late, round(avg(extract(epoch FROM d.finalized_at - d.submitted_at)))::int AS average_answer_seconds FROM deposit_assignments x JOIN deposit_requests d ON d.id = x.deposit_id WHERE x.agent_id = a.id AND d.finalized_at >= :a AND d.finalized_at < :b) d
                    CROSS JOIN LATERAL (SELECT count(*) FILTER (WHERE w.status IN ('CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT') AND x.revoked_at IS NULL) AS withdrawals_paid, coalesce(sum(w.amount) FILTER (WHERE w.status IN ('CONFIRMED','EXCEPTION_RESOLVED_CREDIT_AGENT') AND x.revoked_at IS NULL), 0) AS withdrawal_amount,
                      count(*) FILTER (WHERE x.revoked_at IS NOT NULL) AS withdrawals_given_up FROM withdrawal_assignments x JOIN withdrawal_requests w ON w.id = x.withdrawal_id WHERE x.agent_id = a.id AND w.finalized_at >= :a AND w.finalized_at < :b) w WHERE a.tenant_id = :t ORDER BY d.deposit_amount + w.withdrawal_amount DESC, a.id", ],
            'ranking_history' => ['title' => 'Ranking history', 'amounts' => 'No amounts.', 'time' => 'When the ranking was published',
                'sql' => 'SELECT r.calculated_at AS at, r.period_key AS period, r.domain, r.rank, a.display_name AS agent, r.score, r.previous_rank, r.config_version FROM agent_ranking_snapshots r JOIN agents a ON a.id = r.agent_id WHERE r.tenant_id = :t AND r.calculated_at >= :a AND r.calculated_at < :b ORDER BY r.id DESC'],
            'agent_activity' => ['title' => 'Online time', 'amounts' => 'No amounts. Times in minutes.', 'time' => 'Day in the company time zone',
                'sql' => 'SELECT (x.period_start AT TIME ZONE t.timezone)::date AS day, a.display_name AS agent, x.connected_seconds / 60 AS online, x.active_screen_seconds / 60 AS active, x.idle_seconds / 60 AS idle, x.away_seconds / 60 AS away, x.processing_seconds / 60 AS paying, x.availability_pct AS available_percent
                    FROM agent_presence_aggregates x JOIN agents a ON a.id = x.agent_id JOIN tenants t ON t.id = x.tenant_id WHERE x.tenant_id = :t AND x.period_start >= :a AND x.period_start < :b ORDER BY x.period_start DESC, a.display_name', ],
            'payment_account_history' => ['title' => 'Changes of payment accounts', 'amounts' => 'No amounts.', 'time' => 'When the change was asked for',
                'sql' => 'SELECT q.created_at AS at, a.display_name AS agent, c.code AS method, v.version_no AS version, v.account_holder AS holder, v.account_number_masked AS number, q.status, u.display_name AS decided_by, q.note FROM agent_payment_account_approvals q JOIN agent_payment_account_versions v ON v.id = q.requested_version_id
                    JOIN agent_payment_accounts p ON p.id = q.account_id JOIN agents a ON a.id = p.agent_id JOIN tenant_payment_methods m ON m.id = p.payment_method_id JOIN payment_methods_catalog c ON c.id = m.catalog_id LEFT JOIN tenant_users u ON u.id = q.decided_by WHERE q.tenant_id = :t AND q.created_at >= :a AND q.created_at < :b ORDER BY q.id DESC', ],
            'agent_hierarchy' => ['title' => 'Changes of the agent structure', 'amounts' => 'No amounts.', 'time' => 'When the change started',
                'sql' => 'SELECT h.effective_from AS since, h.effective_to AS until, a.display_name AS agent, p.display_name AS above, u.display_name AS changed_by FROM agent_hierarchy_history h JOIN agents a ON a.id = h.agent_id LEFT JOIN agents p ON p.id = h.parent_agent_id LEFT JOIN tenant_users u ON u.id = h.actor_id
                    WHERE h.tenant_id = :t AND h.effective_from >= :a AND h.effective_from < :b ORDER BY h.id DESC', ],
            'fraud_signals' => ['title' => 'Fraud signals', 'amounts' => 'No amounts.', 'time' => 'When the signal was raised',
                'sql' => 'SELECT s.occurred_at AS at, s.rule_key AS rule, s.severity, s.subject_type, coalesce(a.display_name, u.display_name, s.subject_id::text) AS subject, s.evidence::text AS evidence FROM fraud_signals s LEFT JOIN agents a ON s.subject_type = \'AGENT\' AND a.id = s.subject_id AND a.tenant_id = s.tenant_id
                    LEFT JOIN tenant_users u ON s.subject_type = \'STAFF\' AND u.id = s.subject_id AND u.tenant_id = s.tenant_id WHERE s.tenant_id = :t AND s.occurred_at >= :a AND s.occurred_at < :b ORDER BY s.id DESC', ],
            'integration_health' => ['title' => 'Calls to the betting site', 'amounts' => 'No amounts.', 'time' => 'When the call was planned',
                'sql' => "SELECT o.created_at::date AS day, o.operation_type AS operation, count(*) AS calls, count(*) FILTER (WHERE o.status = 'SUCCESS') AS good, count(*) FILTER (WHERE o.status = 'FAILED') AS refused, count(*) FILTER (WHERE o.status IN ('AMBIGUOUS','PENDING','IN_FLIGHT')) AS open, max(o.attempt_count) AS most_attempts
                    FROM provider_operations o WHERE o.tenant_id = :t AND o.created_at >= :a AND o.created_at < :b GROUP BY 1, 2 ORDER BY 1 DESC, 2", ],
            'staff_resolutions' => ['title' => 'Decisions by staff', 'amounts' => 'No amounts.', 'time' => 'When the second person decided',
                'sql' => "SELECT q.decided_at AS at, q.action_type AS decision, q.resource_ref AS reference, q.status, i.display_name AS asked_by, v.display_name AS decided_by, q.reason FROM dual_approval_requests q LEFT JOIN tenant_users i ON i.id = q.initiated_by AND q.initiated_by_realm = 'TENANT'
                    LEFT JOIN tenant_users v ON v.id = q.approved_by WHERE q.tenant_id = :t AND q.decided_at >= :a AND q.decided_at < :b ORDER BY q.decided_at DESC, q.id DESC", ],
            'provider_reversals' => ['title' => 'Deposits taken back by the betting site', 'amounts' => 'Confirmed amounts of these deposits.', 'time' => 'When the betting site told us',
                'sql' => "SELECT d.provider_reversal_reported_at AS at, d.reference, a.display_name AS agent, d.confirmed_amount AS amount, d.provider_reversal_status AS result FROM deposit_requests d JOIN deposit_assignments x ON x.deposit_id = d.id JOIN agents a ON a.id = x.agent_id
                    WHERE d.tenant_id = :t AND d.provider_reversal_status <> 'NONE' AND d.provider_reversal_reported_at >= :a AND d.provider_reversal_reported_at < :b
                    UNION ALL SELECT d.provider_reversal_reported_at, d.reference, a.display_name, d.amount, d.provider_reversal_status FROM manual_deposits d JOIN agents a ON a.id = d.agent_id WHERE d.tenant_id = :t AND d.provider_reversal_status <> 'NONE' AND d.provider_reversal_reported_at >= :a AND d.provider_reversal_reported_at < :b ORDER BY 1 DESC", ],
        ];
    }
}
