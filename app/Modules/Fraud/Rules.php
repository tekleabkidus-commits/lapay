<?php

declare(strict_types=1);

namespace App\Modules\Fraud;

/**
 * The 23 things the system watches for. Every rule only raises a signal for a person to look at:
 * no rule blocks anybody and no rule moves money (owner decision 15).
 *
 * The queries run once an hour. ":t" is the company; other names are the numbers of "config", which each company may change.
 * A query returns subject_type, subject_id and any facts worth showing.
 */
final class Rules
{
    /** @var array<string, array{title: string, page: string, severity: string, config: array<string, int|float>, sql: ?string}> */
    public const ALL = [
        'S1' => ['title' => 'Bank reference used twice', 'page' => 'duplicate_refs', 'severity' => 'HIGH', 'config' => [], 'sql' => null],
        'S2' => ['title' => 'Bank reference seen at another company', 'page' => 'duplicate_refs', 'severity' => 'HIGH', 'config' => ['days' => 30], 'sql' => null],
        'S3' => ['title' => 'Many deposits confirmed with a different amount', 'page' => 'customized_deposits', 'severity' => 'MEDIUM', 'config' => ['days' => 7, 'min_count' => 10, 'pct' => 30],
            'sql' => "SELECT 'AGENT' AS subject_type, a.agent_id AS subject_id, count(*) AS deposits, count(*) FILTER (WHERE d.customization_type <> 'NONE') AS changed
                FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id WHERE a.tenant_id = :t AND d.status = 'CONFIRMED' AND d.finalized_at > now() - make_interval(days => :days)
                GROUP BY a.agent_id HAVING count(*) >= :min_count AND 100.0 * count(*) FILTER (WHERE d.customization_type <> 'NONE') / count(*) >= :pct", ],
        'S4' => ['title' => 'Same agent and player again and again', 'page' => 'repeated_pairs', 'severity' => 'MEDIUM', 'config' => ['days' => 1, 'min_count' => 10],
            'sql' => "SELECT 'AGENT' AS subject_type, a.agent_id AS subject_id, d.player_ref_id AS player_id, count(*) AS deposits, sum(d.confirmed_amount) AS amount
                FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id WHERE a.tenant_id = :t AND d.status = 'CONFIRMED' AND d.finalized_at > now() - make_interval(days => :days)
                GROUP BY a.agent_id, d.player_ref_id HAVING count(*) >= :min_count", ],
        'S5' => ['title' => 'Amount increased just after a top-up', 'page' => 'customized_deposits', 'severity' => 'MEDIUM', 'config' => ['days' => 1, 'minutes' => 30, 'min_count' => 1],
            'sql' => "SELECT 'AGENT' AS subject_type, a.agent_id AS subject_id, count(*) AS times FROM deposit_assignments a
                JOIN deposit_requests d ON d.id = a.deposit_id AND d.customization_type = 'UPWARD' AND d.status = 'CONFIRMED' AND d.finalized_at > now() - make_interval(days => :days)
                WHERE a.tenant_id = :t AND EXISTS (SELECT 1 FROM agent_float_ledger_entries l JOIN agent_float_accounts f ON f.id = l.float_account_id
                  WHERE f.agent_id = a.agent_id AND l.entry_type = 'ADMIN_TOPUP' AND l.created_at BETWEEN d.finalized_at - make_interval(mins => :minutes) AND d.finalized_at)
                GROUP BY a.agent_id HAVING count(*) >= :min_count", ],
        'S6' => ['title' => 'Many manual deposits compared with normal ones', 'page' => 'manual_deposits', 'severity' => 'MEDIUM', 'config' => ['days' => 7, 'min_count' => 5, 'pct' => 30],
            'sql' => "SELECT 'AGENT' AS subject_type, m.agent_id AS subject_id, count(*) AS manual, (SELECT count(*) FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id
                  WHERE a.agent_id = m.agent_id AND d.status = 'CONFIRMED' AND d.finalized_at > now() - make_interval(days => :days)) AS routed
                FROM manual_deposits m WHERE m.tenant_id = :t AND m.status = 'CONFIRMED' AND m.finalized_at > now() - make_interval(days => :days) GROUP BY m.agent_id
                HAVING count(*) >= :min_count AND 100.0 * count(*) / (count(*) + (SELECT count(*) FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id
                  WHERE a.agent_id = m.agent_id AND d.status = 'CONFIRMED' AND d.finalized_at > now() - make_interval(days => :days))) >= :pct", ],
        'S7' => ['title' => 'Many "payment not found" answers', 'page' => 'payment_not_found', 'severity' => 'MEDIUM', 'config' => ['days' => 7, 'min_count' => 10, 'pct' => 20],
            'sql' => "SELECT 'AGENT' AS subject_type, a.agent_id AS subject_id, count(*) AS answered, count(*) FILTER (WHERE d.status = 'PAYMENT_NOT_FOUND') AS not_found
                FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id WHERE a.tenant_id = :t AND d.status IN ('CONFIRMED','PAYMENT_NOT_FOUND') AND d.finalized_at > now() - make_interval(days => :days)
                GROUP BY a.agent_id HAVING count(*) >= :min_count AND 100.0 * count(*) FILTER (WHERE d.status = 'PAYMENT_NOT_FOUND') / count(*) >= :pct", ],
        'S8' => ['title' => 'Money goes in and straight out again', 'page' => 'circular_flows', 'severity' => 'HIGH', 'config' => ['hours' => 24, 'pct' => 90, 'min_count' => 2],
            'sql' => "SELECT 'PLAYER' AS subject_type, d.player_ref_id AS subject_id, count(DISTINCT d.id) AS deposits, count(DISTINCT w.id) AS withdrawals
                FROM deposit_requests d JOIN withdrawal_requests w ON w.player_ref_id = d.player_ref_id AND w.status = 'CONFIRMED' AND w.created_at BETWEEN d.finalized_at AND d.finalized_at + make_interval(hours => :hours)
                  AND w.amount >= d.confirmed_amount * :pct / 100 AND w.amount <= d.confirmed_amount * 1.1
                WHERE d.tenant_id = :t AND d.status = 'CONFIRMED' AND d.finalized_at > now() - interval '7 days' GROUP BY d.player_ref_id HAVING count(DISTINCT d.id) >= :min_count", ],
        'S9' => ['title' => 'Most of an agent\'s volume comes from one player', 'page' => 'concentration', 'severity' => 'LOW', 'config' => ['days' => 7, 'min_count' => 20, 'pct' => 50],
            'sql' => "WITH x AS (SELECT a.agent_id, d.player_ref_id, count(*) AS n FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id
                  WHERE a.tenant_id = :t AND d.status = 'CONFIRMED' AND d.finalized_at > now() - make_interval(days => :days) GROUP BY 1, 2)
                SELECT 'AGENT' AS subject_type, agent_id AS subject_id, sum(n) AS deposits, max(n) AS from_one_player FROM x GROUP BY agent_id HAVING sum(n) >= :min_count AND 100.0 * max(n) / sum(n) >= :pct", ],
        'S10' => ['title' => 'Agent passes on many withdrawals', 'page' => 'velocity', 'severity' => 'MEDIUM', 'config' => ['days' => 7, 'min_count' => 10, 'pct' => 30],
            'sql' => "SELECT 'AGENT' AS subject_type, agent_id AS subject_id, count(*) AS assigned, count(*) FILTER (WHERE revoke_cause LIKE 'REASON:%' OR revoke_cause = 'ACCEPT_TIMEOUT') AS passed_on
                FROM withdrawal_assignments WHERE tenant_id = :t AND assigned_at > now() - make_interval(days => :days) GROUP BY agent_id
                HAVING count(*) >= :min_count AND 100.0 * count(*) FILTER (WHERE revoke_cause LIKE 'REASON:%' OR revoke_cause = 'ACCEPT_TIMEOUT') / count(*) >= :pct", ],
        'S11' => ['title' => 'Payout references that look made up', 'page' => 'payout_refs', 'severity' => 'MEDIUM', 'config' => ['days' => 7, 'min_count' => 3],
            'sql' => "SELECT 'AGENT' AS subject_type, a.agent_id AS subject_id, count(*) AS suspicious FROM external_transaction_refs r JOIN withdrawal_assignments a ON a.withdrawal_id = r.source_id AND a.revoked_at IS NULL
                WHERE r.tenant_id = :t AND r.usage_type = 'WITHDRAWAL_PAYOUT' AND r.created_at > now() - make_interval(days => :days)
                  AND (length(r.ref_norm) < 6 OR r.ref_norm ~ '^(.)\\1+$' OR r.ref_norm ~ '^(0?123456789?|ABCDEF|TEST|XXXX)')
                GROUP BY a.agent_id HAVING count(*) >= :min_count", ],
        'S12' => ['title' => 'Two agents share one bank account', 'page' => 'payment_accounts', 'severity' => 'HIGH', 'config' => [],
            'sql' => "SELECT DISTINCT 'AGENT' AS subject_type, p.agent_id AS subject_id, p2.agent_id AS other_agent_id FROM agent_payment_accounts p JOIN agent_payment_account_versions v ON v.id = p.current_version_id JOIN player_pii_vault x ON x.id = v.pii_vault_id
                JOIN player_pii_vault y ON y.tenant_id = x.tenant_id AND y.search_token = x.search_token AND y.class = x.class JOIN agent_payment_account_versions v2 ON v2.pii_vault_id = y.id
                JOIN agent_payment_accounts p2 ON p2.current_version_id = v2.id AND p2.agent_id <> p.agent_id AND p2.status = 'ACTIVE' WHERE p.tenant_id = :t AND p.status = 'ACTIVE'", ],
        'S13' => ['title' => 'Online all day without a pause', 'page' => 'presence', 'severity' => 'LOW', 'config' => ['hours' => 18],
            'sql' => "SELECT 'AGENT' AS subject_type, agent_id AS subject_id, max(active_screen_seconds) / 3600 AS active_hours FROM agent_presence_aggregates
                WHERE tenant_id = :t AND period_start > now() - interval '2 days' AND active_screen_seconds > :hours * 3600 AND idle_seconds < 600 GROUP BY agent_id", ],
        'S14' => ['title' => 'Staff member confirms often for agents', 'page' => 'velocity', 'severity' => 'HIGH', 'config' => ['days' => 1, 'min_count' => 5],
            'sql' => "SELECT 'STAFF' AS subject_type, initiated_by AS subject_id, count(*) AS requests FROM dual_approval_requests WHERE tenant_id = :t AND action_type = 'DEPOSIT_CONFIRM_ON_BEHALF' AND initiated_by_realm = 'TENANT'
                AND created_at > now() - make_interval(days => :days) GROUP BY initiated_by HAVING count(*) >= :min_count", ],
        'S15' => ['title' => 'Many balance changes by one staff member', 'page' => 'velocity', 'severity' => 'HIGH', 'config' => ['days' => 1, 'min_count' => 15],
            'sql' => "SELECT 'STAFF' AS subject_type, actor_id AS subject_id, count(*) AS changes, sum(abs(amount)) AS amount FROM agent_float_ledger_entries WHERE tenant_id = :t AND actor_type = 'TENANT_USER'
                AND created_at > now() - make_interval(days => :days) GROUP BY actor_id HAVING count(*) >= :min_count", ],
        'S16' => ['title' => 'Powerful rights were changed', 'page' => 'dashboard', 'severity' => 'MEDIUM', 'config' => [], 'sql' => null],
        'S17' => ['title' => 'Many frozen withdrawals decided by one person', 'page' => 'payout_refs', 'severity' => 'MEDIUM', 'config' => ['days' => 7, 'min_count' => 5],
            'sql' => "SELECT 'STAFF' AS subject_type, initiated_by AS subject_id, count(*) AS decisions FROM dual_approval_requests WHERE tenant_id = :t AND action_type = 'FROZEN_EXIT' AND initiated_by_realm = 'TENANT' AND status = 'EXECUTED'
                AND created_at > now() - make_interval(days => :days) GROUP BY initiated_by HAVING count(*) >= :min_count", ],
        'S18' => ['title' => 'Many amounts just under the limit', 'page' => 'amount_patterns', 'severity' => 'LOW', 'config' => ['days' => 7, 'min_count' => 5, 'pct' => 95],
            'sql' => "SELECT 'PLAYER' AS subject_type, d.player_ref_id AS subject_id, count(*) AS near_limit FROM deposit_requests d WHERE d.tenant_id = :t AND d.created_at > now() - make_interval(days => :days)
                AND d.requested_amount >= :pct / 100.0 * coalesce((SELECT l.value FROM tenant_limits l WHERE l.tenant_id = :t AND l.limit_key = 'deposit_max' AND l.payment_method_id IS NULL), 125000)
                GROUP BY d.player_ref_id HAVING count(*) >= :min_count", ],
        'S19' => ['title' => 'Player cancels many withdrawals', 'page' => 'velocity', 'severity' => 'LOW', 'config' => ['days' => 1, 'min_count' => 3],
            'sql' => "SELECT 'PLAYER' AS subject_type, player_ref_id AS subject_id, count(*) AS cancelled FROM withdrawal_requests WHERE tenant_id = :t AND cancel_origin = 'PLAYER' AND created_at > now() - make_interval(days => :days)
                GROUP BY player_ref_id HAVING count(*) >= :min_count", ],
        'S20' => ['title' => 'Betting site takes back many credits', 'page' => 'provider_anomalies', 'severity' => 'HIGH', 'config' => ['days' => 7, 'min_count' => 3],
            'sql' => "SELECT 'INTEGRATION' AS subject_type, integration_id AS subject_id, count(*) AS taken_back FROM deposit_requests WHERE tenant_id = :t AND provider_reversal_status <> 'NONE' AND provider_reversal_reported_at > now() - make_interval(days => :days)
                GROUP BY integration_id HAVING count(*) >= :min_count", ],
        'S21' => ['title' => 'Large activity in the last minutes of the day', 'page' => 'amount_patterns', 'severity' => 'LOW', 'config' => ['minutes' => 10, 'min_count' => 5, 'days' => 7],
            'sql' => "SELECT 'AGENT' AS subject_type, a.agent_id AS subject_id, count(*) AS deposits FROM deposit_assignments a JOIN deposit_requests d ON d.id = a.deposit_id JOIN tenants t ON t.id = d.tenant_id
                WHERE a.tenant_id = :t AND d.status = 'CONFIRMED' AND d.finalized_at > now() - make_interval(days => :days) AND (d.finalized_at AT TIME ZONE t.timezone)::time > ('24:00:00'::time - make_interval(mins => :minutes))::time
                GROUP BY a.agent_id HAVING count(*) >= :min_count", ],
        'S22' => ['title' => 'Top-up followed quickly by a cash-out', 'page' => 'circular_flows', 'severity' => 'MEDIUM', 'config' => ['hours' => 24, 'days' => 7, 'min_count' => 1],
            'sql' => "SELECT 'AGENT' AS subject_type, c.agent_id AS subject_id, count(*) AS times FROM float_funding_requests c WHERE c.tenant_id = :t AND c.kind = 'CASHOUT' AND c.status = 'EXECUTED' AND c.executed_at > now() - make_interval(days => :days)
                AND EXISTS (SELECT 1 FROM float_funding_requests u WHERE u.agent_id = c.agent_id AND u.kind = 'TOPUP' AND u.status = 'EXECUTED' AND u.executed_at BETWEEN c.executed_at - make_interval(hours => :hours) AND c.executed_at)
                GROUP BY c.agent_id HAVING count(*) >= :min_count", ],
        'S23' => ['title' => 'Same proof picture used again', 'page' => 'duplicate_refs', 'severity' => 'HIGH', 'config' => ['days' => 30],
            'sql' => "SELECT 'TRANSACTION' AS subject_type, max(s.deposit_id) AS subject_id, count(DISTINCT s.deposit_id) AS deposits FROM deposit_payment_submissions s JOIN files f ON f.id = s.proof_file_id
                WHERE s.tenant_id = :t AND f.created_at > now() - make_interval(days => :days) GROUP BY f.digest HAVING count(DISTINCT s.deposit_id) > 1", ],
    ];
}
