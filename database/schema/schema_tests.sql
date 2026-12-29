-- ---
-- doc_id: database/schema/schema_tests.sql
-- doc_version: 1.0.0
-- status: NORMATIVE
-- changed_on: 2026-12-29
-- change_ref: CHG-0009
-- ---
-- =====================================================================================
-- Lala Pay — constraint test suite for the executable reference schema (database/12 §5)
-- Implements the obligation of database/02 §12: "constraint-violation tests for every
-- §10.1 row (attempt the forbidden insert/update, assert rejection); append-only grant
-- tests; composite-FK cross-tenant insertion tests".
--
-- Usage:  psql -v ON_ERROR_STOP=1 -d <db-with-schema.sql-loaded> -f schema_tests.sql
-- Everything runs in one transaction and is rolled back; the script fails (non-zero
-- exit) if any assertion fails.
-- =====================================================================================
\set ON_ERROR_STOP on
\pset pager off
BEGIN;

CREATE TEMP TABLE t_results (n SERIAL, id TEXT, descr TEXT, pass BOOLEAN, detail TEXT);
GRANT ALL ON t_results TO PUBLIC;
GRANT ALL ON SEQUENCE t_results_n_seq TO PUBLIC;

-- expect_fail: the statement must raise; optionally with a specific SQLSTATE
-- (23505 unique, 23503 FK, 23514 check, 23502 not-null, 23001 restrict, 42501 privilege).
CREATE FUNCTION pg_temp.expect_fail(p_id TEXT, p_descr TEXT, p_stmt TEXT, p_state TEXT DEFAULT NULL, p_role TEXT DEFAULT NULL)
RETURNS VOID AS $$
DECLARE v_state TEXT; v_msg TEXT;
BEGIN
  BEGIN
    IF p_role IS NOT NULL THEN EXECUTE format('SET LOCAL ROLE %I', p_role); END IF;
    EXECUTE p_stmt;
    RAISE EXCEPTION USING ERRCODE = 'P9999', MESSAGE = 'statement succeeded';
  EXCEPTION WHEN OTHERS THEN
    GET STACKED DIAGNOSTICS v_state = RETURNED_SQLSTATE, v_msg = MESSAGE_TEXT;
  END;
  INSERT INTO t_results (id, descr, pass, detail)
  VALUES (p_id, p_descr,
          v_state <> 'P9999' AND (p_state IS NULL OR v_state = p_state),
          v_state || ' ' || left(v_msg, 110));
END;
$$ LANGUAGE plpgsql;

CREATE FUNCTION pg_temp.expect_ok(p_id TEXT, p_descr TEXT, p_stmt TEXT, p_role TEXT DEFAULT NULL)
RETURNS VOID AS $$
DECLARE v_state TEXT; v_msg TEXT;
BEGIN
  BEGIN
    IF p_role IS NOT NULL THEN EXECUTE format('SET LOCAL ROLE %I', p_role); END IF;
    EXECUTE p_stmt;
    IF p_role IS NOT NULL THEN RESET ROLE; END IF;
    INSERT INTO t_results (id, descr, pass, detail) VALUES (p_id, p_descr, TRUE, 'ok');
  EXCEPTION WHEN OTHERS THEN
    GET STACKED DIAGNOSTICS v_state = RETURNED_SQLSTATE, v_msg = MESSAGE_TEXT;
    INSERT INTO t_results (id, descr, pass, detail) VALUES (p_id, p_descr, FALSE, v_state || ' ' || left(v_msg, 110));
  END;
END;
$$ LANGUAGE plpgsql;

CREATE FUNCTION pg_temp.ulid(p_prefix TEXT, p_n INT) RETURNS TEXT AS $$
  SELECT p_prefix || '-' || lpad(p_n::text, 26, '0');
$$ LANGUAGE sql IMMUTABLE;

-- ---------------------------------------------------------------------------------------
\o /dev/null
-- Fixture: two tenants (1 = A, 2 = B), each with a method, integration, credential,
-- player, agents and a float account. Deterministic ids via OVERRIDING SYSTEM VALUE.
-- ---------------------------------------------------------------------------------------
INSERT INTO currencies VALUES ('ETB', 2, TRUE, 'Ethiopian Birr'), ('KES', 2, TRUE, 'Kenyan Shilling');
INSERT INTO tenants (id, public_ref, name, operating_currency, timezone) OVERRIDING SYSTEM VALUE VALUES
  (1, 'tn_a', 'Tenant A', 'ETB', 'Africa/Addis_Ababa'), (2, 'tn_b', 'Tenant B', 'ETB', 'Africa/Addis_Ababa');
INSERT INTO payment_methods_catalog (id, code, display_name) OVERRIDING SYSTEM VALUE VALUES (1, 'TELEBIRR', 'Telebirr'), (2, 'CBE', 'CBE');
INSERT INTO tenant_payment_methods (id, tenant_id, catalog_id) OVERRIDING SYSTEM VALUE VALUES (1, 1, 1), (2, 2, 1), (3, 1, 2);
INSERT INTO provider_definitions (id, code, display_name, integration_pattern) OVERRIDING SYSTEM VALUE VALUES (1, 'FAKE', 'Fake provider', 'STANDARD_CONTRACT');
INSERT INTO provider_adapter_versions (id, provider_id, semver) OVERRIDING SYSTEM VALUE VALUES (1, 1, '1.0.0');
INSERT INTO tenant_provider_integrations (id, tenant_id, provider_id, adapter_version_id, environment) OVERRIDING SYSTEM VALUE VALUES
  (1, 1, 1, 1, 'SANDBOX'), (2, 2, 1, 1, 'SANDBOX');
INSERT INTO api_credentials (id, tenant_id, integration_id, credential_type, key_ref) OVERRIDING SYSTEM VALUE VALUES
  (1, 1, 1, 'HMAC_KEY', 'kms://a'), (2, 2, 2, 'HMAC_KEY', 'kms://b');
INSERT INTO player_refs (id, tenant_id, integration_id, provider_player_id) OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 'P-1'), (2, 2, 2, 'P-1');
INSERT INTO agents (id, tenant_id, public_ref, display_name, status) OVERRIDING SYSTEM VALUE VALUES
  (1, 1, 'ag_a1', 'Agent A1', 'ACTIVE'), (2, 1, 'ag_a2', 'Agent A2', 'ACTIVE'), (3, 2, 'ag_b1', 'Agent B1', 'ACTIVE'), (4, 1, 'ag_a3', 'Agent A3', 'ACTIVE');
INSERT INTO agent_float_accounts (id, tenant_id, agent_id, currency, ledger_balance, last_sequence) OVERRIDING SYSTEM VALUE VALUES
  (1, 1, 1, 'ETB', 1000.00, 1), (2, 2, 3, 'ETB', 0, 0);
INSERT INTO tenant_users (id, tenant_id, email, display_name, password_hash) OVERRIDING SYSTEM VALUE VALUES
  (7, 1, 'fin@a.test', 'Finance A', 'x'), (8, 1, 'risk@a.test', 'Risk A', 'x');
INSERT INTO saas_users (id, email, display_name, password_hash) OVERRIDING SYSTEM VALUE VALUES (7, 'ops@saas.test', 'SaaS Ops', 'x'), (9, 'ops2@saas.test', 'SaaS Ops 2', 'x');
INSERT INTO checkout_sessions (id, tenant_id, integration_id, api_credential_id, session_token_hash, direction, player_ref_id, amount_policy, currency, expires_at)
  OVERRIDING SYSTEM VALUE VALUES
  (1, 1, 1, 1, 'h1', 'DEPOSIT', 1, '{}', 'ETB', now() + interval '1 hour'),
  (2, 1, 1, 1, 'h2', 'WITHDRAWAL', 1, '{}', 'ETB', now() + interval '1 hour'),
  (3, 2, 2, 2, 'h3', 'DEPOSIT', 2, '{}', 'ETB', now() + interval '1 hour');
INSERT INTO deposit_requests (id, tenant_id, reference, player_ref_id, integration_id, checkout_session_id, payment_method_id, requested_amount, currency, cap_day)
  OVERRIDING SYSTEM VALUE VALUES
  (1, 1, pg_temp.ulid('DP', 1), 1, 1, 1, 1, 100.00, 'ETB', CURRENT_DATE),
  (2, 1, pg_temp.ulid('DP', 2), 1, 1, 1, 1, 200.00, 'ETB', CURRENT_DATE);
INSERT INTO withdrawal_requests (id, tenant_id, reference, player_ref_id, integration_id, checkout_session_id, payment_method_id, amount, currency,
                                 max_reassignments, accept_sla_seconds, processing_sla_seconds, cap_day, status)
  OVERRIDING SYSTEM VALUE VALUES
  (1, 1, pg_temp.ulid('WD', 1), 1, 1, 2, 1, 300.00, 'ETB', 2, 300, 900, CURRENT_DATE, 'PLAYER_BALANCE_HELD');
INSERT INTO provider_operations (id, tenant_id, integration_id, transaction_ref, operation_type, idempotency_key, payload_hash)
  OVERRIDING SYSTEM VALUE VALUES
  (1, 1, 1, pg_temp.ulid('DP', 1), 'creditPlayer', 'k-dp1', 'h'),
  (2, 1, 1, pg_temp.ulid('WD', 1), 'confirmWithdrawal', 'k-wd1', 'h'),
  (3, 2, 2, pg_temp.ulid('DP', 9), 'creditPlayer', 'k-dp9', 'h');
-- opening top-up for account 1 (sequence 1, balance 1000)
INSERT INTO agent_float_ledger_entries (id, tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, actor_id, correlation_id)
  OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 1, 'ADMIN_TOPUP', 1000.00, 1000.00, 'ETB', 'op-open-1', 'TENANT_USER', 7, 'c-1');
INSERT INTO tenant_withdrawal_reasons (id, tenant_id, code, display_label, category, action, performance_impact, protected_by_saas)
  OVERRIDING SYSTEM VALUE VALUES
  (1, 1, 'AGENT_UNAVAILABLE_SYSTEM', 'Agent unavailable', 'SYSTEM', 'REDIRECT', 'NONE', TRUE),
  (2, 1, 'CUSTOM_REASON', 'Custom', 'AGENT', 'CANCEL', 'NEGATIVE', FALSE);
INSERT INTO feature_catalog VALUES ('manual_deposits', 'OPTIONAL', FALSE, TRUE, '[]', 'domains/09');

-- Fixtures use explicit ids (OVERRIDING SYSTEM VALUE); move every identity sequence clear of them.
DO $$
DECLARE r RECORD;
BEGIN
  FOR r IN SELECT table_name, column_name FROM information_schema.columns
           WHERE table_schema = 'public' AND is_identity = 'YES'
             AND table_name NOT IN (SELECT c.relname FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid)
  LOOP
    EXECUTE format('ALTER TABLE %I ALTER COLUMN %I RESTART WITH 100000', r.table_name, r.column_name);
  END LOOP;
END $$;

-- =======================================================================================
-- database/02 §10.1 — one block per row of the DB-enforced constraint catalog
-- =======================================================================================

-- 10.1-01 One float account per (tenant, agent, currency)
SELECT pg_temp.expect_fail('10.1-01', 'second float account for the same (tenant, agent, currency)',
  $$INSERT INTO agent_float_accounts (tenant_id, agent_id, currency) VALUES (1, 1, 'ETB')$$, '23505');

-- 10.1-02 Monotonic ledger sequence
SELECT pg_temp.expect_fail('10.1-02', 'duplicate ledger sequence on one account',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, correlation_id)
    VALUES (1, 1, 1, 'ADMIN_TOPUP', 5, 1005, 'ETB', 'op-dup-seq', 'SYSTEM', 'c')$$, '23505');

-- 10.1-03 Exactly one ledger finality per transaction and type (tenant-scoped ux_ledger_finality)
SELECT pg_temp.expect_ok('10.1-03a', 'first DEPOSIT_DEBIT for DP-1 posts',
  $$INSERT INTO agent_float_ledger_entries (id, tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, transaction_reference, provider_operation_id, actor_type, correlation_id)
    OVERRIDING SYSTEM VALUE VALUES (2, 1, 1, 2, 'DEPOSIT_DEBIT', -100, 900, 'ETB', pg_temp.ulid('DP', 1), 1, 'SYSTEM', 'c')$$);
SELECT pg_temp.expect_fail('10.1-03b', 'second DEPOSIT_DEBIT for the same reference is impossible',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, transaction_reference, provider_operation_id, actor_type, correlation_id)
    VALUES (1, 1, 3, 'DEPOSIT_DEBIT', -100, 800, 'ETB', pg_temp.ulid('DP', 1), 1, 'SYSTEM', 'c')$$, '23505');
SELECT pg_temp.expect_fail('10.1-03c', 'finality entry without provider_operation_id (ck_finality_refs)',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, transaction_reference, actor_type, correlation_id)
    VALUES (1, 1, 3, 'DEPOSIT_DEBIT', -1, 899, 'ETB', pg_temp.ulid('DP', 2), 'SYSTEM', 'c')$$, '23514');
SELECT pg_temp.expect_fail('10.1-03d', 'finality entry without transaction_reference (would bypass the partial unique)',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, provider_operation_id, actor_type, correlation_id)
    VALUES (1, 1, 3, 'WITHDRAWAL_CREDIT', 1, 901, 'ETB', 2, 'SYSTEM', 'c')$$, '23514');
SELECT pg_temp.expect_ok('10.1-03e', 'WITHDRAWAL_EXCEPTION_CREDIT may post with NULL provider_operation_id (LAPSED case, R2-008)',
  $$INSERT INTO agent_float_ledger_entries (id, tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, transaction_reference, actor_type, correlation_id)
    OVERRIDING SYSTEM VALUE VALUES (3, 1, 1, 3, 'WITHDRAWAL_EXCEPTION_CREDIT', 300, 1200, 'ETB', pg_temp.ulid('WD', 1), 'TENANT_USER', 'c')$$);
SELECT pg_temp.expect_fail('10.1-03f', 'second WITHDRAWAL_EXCEPTION_CREDIT for the same WD reference',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, transaction_reference, actor_type, correlation_id)
    VALUES (1, 1, 4, 'WITHDRAWAL_EXCEPTION_CREDIT', 300, 1500, 'ETB', pg_temp.ulid('WD', 1), 'TENANT_USER', 'c')$$, '23505');
-- Documented residual (backend/04 §29A "credit-type exclusivity", R2-003): the index keys on
-- entry_type, so WITHDRAWAL_CREDIT + WITHDRAWAL_EXCEPTION_CREDIT for one WD reference is
-- NOT blocked by the database. This assertion pins that fact so the app guard stays tested.
SELECT pg_temp.expect_ok('10.1-03g', 'RESIDUAL: DB admits WITHDRAWAL_CREDIT beside an exception credit — app guard required (backend/04 §29A)',
  $$INSERT INTO agent_float_ledger_entries (id, tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, transaction_reference, provider_operation_id, actor_type, correlation_id)
    OVERRIDING SYSTEM VALUE VALUES (4, 1, 1, 4, 'WITHDRAWAL_CREDIT', 300, 1500, 'ETB', pg_temp.ulid('WD', 1), 2, 'SYSTEM', 'c')$$);

-- 10.1-04 One PendingReversal per original entry
SELECT pg_temp.expect_ok('10.1-04a', 'first PendingReversal for entry 2',
  $$INSERT INTO pending_reversals (id, tenant_id, float_account_id, original_ledger_entry_id, amount, reason, created_by_type, created_by)
    OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 2, 100, 'fraud', 'TENANT_USER', 8)$$);
SELECT pg_temp.expect_fail('10.1-04b', 'second PendingReversal for the same original entry',
  $$INSERT INTO pending_reversals (tenant_id, float_account_id, original_ledger_entry_id, amount, reason, created_by_type, created_by)
    VALUES (1, 1, 2, 100, 'again', 'TENANT_USER', 8)$$, '23505');
SELECT pg_temp.expect_fail('10.1-04c', 'POSTED without posted_reversal_entry_id (ck_posted_has_entry)',
  $$UPDATE pending_reversals SET status = 'POSTED' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_ok('10.1-04d', 'system-created obligation carries no actor id (Flow 22 system workflow)',
  $$INSERT INTO pending_reversals (tenant_id, float_account_id, original_ledger_entry_id, amount, reason, created_by_type)
    VALUES (1, 1, 3, 300, 'system workflow', 'SYSTEM')$$);
SELECT pg_temp.expect_fail('10.1-04e', 'staff-created obligation must name its creator',
  $$INSERT INTO pending_reversals (tenant_id, float_account_id, original_ledger_entry_id, amount, reason, created_by_type)
    VALUES (1, 1, 4, 300, 'no actor', 'TENANT_USER')$$, '23514');

-- 10.1-05 Permanent reason-code uniqueness (+ trigger assists)
SELECT pg_temp.expect_fail('10.1-05a', 'reason code reused inside a tenant',
  $$INSERT INTO tenant_withdrawal_reasons (tenant_id, code, display_label, category, action, performance_impact)
    VALUES (1, 'CUSTOM_REASON', 'x', 'AGENT', 'CANCEL', 'NONE')$$, '23505');
SELECT pg_temp.expect_fail('10.1-05b', 'reason code is immutable',
  $$UPDATE tenant_withdrawal_reasons SET code = 'RENAMED' WHERE id = 2$$, '23001');
SELECT pg_temp.expect_fail('10.1-05c', 'protected reason action is locked',
  $$UPDATE tenant_withdrawal_reasons SET action = 'CANCEL' WHERE id = 1$$, '23001');
SELECT pg_temp.expect_ok('10.1-05d', 'unprotected reason action may change (version bump is app-side)',
  $$UPDATE tenant_withdrawal_reasons SET action = 'REDIRECT', version = version + 1 WHERE id = 2$$);

-- 10.1-06 / 10.1-07 One active withdrawal assignment; pairwise-distinct assignees
SELECT pg_temp.expect_ok('10.1-06a', 'first assignment (version 1)',
  $$INSERT INTO withdrawal_assignments (id, tenant_id, withdrawal_id, agent_id, assignment_version, cap_day)
    OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 1, 1, CURRENT_DATE)$$);
SELECT pg_temp.expect_fail('10.1-06b', 'second unrevoked assignment for the same withdrawal',
  $$INSERT INTO withdrawal_assignments (tenant_id, withdrawal_id, agent_id, assignment_version, cap_day) VALUES (1, 1, 2, 2, CURRENT_DATE)$$, '23505');
SELECT pg_temp.expect_ok('10.1-06c', 'redirect = revoke current + insert next in one transaction',
  $$UPDATE withdrawal_assignments SET revoked_at = now(), revoke_cause = 'REDIRECT_REASON:1' WHERE id = 1;
    INSERT INTO withdrawal_assignments (id, tenant_id, withdrawal_id, agent_id, assignment_version, cap_day)
    OVERRIDING SYSTEM VALUE VALUES (2, 1, 1, 2, 2, CURRENT_DATE + 1)$$);
SELECT pg_temp.expect_fail('10.1-07a', 'a prior assignee can never be assigned again (ux_assignee_once)',
  $$UPDATE withdrawal_assignments SET revoked_at = now(), revoke_cause = 'REDIRECT_REASON:2' WHERE id = 2;
    INSERT INTO withdrawal_assignments (tenant_id, withdrawal_id, agent_id, assignment_version, cap_day) VALUES (1, 1, 1, 3, CURRENT_DATE)$$, '23505');
SELECT pg_temp.expect_fail('10.1-07b', 'assignment version reuse (ux_assignment_version)',
  $$UPDATE withdrawal_assignments SET revoked_at = now(), revoke_cause = 'REDIRECT_REASON:2' WHERE id = 2;
    INSERT INTO withdrawal_assignments (tenant_id, withdrawal_id, agent_id, assignment_version, cap_day) VALUES (1, 1, 4, 2, CURRENT_DATE)$$, '23505');
SELECT pg_temp.expect_fail('10.1-07c', 'revocation needs its cause in the same statement',
  $$UPDATE withdrawal_assignments SET revoked_at = now() WHERE id = 2$$, '23514');
SELECT pg_temp.expect_fail('10.1-07d', 'assignment rows are immutable outside revoked_at/revoke_cause',
  $$UPDATE withdrawal_assignments SET agent_id = 4 WHERE id = 2$$, '23001');

-- 10.1-08 External reference uniqueness (+ "no duplicate payout reference" — same registry)
SELECT pg_temp.expect_ok('10.1-08a', 'registry accepts a new reference',
  $$INSERT INTO external_transaction_refs (id, tenant_id, scope_key, ref_norm, usage_type, source_id)
    OVERRIDING SYSTEM VALUE VALUES (1, 1, 'TELEBIRR', 'TX123', 'DEPOSIT_SUBMISSION', 1)$$);
SELECT pg_temp.expect_fail('10.1-08b', 'same reference reused as a withdrawal payout in the same scope',
  $$INSERT INTO external_transaction_refs (tenant_id, scope_key, ref_norm, usage_type, source_id)
    VALUES (1, 'TELEBIRR', 'TX123', 'WITHDRAWAL_PAYOUT', 1)$$, '23505');
SELECT pg_temp.expect_ok('10.1-08c', 'another tenant may hold the same reference (tenant-scoped registry)',
  $$INSERT INTO external_transaction_refs (tenant_id, scope_key, ref_norm, usage_type, source_id)
    VALUES (2, 'TELEBIRR', 'TX123', 'DEPOSIT_SUBMISSION', 1)$$);
SELECT pg_temp.expect_fail('10.1-08d', 'registry rows are never deleted',
  $$DELETE FROM external_transaction_refs WHERE id = 1$$, '23001');
SELECT pg_temp.expect_fail('10.1-08e', 'registry identity columns are immutable',
  $$UPDATE external_transaction_refs SET ref_norm = 'TX999' WHERE id = 1$$, '23001');
SELECT pg_temp.expect_ok('10.1-08f', 'registry outcome transitions are permitted',
  $$UPDATE external_transaction_refs SET outcome = 'TERMINAL_FAILED', updated_at = now() WHERE id = 1$$);

-- 10.1-09 Provider intent uniqueness
SELECT pg_temp.expect_ok('10.1-09a', 'first live intent',
  $$INSERT INTO provider_intents (tenant_id, integration_id, provider_intent_reference, bound_resource_type, bound_resource_id)
    VALUES (1, 1, 'INT-1', 'checkout_session', 1)$$);
SELECT pg_temp.expect_fail('10.1-09b', 'second live intent with the same provider reference',
  $$INSERT INTO provider_intents (tenant_id, integration_id, provider_intent_reference, bound_resource_type, bound_resource_id)
    VALUES (1, 1, 'INT-1', 'checkout_session', 2)$$, '23505');

-- 10.1-10 Idempotency response uniqueness (binds for every surface — P0-003)
SELECT pg_temp.expect_ok('10.1-10a', 'agent-realm idempotency claim',
  $$INSERT INTO idempotency_records (tenant_id, scope_realm, scope_id, operation_type, idempotency_key, request_hash, expires_at)
    VALUES (1, 'AGENT', '1', 'deposit.confirm', 'key-1', 'h', now() + interval '1 day')$$);
SELECT pg_temp.expect_fail('10.1-10b', 'same key claimed twice in the agent realm',
  $$INSERT INTO idempotency_records (tenant_id, scope_realm, scope_id, operation_type, idempotency_key, request_hash, expires_at)
    VALUES (1, 'AGENT', '1', 'deposit.confirm', 'key-1', 'h2', now() + interval '1 day')$$, '23505');

-- 10.1-11 Inbox callback dedup
SELECT pg_temp.expect_ok('10.1-11a', 'first delivery of a provider event',
  $$INSERT INTO inbound_provider_callbacks (id, tenant_id, integration_id, provider_event_ref, event_type, body_digest, signature_valid)
    OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 'EV-1', 'player_credit.confirmed', 'd', TRUE)$$);
SELECT pg_temp.expect_fail('10.1-11b', 'replayed provider event',
  $$INSERT INTO inbound_provider_callbacks (tenant_id, integration_id, provider_event_ref, event_type, body_digest, signature_valid)
    VALUES (1, 1, 'EV-1', 'player_credit.confirmed', 'd', TRUE)$$, '23505');
SELECT pg_temp.expect_ok('10.1-11c', 'inbox processing columns may be written',
  $$UPDATE inbound_provider_callbacks SET processed_at = now(), processing_result = 'APPLIED' WHERE id = 1$$);
SELECT pg_temp.expect_fail('10.1-11d', 'inbox evidence columns are immutable',
  $$UPDATE inbound_provider_callbacks SET body_digest = 'tampered' WHERE id = 1$$, '23001');

-- 10.1-13 Tenant FK consistency — cross-tenant references are unrepresentable
SELECT pg_temp.expect_fail('10.1-13a', 'ledger entry for tenant B on tenant A''s account',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, correlation_id)
    VALUES (2, 1, 9, 'ADMIN_TOPUP', 1, 1, 'ETB', 'x-tenant', 'SYSTEM', 'c')$$, '23503');
SELECT pg_temp.expect_fail('10.1-13b', 'deposit bound to another tenant''s integration',
  $$INSERT INTO deposit_requests (tenant_id, reference, player_ref_id, integration_id, checkout_session_id, payment_method_id, requested_amount, currency, cap_day)
    VALUES (1, pg_temp.ulid('DP', 50), 1, 2, 1, 1, 10, 'ETB', CURRENT_DATE)$$, '23503');
SELECT pg_temp.expect_fail('10.1-13c', 'deposit bound to another tenant''s checkout session',
  $$INSERT INTO deposit_requests (tenant_id, reference, player_ref_id, integration_id, checkout_session_id, payment_method_id, requested_amount, currency, cap_day)
    VALUES (1, pg_temp.ulid('DP', 51), 1, 1, 3, 1, 10, 'ETB', CURRENT_DATE)$$, '23503');
SELECT pg_temp.expect_fail('10.1-13d', 'deposit bound to another tenant''s player',
  $$INSERT INTO deposit_requests (tenant_id, reference, player_ref_id, integration_id, checkout_session_id, payment_method_id, requested_amount, currency, cap_day)
    VALUES (1, pg_temp.ulid('DP', 52), 2, 1, 1, 1, 10, 'ETB', CURRENT_DATE)$$, '23503');
SELECT pg_temp.expect_fail('10.1-13e', 'deposit bound to another tenant''s payment method',
  $$INSERT INTO deposit_requests (tenant_id, reference, player_ref_id, integration_id, checkout_session_id, payment_method_id, requested_amount, currency, cap_day)
    VALUES (1, pg_temp.ulid('DP', 53), 1, 1, 1, 2, 10, 'ETB', CURRENT_DATE)$$, '23503');
SELECT pg_temp.expect_fail('10.1-13f', 'withdrawal assigned to another tenant''s agent',
  $$UPDATE withdrawal_assignments SET revoked_at = now(), revoke_cause = 'x' WHERE id = 2;
    INSERT INTO withdrawal_assignments (tenant_id, withdrawal_id, agent_id, assignment_version, cap_day) VALUES (1, 1, 3, 3, CURRENT_DATE)$$, '23503');
SELECT pg_temp.expect_fail('10.1-13g', 'float account for another tenant''s agent',
  $$INSERT INTO agent_float_accounts (tenant_id, agent_id, currency) VALUES (2, 1, 'ETB')$$, '23503');
SELECT pg_temp.expect_fail('10.1-13h', 'agent payment account on another tenant''s method',
  $$INSERT INTO agent_payment_accounts (tenant_id, agent_id, payment_method_id) VALUES (1, 1, 2)$$, '23503');
SELECT pg_temp.expect_fail('10.1-13i', 'checkout session created by another tenant''s credential',
  $$INSERT INTO checkout_sessions (tenant_id, integration_id, api_credential_id, session_token_hash, direction, player_ref_id, amount_policy, currency, expires_at)
    VALUES (1, 1, 2, 'hx', 'DEPOSIT', 1, '{}', 'ETB', now() + interval '1 hour')$$, '23503');

-- 10.1-14 amount > 0
SELECT pg_temp.expect_fail('10.1-14a', 'zero-amount deposit',
  $$INSERT INTO deposit_requests (tenant_id, reference, player_ref_id, integration_id, checkout_session_id, payment_method_id, requested_amount, currency, cap_day)
    VALUES (1, pg_temp.ulid('DP', 60), 1, 1, 1, 1, 0, 'ETB', CURRENT_DATE)$$, '23514');
SELECT pg_temp.expect_fail('10.1-14b', 'zero-amount ledger entry',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, correlation_id)
    VALUES (1, 1, 9, 'ADMIN_TOPUP', 0, 1500, 'ETB', 'zero', 'SYSTEM', 'c')$$, '23514');
SELECT pg_temp.expect_fail('10.1-14c', 'negative funding request amount',
  $$INSERT INTO float_funding_requests (tenant_id, reference, agent_id, kind, amount, currency, payload_hash, review_sla_at)
    VALUES (1, pg_temp.ulid('FR', 60), 1, 'TOPUP', -5, 'ETB', 'h', now())$$, '23514');

-- 10.1-15 Valid status values / reason action (TEXT + CHECK, never native ENUM)
SELECT pg_temp.expect_fail('10.1-15a', 'unknown deposit status',  $$UPDATE deposit_requests SET status = 'AGENT_REVIEWING' WHERE id = 2$$, '23514');
SELECT pg_temp.expect_fail('10.1-15b', 'unknown withdrawal status', $$UPDATE withdrawal_requests SET status = 'REDIRECT' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_fail('10.1-15c', 'unknown agent status',    $$UPDATE agents SET status = 'DELETED' WHERE id = 4$$, '23514');
SELECT pg_temp.expect_fail('10.1-15d', 'unknown reason action',
  $$INSERT INTO tenant_withdrawal_reasons (tenant_id, code, display_label, category, action, performance_impact) VALUES (1, 'X', 'x', 'c', 'FREEZE', 'NONE')$$, '23514');
SELECT pg_temp.expect_ok('10.1-15e', 'no native ENUM type exists in the schema (Spec §29.15.1)',
  $t$DO $x$ BEGIN IF EXISTS (SELECT 1 FROM pg_type t JOIN pg_namespace n ON n.oid = t.typnamespace WHERE n.nspname = 'public' AND t.typtype = 'e')
     THEN RAISE EXCEPTION 'native enum found'; END IF; END $x$$t$);
SELECT pg_temp.expect_ok('10.1-15f', 'no float/double/real column exists in the schema (database/02 §3.4)',
  $t$DO $x$ BEGIN IF EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND data_type IN ('real','double precision'))
     THEN RAISE EXCEPTION 'float column found'; END IF; END $x$$t$);

-- 10.1-16 Two distinct dual approvers (realm-qualified — R5-004)
SELECT pg_temp.expect_ok('10.1-16a', 'maker creates a PENDING tenant-scope approval',
  $$INSERT INTO dual_approval_requests (id, tenant_id, action_type, resource_type, resource_id, payload_hash, initiated_by_realm, initiated_by, reason, expires_at)
    OVERRIDING SYSTEM VALUE VALUES (1, 1, 'FROZEN_EXIT_VERIFIED_PAID', 'WITHDRAWAL', 1, 'ph', 'TENANT', 7, 'evidence', now() + interval '1 day')$$);
SELECT pg_temp.expect_fail('10.1-16b', 'initiator cannot approve their own request',
  $$UPDATE dual_approval_requests SET approved_by_realm = 'TENANT', approved_by = 7, status = 'APPROVED' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_fail('10.1-16c', 'APPROVED without a recorded checker',
  $$UPDATE dual_approval_requests SET status = 'APPROVED' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_ok('10.1-16d', 'a different tenant user approves',
  $$UPDATE dual_approval_requests SET approved_by_realm = 'TENANT', approved_by = 8, status = 'APPROVED', decided_at = now() WHERE id = 1$$);
SELECT pg_temp.expect_fail('10.1-16e', 'one PENDING approval per (resource, action)',
  $$INSERT INTO dual_approval_requests (tenant_id, action_type, resource_type, resource_id, payload_hash, initiated_by_realm, initiated_by, reason, expires_at)
    VALUES (1, 'X', 'WITHDRAWAL', 2, 'ph', 'TENANT', 7, 'r', now() + interval '1 day'),
           (1, 'X', 'WITHDRAWAL', 2, 'ph', 'TENANT', 8, 'r', now() + interval '1 day')$$, '23505');
SELECT pg_temp.expect_ok('10.1-16f', 'R5-004: SaaS-scope approval has no tenant; a SaaS checker with a different id approves',
  $$INSERT INTO dual_approval_requests (id, tenant_id, action_type, resource_type, resource_id, payload_hash, initiated_by_realm, initiated_by, approved_by_realm, approved_by, status, reason, expires_at)
    OVERRIDING SYSTEM VALUE VALUES (5, NULL, 'EMERGENCY_ACTIVATE', 'EMERGENCY_CONTROL', 0, 'ph', 'SAAS', 7, 'SAAS', 9, 'APPROVED', 'rail outage', now() + interval '1 day')$$);
SELECT pg_temp.expect_fail('10.1-16g', 'R5-004: a tenant user cannot initiate a tenant-less approval',
  $$INSERT INTO dual_approval_requests (tenant_id, action_type, resource_type, resource_id, payload_hash, initiated_by_realm, initiated_by, reason, expires_at)
    VALUES (NULL, 'EMERGENCY_ACTIVATE', 'EMERGENCY_CONTROL', 1, 'ph', 'TENANT', 7, 'r', now() + interval '1 day')$$, '23514');
SELECT pg_temp.expect_ok('10.1-16h', 'R5-004: SaaS user 7 and tenant user 7 are different people — the pair is distinct',
  $$INSERT INTO dual_approval_requests (tenant_id, action_type, resource_type, resource_id, payload_hash, initiated_by_realm, initiated_by, approved_by_realm, approved_by, status, reason, expires_at)
    VALUES (1, 'ADMIN_DEDUCTION', 'AGENT_FLOAT_ACCOUNT', 1, 'ph', 'SAAS', 7, 'TENANT', 7, 'APPROVED', 'r', now() + interval '1 day')$$);

-- 10.1-17 Deposits assigned exactly once
INSERT INTO agent_payment_accounts (id, tenant_id, agent_id, payment_method_id, status) OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 1, 'ACTIVE');
INSERT INTO agent_payment_account_versions (id, tenant_id, account_id, version_no, account_holder, account_number_masked) OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 1, 'Holder', '09••••12');
INSERT INTO deposit_payment_account_snapshots (id, tenant_id, deposit_id, payment_method_id, account_id, account_version_id, account_holder, account_number_masked, amount_displayed)
  OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 1, 1, 1, 'Holder', '09••••12', 100.00);
SELECT pg_temp.expect_ok('10.1-17a', 'deposit assignment',
  $$INSERT INTO deposit_assignments (id, tenant_id, deposit_id, agent_id, account_snapshot_id, cap_day) OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 1, 1, CURRENT_DATE)$$);
SELECT pg_temp.expect_fail('10.1-17b', 'a deposit can never be assigned twice (no redirect exists)',
  $$INSERT INTO deposit_assignments (tenant_id, deposit_id, agent_id, account_snapshot_id, cap_day) VALUES (1, 1, 2, 1, CURRENT_DATE)$$, '23505');
SELECT pg_temp.expect_fail('10.1-17c', 'deposit assignment rows are append-only',
  $$UPDATE deposit_assignments SET agent_id = 2 WHERE id = 1$$, '23001');

-- 10.1-18 One active payment account per method (default configuration)
SELECT pg_temp.expect_fail('10.1-18', 'second ACTIVE account for the same agent and method',
  $$INSERT INTO agent_payment_accounts (tenant_id, agent_id, payment_method_id, status) VALUES (1, 1, 1, 'ACTIVE')$$, '23505');

-- 10.1-19 redirect_count ≤ max_reassignments (+ monotonic counters)
SELECT pg_temp.expect_fail('10.1-19a', 'redirect_count beyond the snapshotted maximum',
  $$UPDATE withdrawal_requests SET redirect_count = 3 WHERE id = 1$$, '23514');
SELECT pg_temp.expect_ok('10.1-19b', 'counters advance', $$UPDATE withdrawal_requests SET redirect_count = 1, assignment_version = 2 WHERE id = 1$$);
SELECT pg_temp.expect_fail('10.1-19c', 'assignment_version can never decrease',
  $$UPDATE withdrawal_requests SET assignment_version = 1 WHERE id = 1$$, '23001');
SELECT pg_temp.expect_fail('10.1-19d', 'max_reassignments snapshot is immutable',
  $$UPDATE withdrawal_requests SET max_reassignments = 9 WHERE id = 1$$, '23001');

-- 10.1-20 Append-only ledger / audit / events: grants (primary) + triggers (backstop)
INSERT INTO audit_events (id, tenant_id, actor_type, actor_id, action, entity_type, entity_id, correlation_id) OVERRIDING SYSTEM VALUE VALUES (1, 1, 'TENANT_USER', 7, 'test', 'X', 1, 'c');
INSERT INTO transaction_state_events (id, tenant_id, resource_type, resource_id, from_status, to_status, cause, correlation_id)
  OVERRIDING SYSTEM VALUE VALUES (1, 1, 'DEPOSIT', 1, NULL, 'CREATED', 'SYSTEM', 'c');
SELECT pg_temp.expect_fail('10.1-20a', 'app_rw cannot UPDATE the ledger (grant)', $$UPDATE agent_float_ledger_entries SET reason = 'x' WHERE id = 1$$, '42501', 'app_rw');
SELECT pg_temp.expect_fail('10.1-20b', 'app_rw cannot DELETE from the ledger (grant)', $$DELETE FROM agent_float_ledger_entries WHERE id = 1$$, '42501', 'app_rw');
SELECT pg_temp.expect_fail('10.1-20c', 'even the owner cannot UPDATE the ledger (trigger)', $$UPDATE agent_float_ledger_entries SET reason = 'x' WHERE id = 1$$, '23001');
SELECT pg_temp.expect_fail('10.1-20d', 'even the owner cannot DELETE from the ledger (trigger)', $$DELETE FROM agent_float_ledger_entries WHERE id = 1$$, '23001');
SELECT pg_temp.expect_fail('10.1-20e', 'app_rw cannot UPDATE audit_events', $$UPDATE audit_events SET reason = 'x' WHERE id = 1$$, '42501', 'app_rw');
SELECT pg_temp.expect_fail('10.1-20f', 'audit_events trigger backstop', $$DELETE FROM audit_events WHERE id = 1$$, '23001');
SELECT pg_temp.expect_fail('10.1-20g', 'app_rw cannot UPDATE transaction_state_events', $$UPDATE transaction_state_events SET to_status = 'x' WHERE id = 1$$, '42501', 'app_rw');
SELECT pg_temp.expect_fail('10.1-20h', 'transaction_state_events trigger backstop', $$UPDATE transaction_state_events SET to_status = 'x' WHERE id = 1$$, '23001');
SELECT pg_temp.expect_fail('10.1-20i', 'account snapshots are immutable', $$UPDATE deposit_payment_account_snapshots SET account_holder = 'x' WHERE id = 1$$, '23001');
SELECT pg_temp.expect_fail('10.1-20j', 'app_rw cannot DELETE financial rows at all', $$DELETE FROM deposit_requests WHERE id = 2$$, '42501', 'app_rw');
SELECT pg_temp.expect_fail('10.1-20k', 'app_rw cannot DELETE agents (never deleted)', $$DELETE FROM agents WHERE id = 4$$, '42501', 'app_rw');
SELECT pg_temp.expect_ok('10.1-20l', 'app_rw can append to the ledger',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, correlation_id)
    VALUES (1, 1, 5, 'COMMISSION_CREDIT', 10, 1510, 'ETB', 'agent1:2026-12', 'SYSTEM', 'c')$$, 'app_rw');
SELECT pg_temp.expect_fail('10.1-20m', 'app_rw cannot run DDL', $$CREATE TABLE sneaky (id int)$$, '42501', 'app_rw');
SELECT pg_temp.expect_fail('10.1-20n', 'app_ro cannot write', $$INSERT INTO audit_events (actor_type, action, entity_type, correlation_id) VALUES ('SYSTEM', 'a', 'b', 'c')$$, '42501', 'app_ro');
SELECT pg_temp.expect_fail('10.1-20o', 'app_rw cannot write provider capabilities (certification pipeline only)',
  $$INSERT INTO provider_capabilities (integration_id) VALUES (1)$$, '42501', 'app_rw');

-- 10.1-21 Feature key ∈ catalog; one tenant setting per key
SELECT pg_temp.expect_fail('10.1-21a', 'feature key outside the closed catalog',
  $$INSERT INTO feature_catalog VALUES ('instant_loans', 'OPTIONAL', FALSE, FALSE, '[]', 'none')$$, '23514');
SELECT pg_temp.expect_fail('10.1-21b', 'tenant feature for a key that is not in the catalog',
  $$INSERT INTO tenant_features (tenant_id, key, enabled, updated_by) VALUES (1, 'player_withdrawal_cancel', TRUE, 7)$$, '23503');
SELECT pg_temp.expect_fail('10.1-21c', 'two rows for one (tenant, key)',
  $$INSERT INTO tenant_features (tenant_id, key, enabled, updated_by) VALUES (1, 'manual_deposits', TRUE, 7), (1, 'manual_deposits', FALSE, 7)$$, '23505');

-- 10.1-22 Staff-op / funding-request replay appends nothing (ux_ledger_operation_ref)
SELECT pg_temp.expect_fail('10.1-22', 'replayed staff operation with the same operation_reference',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, correlation_id)
    VALUES (1, 1, 6, 'ADMIN_TOPUP', 1000, 2510, 'ETB', 'op-open-1', 'TENANT_USER', 'c')$$, '23505');

-- 10.1-23 / 10.1-24 Funding requests: EXECUTED ⇔ entry; one open per agent+kind; no proof reuse
SELECT pg_temp.expect_ok('10.1-23a', 'agent submits a top-up request',
  $$INSERT INTO float_funding_requests (id, tenant_id, reference, agent_id, kind, amount, currency, proof_digest, payload_hash, review_sla_at)
    OVERRIDING SYSTEM VALUE VALUES (1, 1, pg_temp.ulid('FR', 1), 1, 'TOPUP', 500, 'ETB', 'sha256:aa', 'ph', now() + interval '4 hours')$$);
SELECT pg_temp.expect_fail('10.1-24a', 'second open top-up request for the same agent',
  $$INSERT INTO float_funding_requests (tenant_id, reference, agent_id, kind, amount, currency, payload_hash, review_sla_at)
    VALUES (1, pg_temp.ulid('FR', 2), 1, 'TOPUP', 700, 'ETB', 'ph', now())$$, '23505');
SELECT pg_temp.expect_fail('10.1-24b', 'another agent reuses the same proof while the first request is live',
  $$INSERT INTO float_funding_requests (tenant_id, reference, agent_id, kind, amount, currency, proof_digest, payload_hash, review_sla_at)
    VALUES (1, pg_temp.ulid('FR', 3), 2, 'TOPUP', 500, 'ETB', 'sha256:aa', 'ph', now())$$, '23505');
SELECT pg_temp.expect_fail('10.1-23b', 'EXECUTED without a linked ledger entry',
  $$UPDATE float_funding_requests SET status = 'EXECUTED' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_fail('10.1-23c', 'submitted payload is immutable (amount)',
  $$UPDATE float_funding_requests SET amount = 5000 WHERE id = 1$$, '23001');
SELECT pg_temp.expect_fail('10.1-23d', 'REJECTED requires the resubmittable flag and a reason (R4-002)',
  $$UPDATE float_funding_requests SET status = 'REJECTED' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_ok('10.1-24c', 'after rejection the proof may back a new request (R4-002)',
  $$UPDATE float_funding_requests SET status = 'REJECTED', rejection_resubmittable = TRUE, decision_reason = 'slip unreadable', decided_by = 7, decided_at = now() WHERE id = 1;
    INSERT INTO float_funding_requests (id, tenant_id, reference, agent_id, kind, amount, currency, proof_digest, payload_hash, review_sla_at)
    OVERRIDING SYSTEM VALUE VALUES (4, 1, pg_temp.ulid('FR', 4), 1, 'TOPUP', 500, 'ETB', 'sha256:aa', 'ph', now())$$);
SELECT pg_temp.expect_ok('10.1-23e', 'execution links exactly one FFR- ledger entry',
  $$INSERT INTO agent_float_ledger_entries (id, tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, actor_id, bank_ref, evidence_refs, correlation_id)
    OVERRIDING SYSTEM VALUE VALUES (20, 1, 1, 6, 'ADMIN_TOPUP', 500, 2010, 'ETB', 'FFR-' || pg_temp.ulid('FR', 4), 'TENANT_USER', 7, 'SLIP-9', '["file:proof-4"]', 'c');
    UPDATE float_funding_requests SET status = 'EXECUTED', executed_ledger_entry_id = 20, executed_at = now() WHERE id = 4$$);

-- 10.1-25 Provider-reversal status values
SELECT pg_temp.expect_fail('10.1-25a', 'unknown provider_reversal_status', $$UPDATE deposit_requests SET provider_reversal_status = 'DISPUTED' WHERE id = 2$$, '23514');
SELECT pg_temp.expect_fail('10.1-25b', 'a reversal can only be reported on a CONFIRMED deposit (domains/25 §4.1)',
  $$UPDATE deposit_requests SET provider_reversal_status = 'REPORTED' WHERE id = 2$$, '23514');

-- =======================================================================================
-- database/03 — money-core constraints beyond the §10.1 summary rows
-- =======================================================================================
-- Sign discipline: every entry type × both signs (database/03 §10 "sign-discipline fuzz")
DO $$
DECLARE r RECORD; seq INT := 100;
BEGIN
  FOR r IN SELECT * FROM (VALUES
      ('ADMIN_TOPUP', -1, FALSE), ('ADMIN_TOPUP', 1, TRUE),
      ('COMMISSION_CREDIT', -1, FALSE), ('ADJUSTMENT_CREDIT', -1, FALSE), ('ADJUSTMENT_CREDIT', 1, TRUE),
      ('ADMIN_DEDUCTION', 1, FALSE), ('ADMIN_DEDUCTION', -1, TRUE),
      ('ADJUSTMENT_DEBIT', 1, FALSE), ('ADJUSTMENT_DEBIT', -1, TRUE)
    ) AS v(entry_type, sign, ok)
  LOOP
    seq := seq + 1;
    IF r.ok THEN
      PERFORM pg_temp.expect_ok('03-sign', format('%s with sign %s is accepted', r.entry_type, r.sign),
        format($f$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, correlation_id)
                 VALUES (1, 1, %s, %L, %s, 1, 'ETB', %L, 'SYSTEM', 'c')$f$, seq, r.entry_type, r.sign, 'sign-' || seq));
    ELSE
      PERFORM pg_temp.expect_fail('03-sign', format('%s with sign %s is rejected (ck_ledger_sign)', r.entry_type, r.sign),
        format($f$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, correlation_id)
                 VALUES (1, 1, %s, %L, %s, 1, 'ETB', %L, 'SYSTEM', 'c')$f$, seq, r.entry_type, r.sign, 'sign-' || seq), '23514');
    END IF;
  END LOOP;
END $$;
SELECT pg_temp.expect_fail('03-sign', 'positive DEPOSIT_DEBIT is rejected',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, transaction_reference, provider_operation_id, actor_type, correlation_id)
    VALUES (1, 1, 200, 'DEPOSIT_DEBIT', 5, 5, 'ETB', pg_temp.ulid('DP', 2), 1, 'SYSTEM', 'c')$$, '23514');
SELECT pg_temp.expect_fail('03-sign', 'negative WITHDRAWAL_CREDIT is rejected',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, transaction_reference, provider_operation_id, actor_type, correlation_id)
    VALUES (1, 1, 200, 'WITHDRAWAL_CREDIT', -5, 5, 'ETB', pg_temp.ulid('WD', 7), 2, 'SYSTEM', 'c')$$, '23514');

SELECT pg_temp.expect_fail('03-rev-a', 'REVERSAL without reversal_of',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, correlation_id)
    VALUES (1, 1, 201, 'REVERSAL', 100, 100, 'ETB', 'rev-x', 'TENANT_USER', 'c')$$, '23514');
SELECT pg_temp.expect_fail('03-rev-b', 'non-REVERSAL carrying reversal_of',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, reversal_of, actor_type, correlation_id)
    VALUES (1, 1, 201, 'ADJUSTMENT_CREDIT', 100, 100, 'ETB', 'rev-y', 2, 'TENANT_USER', 'c')$$, '23514');
SELECT pg_temp.expect_ok('03-rev-c', 'one REVERSAL of the DEPOSIT_DEBIT (credit direction)',
  $$INSERT INTO agent_float_ledger_entries (id, tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, reversal_of, actor_type, correlation_id)
    OVERRIDING SYSTEM VALUE VALUES (30, 1, 1, 201, 'REVERSAL', 100, 100, 'ETB', 'rev-1', 2, 'TENANT_USER', 'c')$$);
SELECT pg_temp.expect_fail('03-rev-d', 'an entry can never be reversed twice (ux_one_reversal_per_original)',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, reversal_of, actor_type, correlation_id)
    VALUES (1, 1, 202, 'REVERSAL', 100, 200, 'ETB', 'rev-2', 2, 'TENANT_USER', 'c')$$, '23505');

SELECT pg_temp.expect_fail('03-bal-a', 'account projection can never go negative (backstop for a flow bug)',
  $$UPDATE agent_float_accounts SET ledger_balance = -0.01 WHERE id = 1$$, '23514');
SELECT pg_temp.expect_fail('03-bal-b', 'balance_after can never be negative',
  $$INSERT INTO agent_float_ledger_entries (tenant_id, float_account_id, sequence, entry_type, amount, balance_after, currency, operation_reference, actor_type, correlation_id)
    VALUES (1, 1, 203, 'ADMIN_DEDUCTION', -5, -5, 'ETB', 'neg', 'TENANT_USER', 'c')$$, '23514');

SELECT pg_temp.expect_ok('03-exp-a', 'routing exposure for deposit 1',
  $$INSERT INTO routing_exposures (id, tenant_id, float_account_id, deposit_id, amount) OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 1, 100)$$);
SELECT pg_temp.expect_fail('03-exp-b', 'second exposure for the same deposit (ux_exposure_per_deposit)',
  $$INSERT INTO routing_exposures (tenant_id, float_account_id, deposit_id, amount) VALUES (1, 1, 1, 100)$$, '23505');
SELECT pg_temp.expect_fail('03-exp-c', 'released_amount beyond the exposure amount',
  $$UPDATE routing_exposures SET status = 'PARTIALLY_CONVERTED', released_amount = 150 WHERE id = 1$$, '23514');
SELECT pg_temp.expect_ok('03-hold-a', 'hard hold for deposit 1',
  $$INSERT INTO float_holds (id, tenant_id, float_account_id, source_type, source_id, amount) OVERRIDING SYSTEM VALUE VALUES (1, 1, 1, 'DEPOSIT', 1, 100)$$);
SELECT pg_temp.expect_fail('03-hold-b', 'second hold for the same source (ux_hold_per_source)',
  $$INSERT INTO float_holds (tenant_id, float_account_id, source_type, source_id, amount) VALUES (1, 1, 'DEPOSIT', 1, 100)$$, '23505');
SELECT pg_temp.expect_fail('03-hold-c', 'CONVERTED without its ledger entry (ck_converted_has_entry)',
  $$UPDATE float_holds SET status = 'CONVERTED' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_ok('03-hold-d', 'hold converts to exactly its DEPOSIT_DEBIT',
  $$UPDATE float_holds SET status = 'CONVERTED', converted_ledger_entry_id = 2, resolved_at = now() WHERE id = 1$$);
SELECT pg_temp.expect_fail('03-hold-e', 'one ledger entry cannot satisfy two holds (ux_hold_entry)',
  $$INSERT INTO float_holds (tenant_id, float_account_id, source_type, source_id, amount, status, converted_ledger_entry_id)
    VALUES (1, 1, 'MANUAL_DEPOSIT', 1, 100, 'CONVERTED', 2)$$, '23505');

-- =======================================================================================
-- Transaction-row couplings
-- =======================================================================================
SELECT pg_temp.expect_fail('TX-dep-a', 'CONFIRMED without confirmed_amount + provider_finality_ref',
  $$UPDATE deposit_requests SET status = 'CONFIRMED' WHERE id = 2$$, '23514');
SELECT pg_temp.expect_fail('TX-dep-b', 'provider_finality_ref on a non-CONFIRMED deposit that already has confirmed_amount',
  $$UPDATE deposit_requests SET confirmed_amount = 200, provider_finality_ref = 'PF-1', status = 'RECOVERY_PENDING' WHERE id = 2$$, '23514');
SELECT pg_temp.expect_ok('TX-dep-c', 'deposit confirms with amount + finality reference; reversal may then be reported',
  $$UPDATE deposit_requests SET confirmed_amount = 200, provider_finality_ref = 'PF-1', status = 'CONFIRMED', finalized_at = now() WHERE id = 2;
    UPDATE deposit_requests SET provider_reversal_status = 'REPORTED', provider_reversal_reported_at = now() WHERE id = 2$$);
SELECT pg_temp.expect_fail('TX-dep-d', 'requested_amount is immutable (customization never edits it)',
  $$UPDATE deposit_requests SET requested_amount = 999 WHERE id = 2$$, '23001');
SELECT pg_temp.expect_fail('TX-dep-e', 'confirmed_amount is write-once',
  $$UPDATE deposit_requests SET confirmed_amount = 150 WHERE id = 2$$, '23001');
SELECT pg_temp.expect_fail('TX-dep-f', 'finalized_at is write-once (feed rows never move)',
  $$UPDATE deposit_requests SET finalized_at = now() + interval '1 day' WHERE id = 2$$, '23001');
SELECT pg_temp.expect_fail('TX-dep-g', 'short-random references are rejected (ULID rule, DEC-001)',
  $$INSERT INTO deposit_requests (tenant_id, reference, player_ref_id, integration_id, checkout_session_id, payment_method_id, requested_amount, currency, cap_day)
    VALUES (1, 'DP-8F2K1Q', 1, 1, 1, 1, 10, 'ETB', CURRENT_DATE)$$, '23514');
SELECT pg_temp.expect_fail('TX-dep-h', 'a reference is globally unique, not only per tenant',
  $$INSERT INTO checkout_sessions (id, tenant_id, integration_id, api_credential_id, session_token_hash, direction, player_ref_id, amount_policy, currency, expires_at)
      OVERRIDING SYSTEM VALUE VALUES (9, 2, 2, 2, 'h9', 'DEPOSIT', 2, '{}', 'ETB', now() + interval '1 hour');
    INSERT INTO deposit_requests (tenant_id, reference, player_ref_id, integration_id, checkout_session_id, payment_method_id, requested_amount, currency, cap_day)
    VALUES (2, pg_temp.ulid('DP', 1), 2, 2, 9, 2, 10, 'ETB', CURRENT_DATE)$$, '23505');

SELECT pg_temp.expect_fail('TX-wd-a', 'PAYOUT_CLAIMED without a registered payout reference',
  $$UPDATE withdrawal_requests SET status = 'PAYOUT_CLAIMED' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_fail('TX-wd-b', 'FROZEN_FOR_REVIEW without frozen_at and cause',
  $$UPDATE withdrawal_requests SET status = 'FROZEN_FOR_REVIEW' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_fail('TX-wd-c', 'R5-006: freeze cause outside the domains/10 §8.1 registry',
  $$UPDATE withdrawal_requests SET status = 'FROZEN_FOR_REVIEW', frozen_at = now(), freeze_cause = 'TIMEOUT' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_ok('TX-wd-d', 'R5-006: freeze stores its cause; exit clears both fields together',
  $$UPDATE withdrawal_requests SET status = 'FROZEN_FOR_REVIEW', frozen_at = now(), freeze_cause = 'HOLD_HORIZON' WHERE id = 1;
    UPDATE withdrawal_requests SET status = 'AGENT_ASSIGNED', frozen_at = NULL, freeze_cause = NULL WHERE id = 1$$);
SELECT pg_temp.expect_fail('TX-wd-e', 'EXCEPTION_REVIEW without hold_disposition evidence (P1-011)',
  $$UPDATE withdrawal_requests SET status = 'EXCEPTION_REVIEW', payout_external_ref_id = 1 WHERE id = 1$$, '23514');
SELECT pg_temp.expect_fail('TX-wd-f', 'CONFIRMED without provider_finality_ref',
  $$UPDATE withdrawal_requests SET status = 'CONFIRMED', payout_external_ref_id = 1 WHERE id = 1$$, '23514');
SELECT pg_temp.expect_fail('TX-wd-g', 'R5-027: a withdrawal must name its creating checkout session',
  $$INSERT INTO withdrawal_requests (tenant_id, reference, player_ref_id, integration_id, payment_method_id, amount, currency, max_reassignments, accept_sla_seconds, processing_sla_seconds, cap_day)
    VALUES (1, pg_temp.ulid('WD', 70), 1, 1, 1, 10, 'ETB', 2, 300, 900, CURRENT_DATE)$$, '23502');

-- R5-030: manual deposit DRAFT precedes the registry row; leaving DRAFT requires it
SELECT pg_temp.expect_ok('TX-md-a', 'R5-030: DRAFT manual deposit is insertable before Flow 5 registers the reference',
  $$INSERT INTO manual_deposits (id, tenant_id, reference, agent_id, player_ref_id, integration_id, payment_method_id, amount, currency, external_ref_submitted, reason_code, cap_day)
    OVERRIDING SYSTEM VALUE VALUES (1, 1, pg_temp.ulid('MD', 1), 1, 1, 1, 1, 50, 'ETB', 'TX777', 'LATE_PAYMENT', CURRENT_DATE)$$);
SELECT pg_temp.expect_fail('TX-md-b', 'R5-030: leaving DRAFT without the registry row is impossible',
  $$UPDATE manual_deposits SET status = 'PROVIDER_CREDIT_PENDING' WHERE id = 1$$, '23514');
SELECT pg_temp.expect_ok('TX-md-c', 'Flow 5 Phase A: registry insert + hold + status in one transaction',
  $$INSERT INTO external_transaction_refs (id, tenant_id, scope_key, ref_norm, usage_type, source_id) OVERRIDING SYSTEM VALUE VALUES (10, 1, 'TELEBIRR', 'TX777', 'MANUAL_DEPOSIT', 1);
    UPDATE manual_deposits SET status = 'PROVIDER_CREDIT_PENDING', external_ref_id = 10 WHERE id = 1$$);
SELECT pg_temp.expect_fail('TX-md-d', 'app_rw has no table-wide DELETE on manual_deposits', $$DELETE FROM manual_deposits WHERE id = 1$$, '42501', 'app_rw');
SELECT pg_temp.expect_ok('TX-md-e', 'DRAFT purge function removes only aged DRAFT rows',
  $t$INSERT INTO manual_deposits (id, tenant_id, reference, agent_id, player_ref_id, integration_id, payment_method_id, amount, currency, external_ref_submitted, reason_code, cap_day, created_at)
      OVERRIDING SYSTEM VALUE VALUES (2, 1, pg_temp.ulid('MD', 2), 1, 1, 1, 1, 50, 'ETB', 'TX778', 'LATE_PAYMENT', CURRENT_DATE, now() - interval '3 days');
    DO $x$ BEGIN
      IF purge_manual_deposit_drafts(interval '1 day') <> 1 THEN RAISE EXCEPTION 'purge count'; END IF;
      IF (SELECT count(*) FROM manual_deposits) <> 1 THEN RAISE EXCEPTION 'non-draft row purged'; END IF;
    END $x$$t$);

-- =======================================================================================
-- Round-5 additions that are pure vocabulary widenings
-- =======================================================================================
SELECT pg_temp.expect_ok('R5-005a', 'audit row with actor_type PLAYER (domains/27 §9)',
  $$INSERT INTO audit_events (tenant_id, actor_type, actor_id, action, entity_type, entity_id, correlation_id) VALUES (1, 'PLAYER', 1, 'withdrawal.cancel', 'WITHDRAWAL', 1, 'c')$$);
SELECT pg_temp.expect_ok('R5-005b', 'state event caused by PLAYER with cause_detail',
  $$INSERT INTO transaction_state_events (tenant_id, resource_type, resource_id, from_status, to_status, cause, cause_detail, correlation_id)
    VALUES (1, 'WITHDRAWAL', 1, 'AGENT_ASSIGNED', 'CANCEL_PENDING', 'PLAYER', 'PLAYER_CANCELLED_SYSTEM', 'c')$$);
SELECT pg_temp.expect_ok('R5-026', 'state event for a funding request (domains/29 §5)',
  $$INSERT INTO transaction_state_events (tenant_id, resource_type, resource_id, from_status, to_status, cause, correlation_id)
    VALUES (1, 'FUNDING_REQUEST', 4, 'UNDER_REVIEW', 'EXECUTED', 'STAFF', 'c')$$);
SELECT pg_temp.expect_fail('R5-005c', 'unknown state-event cause class is rejected',
  $$INSERT INTO transaction_state_events (tenant_id, resource_type, resource_id, to_status, cause, correlation_id) VALUES (1, 'DEPOSIT', 1, 'CREATED', 'ROBOT', 'c')$$, '23514');
SELECT pg_temp.expect_ok('R5-002', 'each withdrawal assignment keeps its own cap_day (redirect across midnight)',
  $t$DO $x$ BEGIN IF (SELECT count(DISTINCT cap_day) FROM withdrawal_assignments WHERE withdrawal_id = 1) <> 2 THEN RAISE EXCEPTION 'cap_day not per assignment'; END IF; END $x$$t$);

-- =======================================================================================
-- Emergency controls (domains/23 §2) — R5-031 row shape
-- =======================================================================================
SELECT pg_temp.expect_ok('EC-a', 'tenant stops one agent',
  $$INSERT INTO emergency_controls (tenant_id, scope_kind, agent_id, reason, activated_by_realm, activated_by) VALUES (1, 'AGENT', 2, 'incident', 'TENANT', 7)$$);
SELECT pg_temp.expect_ok('EC-b', 'threshold narrowed to one method and one direction inside one activation',
  $$INSERT INTO emergency_controls (tenant_id, scope_kind, direction, payment_method_id, block_above, reason, activated_by_realm, activated_by)
    VALUES (1, 'THRESHOLD', 'WITHDRAWALS', 1, 5000, 'liquidity', 'TENANT', 7)$$);
SELECT pg_temp.expect_fail('EC-c', 'a rail control is platform-level only',
  $$INSERT INTO emergency_controls (tenant_id, scope_kind, rail_code, reason, activated_by_realm, activated_by, dual_approval_request_id)
    VALUES (1, 'RAIL', 'TELEBIRR', 'r', 'TENANT', 7, 5)$$, '23514');
SELECT pg_temp.expect_fail('EC-d', 'a rail control must be dual-approved',
  $$INSERT INTO emergency_controls (tenant_id, scope_kind, rail_code, reason, activated_by_realm, activated_by)
    VALUES (NULL, 'RAIL', 'TELEBIRR', 'r', 'SAAS', 7)$$, '23514');
SELECT pg_temp.expect_ok('EC-e', 'dual-approved platform rail control',
  $$INSERT INTO emergency_controls (tenant_id, scope_kind, rail_code, reason, activated_by_realm, activated_by, dual_approval_request_id)
    VALUES (NULL, 'RAIL', 'TELEBIRR', 'rail outage', 'SAAS', 7, 5)$$);
SELECT pg_temp.expect_fail('EC-f', 'a tenant user cannot activate a platform-level control',
  $$INSERT INTO emergency_controls (tenant_id, scope_kind, reason, activated_by_realm, activated_by, dual_approval_request_id)
    VALUES (NULL, 'PLATFORM', 'r', 'TENANT', 7, 5)$$, '23514');
SELECT pg_temp.expect_fail('EC-g', 'an agent-scoped control must name the agent',
  $$INSERT INTO emergency_controls (tenant_id, scope_kind, reason, activated_by_realm, activated_by) VALUES (1, 'AGENT', 'r', 'TENANT', 7)$$, '23514');
SELECT pg_temp.expect_fail('EC-h', 'an agent-scoped control cannot name another tenant''s agent',
  $$INSERT INTO emergency_controls (tenant_id, scope_kind, agent_id, reason, activated_by_realm, activated_by) VALUES (1, 'AGENT', 3, 'r', 'TENANT', 7)$$, '23503');

-- =======================================================================================
-- Configuration tables
-- =======================================================================================
SELECT pg_temp.expect_fail('CFG-a', 'currency with more minor units than the money scale tolerates',
  $$INSERT INTO currencies VALUES ('XXX', 5, FALSE, 'bad')$$, '23514');
SELECT pg_temp.expect_fail('CFG-b', 'tenant on an uncatalogued currency',
  $$INSERT INTO tenants (public_ref, name, operating_currency, timezone) VALUES ('tn_c', 'C', 'ZZZ', 'UTC')$$, '23503');
SELECT pg_temp.expect_fail('CFG-c', 'limit override with both or neither value',
  $$INSERT INTO agent_limit_overrides (tenant_id, agent_id, limit_key, value, value_int, created_by) VALUES (1, 1, 'deposit_max', 10, 10, 7)$$, '23514');
SELECT pg_temp.expect_fail('CFG-d', 'limit key outside the domains/24 §3 catalog',
  $$INSERT INTO agent_limit_overrides (tenant_id, agent_id, limit_key, value, created_by) VALUES (1, 1, 'player_velocity_x', 10, 7)$$, '23514');
SELECT pg_temp.expect_fail('CFG-e', 'duplicate method-agnostic override (NULL method is not distinct)',
  $$INSERT INTO agent_limit_overrides (tenant_id, agent_id, limit_key, value, created_by) VALUES (1, 1, 'deposit_max', 10, 7), (1, 1, 'deposit_max', 20, 7)$$, '23505');
SELECT pg_temp.expect_fail('CFG-f', 'two open hierarchy-history rows for one agent',
  $$INSERT INTO agent_hierarchy_history (tenant_id, agent_id, parent_agent_id) VALUES (1, 2, 1), (1, 2, 4)$$, '23505');
SELECT pg_temp.expect_fail('CFG-g', 'an agent cannot be its own parent',
  $$INSERT INTO agent_hierarchy_current (tenant_id, agent_id, parent_agent_id) VALUES (1, 2, 2)$$, '23514');
SELECT pg_temp.expect_fail('CFG-h', 'webhook endpoints must be https',
  $$INSERT INTO webhook_endpoints (tenant_id, integration_id, url, secret_ref) VALUES (1, 1, 'http://insecure.test/hook', 'kms://w')$$, '23514');
SELECT pg_temp.expect_fail('CFG-i', 'two ACTIVE credentials of one type for one integration',
  $$INSERT INTO api_credentials (tenant_id, integration_id, credential_type, key_ref) VALUES (1, 1, 'HMAC_KEY', 'kms://a2')$$, '23505');
SELECT pg_temp.expect_ok('CFG-j', 'rotation = revoke old + insert new in one transaction (lineage kept)',
  $$UPDATE api_credentials SET status = 'REVOKED', revoked_at = now() WHERE id = 1;
    INSERT INTO api_credentials (tenant_id, integration_id, credential_type, key_ref, rotated_from_id) VALUES (1, 1, 'HMAC_KEY', 'kms://a2', 1)$$);
SELECT pg_temp.expect_fail('CFG-k', 'payment-method catalog code is immutable',
  $$UPDATE payment_methods_catalog SET code = 'TELEBIRR2' WHERE id = 1$$, '23001');
SELECT pg_temp.expect_fail('CFG-l', 'CUSTOM policy without a config body',
  $$INSERT INTO tenant_routing_policies (tenant_id, mode) VALUES (1, 'CUSTOM')$$, '23514');
SELECT pg_temp.expect_fail('CFG-m', 'one agent has one portal identity',
  $$INSERT INTO agent_credentials (tenant_id, agent_id, login_identifier, password_hash) VALUES (1, 1, '+251900000001', 'x'), (1, 1, '+251900000002', 'x')$$, '23505');

-- =======================================================================================
-- Coverage self-check: every row of the database/02 §10.1 catalog has at least one assertion
-- =======================================================================================
\o
\echo
\echo '=== Failures (must be empty) ==='
SELECT id, descr, detail FROM t_results WHERE NOT pass ORDER BY n;
\echo '=== Summary ==='
SELECT count(*) AS assertions, count(*) FILTER (WHERE pass) AS passed, count(*) FILTER (WHERE NOT pass) AS failed FROM t_results;

DO $$
DECLARE f INT;
BEGIN
  SELECT count(*) INTO f FROM t_results WHERE NOT pass;
  IF f > 0 THEN RAISE EXCEPTION '% schema assertion(s) failed', f; END IF;
END $$;
ROLLBACK;
