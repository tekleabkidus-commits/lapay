-- Additive changes: storage for rules the documents require but schema.sql has no place for.
-- Each block names the decision it implements (docs/DECISIONS.md).

GRANT DELETE ON role_permissions, user_roles, user_permission_overrides, platform_grant_boundaries,
  platform_feature_boundaries, iframe_allowed_origins TO app_rw;

ALTER TABLE tenants DROP CONSTRAINT tenants_status_check;
ALTER TABLE tenants ADD CONSTRAINT tenants_status_check
  CHECK (status IN ('PENDING','ACTIVE','SUSPENDED','OFFBOARDING','TERMINATED'));
ALTER TABLE tenants
  ADD COLUMN slug TEXT UNIQUE CHECK (slug ~ '^[a-z0-9][a-z0-9-]{1,40}$'),
  ADD COLUMN limits_confirmed_at TIMESTAMPTZ,
  ADD COLUMN limits_confirmed_by BIGINT,
  ADD COLUMN is_demo BOOLEAN NOT NULL DEFAULT FALSE;

-- NULL means "unlimited" (owner decision 7).
ALTER TABLE tenant_settings
  ALTER COLUMN player_max_concurrent_unpaid_deposits DROP NOT NULL,
  ALTER COLUMN player_unpaid_deposits_per_hour DROP NOT NULL,
  ALTER COLUMN player_unpaid_deposits_per_day DROP NOT NULL,
  ALTER COLUMN player_max_concurrent_withdrawals DROP NOT NULL,
  ALTER COLUMN player_withdrawal_cancels_per_day DROP NOT NULL,
  ALTER COLUMN player_withdrawal_cancels_per_day DROP DEFAULT,
  ALTER COLUMN presence_processing_grace_seconds SET DEFAULT 300,
  ADD COLUMN presence_offline_seconds INTEGER NOT NULL DEFAULT 600,
  ADD COLUMN presence_heartbeat_loss_seconds INTEGER NOT NULL DEFAULT 90,
  ADD COLUMN route_to_idle_agents BOOLEAN NOT NULL DEFAULT FALSE,
  ADD COLUMN payment_account_approval_mode TEXT NOT NULL DEFAULT 'ADMIN_APPROVAL_REQUIRED'
    CHECK (payment_account_approval_mode IN ('AUTO_APPROVE','ADMIN_APPROVAL_REQUIRED')),
  ADD COLUMN max_stored_accounts_per_method INTEGER NOT NULL DEFAULT 6 CHECK (max_stored_accounts_per_method > 0),
  ADD COLUMN max_active_accounts INTEGER NOT NULL DEFAULT 3 CHECK (max_active_accounts > 0),
  ADD COLUMN dual_credit_threshold NUMERIC(18,2) CHECK (dual_credit_threshold >= 0),
  ADD COLUMN on_behalf_max NUMERIC(18,2) CHECK (on_behalf_max > 0),
  ADD COLUMN on_behalf_daily_amount NUMERIC(18,2) CHECK (on_behalf_daily_amount > 0),
  ADD COLUMN upward_customization_max_pct NUMERIC(9,4) CHECK (upward_customization_max_pct >= 0),
  ADD COLUMN agent_mfa_required BOOLEAN NOT NULL DEFAULT TRUE,
  ADD COLUMN ranking_interval_days INTEGER NOT NULL DEFAULT 3 CHECK (ranking_interval_days BETWEEN 1 AND 90),
  ADD COLUMN ranking_time TEXT NOT NULL DEFAULT '03:00' CHECK (ranking_time ~ '^[0-2][0-9]:[0-5][0-9]$'),
  ADD COLUMN ranking_next_at TIMESTAMPTZ,
  ADD COLUMN leaderboard_visibility TEXT NOT NULL DEFAULT 'OWN' CHECK (leaderboard_visibility IN ('OWN','ALL')),
  ADD COLUMN manual_deposit_reasons JSONB NOT NULL DEFAULT
    '[{"code":"LATE_PAYMENT","label":"Late payment for an earlier deposit","requires_related":true},{"code":"CORRECTION","label":"Correction","requires_related":false},{"code":"OFF_FLOW_CASH","label":"Payment received outside the normal flow","requires_related":false}]',
  ADD COLUMN frozen_escalation_seconds INTEGER NOT NULL DEFAULT 3600,
  ADD COLUMN obligation_escalation_seconds INTEGER NOT NULL DEFAULT 86400,
  ADD COLUMN hierarchy_max_depth INTEGER NOT NULL DEFAULT 2 CHECK (hierarchy_max_depth BETWEEN 1 AND 10),
  ADD COLUMN payout_proof_threshold NUMERIC(18,2),
  ADD COLUMN telegram_max_identities INTEGER NOT NULL DEFAULT 2 CHECK (telegram_max_identities BETWEEN 1 AND 10),
  ADD COLUMN telegram_bot_username TEXT,
  ADD COLUMN telegram_token_ref TEXT,
  ADD COLUMN telegram_webhook_secret_ref TEXT,
  ADD COLUMN telegram_webhook_key TEXT UNIQUE;

CREATE TABLE tenant_limits (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  limit_key TEXT NOT NULL CHECK (limit_key IN
    ('deposit_min','deposit_max','withdrawal_min','withdrawal_max','deposit_daily_amount','withdrawal_daily_amount',
     'daily_transaction_count','max_concurrent_requests','unpaid_request_capacity',
     'manual_deposit_max','manual_deposit_daily_amount','manual_deposit_daily_count')),
  payment_method_id BIGINT,
  value NUMERIC(18,2) CHECK (value >= 0),
  value_int INTEGER CHECK (value_int >= 0),
  updated_by BIGINT,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, payment_method_id) REFERENCES tenant_payment_methods (tenant_id, id),
  CHECK (value IS NULL OR value_int IS NULL),
  UNIQUE NULLS NOT DISTINCT (tenant_id, limit_key, payment_method_id)
);

ALTER TABLE agents
  ADD COLUMN prior_status TEXT CHECK (prior_status IN ('PENDING','ACTIVE','SUSPENDED','BLOCKED')),
  ADD COLUMN phone TEXT,
  ADD COLUMN version BIGINT NOT NULL DEFAULT 1,
  ADD COLUMN payment_account_approval_mode TEXT
    CHECK (payment_account_approval_mode IN ('AUTO_APPROVE','ADMIN_APPROVAL_REQUIRED')),
  ADD COLUMN withdrawal_method_ids JSONB;
ALTER TABLE agent_credentials ADD COLUMN email TEXT;
CREATE UNIQUE INDEX ux_agent_credentials_email ON agent_credentials (tenant_id, lower(email));
ALTER TABLE saas_users ADD COLUMN mfa_enrolled_at TIMESTAMPTZ;

ALTER TABLE dual_approval_requests DROP CONSTRAINT dual_approval_requests_status_check;
ALTER TABLE dual_approval_requests ADD CONSTRAINT dual_approval_requests_status_check
  CHECK (status IN ('PENDING','APPROVED','REJECTED','EXPIRED','EXECUTED','FAILED'));
ALTER TABLE dual_approval_requests
  ADD COLUMN payload JSONB NOT NULL DEFAULT '{}',
  ADD COLUMN resource_ref TEXT,
  ADD COLUMN permission TEXT,
  ADD COLUMN failure_code TEXT;

ALTER TABLE inbound_provider_callbacks ADD COLUMN payload_encrypted TEXT;
ALTER TABLE provider_operations ADD COLUMN request JSONB, ADD COLUMN failure_code TEXT, ADD COLUMN next_attempt_at TIMESTAMPTZ;
ALTER TABLE checkout_sessions
  ADD COLUMN token_ref TEXT UNIQUE,
  ADD COLUMN locale TEXT,
  ADD COLUMN request_hash TEXT,
  ADD COLUMN tamper_count INTEGER NOT NULL DEFAULT 0;

-- One version number per resource, moved by the database so that no writer can forget it.
CREATE FUNCTION bump_version() RETURNS trigger AS $$
BEGIN NEW.version := OLD.version + 1; RETURN NEW; END;
$$ LANGUAGE plpgsql;
ALTER TABLE deposit_requests ADD COLUMN version BIGINT NOT NULL DEFAULT 1, ADD COLUMN failure_code TEXT, ADD COLUMN submitted_at TIMESTAMPTZ, ADD COLUMN sla_alerted_at TIMESTAMPTZ;
ALTER TABLE manual_deposits ADD COLUMN version BIGINT NOT NULL DEFAULT 1, ADD COLUMN failure_code TEXT;
ALTER TABLE withdrawal_requests
  ADD COLUMN version BIGINT NOT NULL DEFAULT 1,
  ADD COLUMN failure_code TEXT,
  ADD COLUMN cancel_origin TEXT CHECK (cancel_origin IN ('PLAYER','AGENT','STAFF','SYSTEM')),
  ADD COLUMN routing_started_at TIMESTAMPTZ,
  ADD COLUMN sla_alerted_at TIMESTAMPTZ,
  ADD COLUMN frozen_escalated_at TIMESTAMPTZ,
  ADD COLUMN payout_proof_file_id BIGINT;
ALTER TABLE float_funding_requests ADD COLUMN version BIGINT NOT NULL DEFAULT 1, ADD COLUMN proof_file_id BIGINT, ADD COLUMN sla_alerted_at TIMESTAMPTZ;
ALTER TABLE deposit_payment_submissions ADD COLUMN proof_file_id BIGINT, ADD COLUMN external_ref_submitted TEXT;
CREATE TRIGGER tg_deposit_version BEFORE UPDATE ON deposit_requests FOR EACH ROW EXECUTE FUNCTION bump_version();
CREATE TRIGGER tg_manual_version BEFORE UPDATE ON manual_deposits FOR EACH ROW EXECUTE FUNCTION bump_version();
CREATE TRIGGER tg_withdrawal_version BEFORE UPDATE ON withdrawal_requests FOR EACH ROW EXECUTE FUNCTION bump_version();
CREATE TRIGGER tg_ffr_version BEFORE UPDATE ON float_funding_requests FOR EACH ROW EXECUTE FUNCTION bump_version();
CREATE TRIGGER tg_agent_version BEFORE UPDATE ON agents FOR EACH ROW EXECUTE FUNCTION bump_version();

-- Secrets: ciphertext only (APP_KEY), reached through SecretStore. Same approach as Na Live Support.
CREATE TABLE secrets (
  ref TEXT PRIMARY KEY,
  tenant_id BIGINT REFERENCES tenants(id),
  purpose TEXT NOT NULL,
  ciphertext TEXT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  destroyed_at TIMESTAMPTZ
);

CREATE TABLE files (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  public_ref TEXT NOT NULL UNIQUE,
  class TEXT NOT NULL CHECK (class IN ('DEPOSIT_PROOF','PAYOUT_PROOF','FUNDING_PROOF','EVIDENCE','BRANDING','EXPORT')),
  owner_realm TEXT NOT NULL CHECK (owner_realm IN ('PLAYER','AGENT','TENANT','SAAS','SYSTEM')),
  owner_id BIGINT,
  object_key TEXT NOT NULL,
  original_name TEXT,
  mime TEXT NOT NULL,
  size_bytes BIGINT NOT NULL CHECK (size_bytes >= 0),
  digest TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'PENDING' CHECK (status IN ('PENDING','AVAILABLE','QUARANTINED','PURGED')),
  scan_attempts INTEGER NOT NULL DEFAULT 0,
  scanned_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id)
);
CREATE INDEX ix_files_digest ON files (tenant_id, digest);
CREATE INDEX ix_files_pending ON files (created_at) WHERE status = 'PENDING';

CREATE TABLE password_reset_tokens (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_realm TEXT NOT NULL CHECK (user_realm IN ('SAAS','TENANT','AGENT')),
  user_id BIGINT NOT NULL,
  tenant_id BIGINT REFERENCES tenants(id),
  purpose TEXT NOT NULL DEFAULT 'RESET' CHECK (purpose IN ('RESET','INVITE')),
  token_hash TEXT NOT NULL UNIQUE,
  expires_at TIMESTAMPTZ NOT NULL,
  used_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE TABLE mfa_recovery_codes (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_realm TEXT NOT NULL CHECK (user_realm IN ('SAAS','TENANT','AGENT')),
  user_id BIGINT NOT NULL,
  code_hash TEXT NOT NULL,
  used_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ix_mfa_recovery ON mfa_recovery_codes (user_realm, user_id) WHERE used_at IS NULL;
ALTER TABLE user_sessions
  ADD COLUMN mfa_passed_at TIMESTAMPTZ,
  ADD COLUMN step_up_at TIMESTAMPTZ,
  ADD COLUMN expires_at TIMESTAMPTZ NOT NULL DEFAULT now() + INTERVAL '12 hours',
  ADD COLUMN impersonated_by BIGINT REFERENCES saas_users(id),
  ADD COLUMN impersonation_reason TEXT;

CREATE TABLE telegram_link_tokens (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id BIGINT NOT NULL,
  agent_id BIGINT NOT NULL,
  token_hash TEXT NOT NULL UNIQUE,
  is_primary BOOLEAN NOT NULL DEFAULT TRUE,
  expires_at TIMESTAMPTZ NOT NULL,
  consumed_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id)
);
CREATE TABLE in_app_notifications (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id BIGINT REFERENCES tenants(id),
  recipient_realm TEXT NOT NULL CHECK (recipient_realm IN ('AGENT','TENANT','SAAS')),
  recipient_id BIGINT NOT NULL,
  type TEXT NOT NULL,
  severity TEXT NOT NULL DEFAULT 'INFO' CHECK (severity IN ('INFO','ACTION','P2','P1')),
  title TEXT NOT NULL,
  body TEXT NOT NULL,
  link TEXT,
  event_id UUID,
  read_at TIMESTAMPTZ,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (recipient_realm, recipient_id, event_id, type)
);
CREATE INDEX ix_in_app_recipient ON in_app_notifications (recipient_realm, recipient_id, id DESC);
CREATE TABLE notification_preferences (
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  owner_realm TEXT NOT NULL CHECK (owner_realm IN ('AGENT','TENANT','TENANT_DEFAULT')),
  owner_id BIGINT NOT NULL DEFAULT 0,
  type TEXT NOT NULL,
  channel TEXT NOT NULL CHECK (channel IN ('TELEGRAM','IN_APP','PUSH','SOUND')),
  enabled BOOLEAN NOT NULL,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (tenant_id, owner_realm, owner_id, type, channel)
);
CREATE TABLE push_subscriptions (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  agent_id BIGINT NOT NULL,
  endpoint TEXT NOT NULL UNIQUE,
  p256dh TEXT NOT NULL,
  auth_token TEXT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id)
);
CREATE TABLE export_jobs (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id BIGINT REFERENCES tenants(id),
  public_ref TEXT NOT NULL UNIQUE,
  requested_by_realm TEXT NOT NULL CHECK (requested_by_realm IN ('SAAS','TENANT','AGENT')),
  requested_by BIGINT NOT NULL,
  report_id TEXT NOT NULL,
  params JSONB NOT NULL DEFAULT '{}',
  status TEXT NOT NULL DEFAULT 'QUEUED' CHECK (status IN ('QUEUED','RUNNING','READY','FAILED','EXPIRED')),
  row_count INTEGER,
  file_id BIGINT REFERENCES files(id),
  failure TEXT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  finished_at TIMESTAMPTZ,
  expires_at TIMESTAMPTZ
);
CREATE TABLE case_notes (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  subject_type TEXT NOT NULL,
  subject_id BIGINT NOT NULL,
  author_id BIGINT NOT NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ix_case_notes ON case_notes (tenant_id, subject_type, subject_id, id);
CREATE TRIGGER tg_case_notes_append_only BEFORE UPDATE OR DELETE ON case_notes FOR EACH ROW EXECUTE FUNCTION forbid_mutation();

-- The body each webhook delivery sends; kept so that a redelivery repeats it exactly.
CREATE TABLE webhook_events (
  event_id UUID PRIMARY KEY,
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  integration_id BIGINT NOT NULL,
  event_type TEXT NOT NULL,
  resource_ref TEXT NOT NULL,
  body TEXT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, integration_id) REFERENCES tenant_provider_integrations (tenant_id, id)
);
CREATE INDEX ix_webhook_events ON webhook_events (tenant_id, integration_id, created_at DESC);
ALTER TABLE webhook_endpoints ADD COLUMN previous_secret_ref TEXT, ADD COLUMN previous_secret_until TIMESTAMPTZ,
  ADD COLUMN consecutive_failures INTEGER NOT NULL DEFAULT 0, ADD COLUMN disabled_reason TEXT;
ALTER TABLE api_credentials ADD COLUMN public_key_id TEXT UNIQUE, ADD COLUMN overlap_until TIMESTAMPTZ;

CREATE TABLE daily_statements (
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  credential_root_id BIGINT NOT NULL,
  integration_id BIGINT NOT NULL,
  day DATE NOT NULL,
  timezone TEXT NOT NULL,
  digest TEXT NOT NULL,
  row_count INTEGER NOT NULL,
  totals JSONB NOT NULL,
  generated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (credential_root_id, day)
);
CREATE TABLE rpt_tenant_float_control_daily (
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  day DATE NOT NULL,
  currency CHAR(3) NOT NULL,
  opening NUMERIC(20,2) NOT NULL,
  lines JSONB NOT NULL,
  closing NUMERIC(20,2) NOT NULL,
  memo JSONB NOT NULL DEFAULT '{}',
  source_max_ledger_id BIGINT NOT NULL,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (tenant_id, day)
);
CREATE TABLE reconciliation_runs (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  suite TEXT NOT NULL,
  started_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  finished_at TIMESTAMPTZ,
  mismatch_count INTEGER,
  error TEXT
);
CREATE INDEX ix_recon_runs ON reconciliation_runs (suite, id DESC);
CREATE TABLE reconciliation_mismatches (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  suite TEXT NOT NULL,
  fingerprint TEXT NOT NULL UNIQUE,
  tenant_id BIGINT REFERENCES tenants(id),
  class TEXT NOT NULL CHECK (class IN ('M1','M2','M3','M4','M5')),
  severity TEXT NOT NULL CHECK (severity IN ('P1','P2','P3')),
  summary TEXT NOT NULL,
  evidence JSONB NOT NULL,
  first_seen_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  last_seen_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  resolved_at TIMESTAMPTZ
);
CREATE TABLE system_heartbeats (
  name TEXT PRIMARY KEY,
  last_ok_at TIMESTAMPTZ,
  last_error TEXT,
  last_error_at TIMESTAMPTZ,
  expected_every_seconds INTEGER NOT NULL
);
CREATE TABLE ops_alerts (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id BIGINT REFERENCES tenants(id),
  severity TEXT NOT NULL CHECK (severity IN ('P1','P2','P3')),
  code TEXT NOT NULL,
  dedup_key TEXT NOT NULL,
  title TEXT NOT NULL,
  detail JSONB NOT NULL DEFAULT '{}',
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  sent_at TIMESTAMPTZ,
  acknowledged_by_realm TEXT,
  acknowledged_by BIGINT,
  acknowledged_at TIMESTAMPTZ,
  resolved_at TIMESTAMPTZ
);
CREATE UNIQUE INDEX ux_ops_alert_open ON ops_alerts (dedup_key) WHERE resolved_at IS NULL;
CREATE TABLE platform_settings (
  key TEXT PRIMARY KEY,
  value JSONB NOT NULL,
  version INTEGER NOT NULL DEFAULT 1,
  updated_by BIGINT,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE TABLE contact_messages (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  name TEXT NOT NULL,
  email TEXT NOT NULL,
  company TEXT,
  topic TEXT NOT NULL,
  message TEXT NOT NULL,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  handled_at TIMESTAMPTZ
);

-- The simulated betting wallet (FAKE provider). It is a stand-in for the betting company's own system
-- and is never read by the money core except through the provider adapter.
CREATE TABLE sim_wallets (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  integration_id BIGINT NOT NULL REFERENCES tenant_provider_integrations(id),
  player_id TEXT NOT NULL,
  display_name TEXT NOT NULL,
  balance NUMERIC(18,2) NOT NULL DEFAULT 0 CHECK (balance >= 0),
  held NUMERIC(18,2) NOT NULL DEFAULT 0 CHECK (held >= 0),
  UNIQUE (integration_id, player_id)
);
CREATE TABLE sim_wallet_operations (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  integration_id BIGINT NOT NULL REFERENCES tenant_provider_integrations(id),
  idempotency_key TEXT NOT NULL,
  operation TEXT NOT NULL,
  our_reference TEXT NOT NULL,
  player_id TEXT NOT NULL,
  amount NUMERIC(18,2) NOT NULL,
  result TEXT NOT NULL,
  provider_ref TEXT NOT NULL,
  calls INTEGER NOT NULL DEFAULT 1,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (integration_id, operation, idempotency_key)
);
CREATE INDEX ix_sim_ops_ref ON sim_wallet_operations (integration_id, our_reference);

-- Framework tables, used only when Redis is not configured.
CREATE TABLE cache (key VARCHAR(255) PRIMARY KEY, value TEXT NOT NULL, expiration BIGINT NOT NULL);
CREATE TABLE cache_locks (key VARCHAR(255) PRIMARY KEY, owner VARCHAR(255) NOT NULL, expiration BIGINT NOT NULL);
CREATE TABLE jobs (id BIGSERIAL PRIMARY KEY, queue VARCHAR(255) NOT NULL, payload TEXT NOT NULL, attempts SMALLINT NOT NULL,
  reserved_at INTEGER, available_at INTEGER NOT NULL, created_at INTEGER NOT NULL);
CREATE INDEX jobs_queue_index ON jobs (queue);
CREATE TABLE failed_jobs (id BIGSERIAL PRIMARY KEY, uuid VARCHAR(255) NOT NULL UNIQUE, connection TEXT NOT NULL, queue TEXT NOT NULL,
  payload TEXT NOT NULL, exception TEXT NOT NULL, failed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP);

GRANT SELECT, INSERT, UPDATE ON tenant_limits, secrets, files, password_reset_tokens, mfa_recovery_codes, telegram_link_tokens,
  in_app_notifications, notification_preferences, push_subscriptions, export_jobs, case_notes, webhook_events, daily_statements,
  rpt_tenant_float_control_daily, reconciliation_runs, reconciliation_mismatches, system_heartbeats, ops_alerts, platform_settings,
  contact_messages, sim_wallets, sim_wallet_operations, cache, cache_locks, jobs, failed_jobs TO app_rw;
GRANT DELETE ON tenant_limits, agent_limit_overrides, mfa_recovery_codes, notification_preferences, push_subscriptions, in_app_notifications,
  rpt_tenant_float_control_daily, sim_wallets, sim_wallet_operations, cache, cache_locks, jobs, failed_jobs TO app_rw;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO app_ro;
REVOKE SELECT ON secrets, player_pii_vault, password_reset_tokens, mfa_recovery_codes FROM app_ro;
REVOKE UPDATE ON case_notes, webhook_events FROM app_rw;
GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO app_rw, app_certify;

-- While a key is being replaced, both the old and the new one work for 15 minutes.
DROP INDEX ux_api_credentials_one_active;
CREATE UNIQUE INDEX ux_api_credentials_one_active ON api_credentials (tenant_id, integration_id, credential_type)
  WHERE status = 'ACTIVE' AND overlap_until IS NULL;
-- What was signed and what went wrong is known only after the message was sent.
DROP TRIGGER tg_webhook_deliveries_append_only ON webhook_deliveries;
CREATE TRIGGER tg_webhook_deliveries_append_only BEFORE UPDATE OR DELETE ON webhook_deliveries
  FOR EACH ROW EXECUTE FUNCTION forbid_mutation_except('response_code','response_ms','next_retry_at','final_state','signature_meta');
