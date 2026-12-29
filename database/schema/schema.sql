-- ---
-- doc_id: database/schema/schema.sql
-- doc_version: 1.0.0
-- status: NORMATIVE
-- changed_on: 2026-12-29
-- change_ref: CHG-0009
-- ---
-- =====================================================================================
-- Lala Pay — executable reference schema (PostgreSQL 16)
-- Part 1/5: roles, shared functions, platform/tenant, identity/authorization
-- Owner of shapes: docs-engineering/database/02 (+ sub-owners 03–09). This file is the
-- machine-checked projection (database/12). Where a comment cites R5-nnn the shape was
-- corrected by the round-5 audit (spec/LALAPAY-AUDIT-ROUND-5.md, CHG-0009).
-- =====================================================================================

-- ---- Roles (database/02 §9) ---------------------------------------------------------
DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_rw')      THEN CREATE ROLE app_rw NOLOGIN;      END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_ro')      THEN CREATE ROLE app_ro NOLOGIN;      END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_migrate') THEN CREATE ROLE app_migrate NOLOGIN; END IF;
  IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'app_certify') THEN CREATE ROLE app_certify NOLOGIN; END IF; -- database/08 §16
END $$;

-- ---- Shared trigger functions (database/03 §4.1; thin by rule — database/02 §14) -----
CREATE FUNCTION forbid_mutation() RETURNS trigger AS $$
BEGIN
  RAISE EXCEPTION '% is append-only (% forbidden)', TG_TABLE_NAME, TG_OP
    USING ERRCODE = 'restrict_violation';
END;
$$ LANGUAGE plpgsql;

-- Append-only except for a whitelist of columns passed as trigger arguments
-- (database/02 §3.7 "narrowly whitelisted status columns").
CREATE FUNCTION forbid_mutation_except() RETURNS trigger AS $$
DECLARE
  o jsonb; n jsonb; k text;
BEGIN
  IF TG_OP = 'DELETE' THEN
    RAISE EXCEPTION '% is append-only (DELETE forbidden)', TG_TABLE_NAME
      USING ERRCODE = 'restrict_violation';
  END IF;
  o := to_jsonb(OLD); n := to_jsonb(NEW);
  FOREACH k IN ARRAY TG_ARGV LOOP
    o := o - k; n := n - k;
  END LOOP;
  IF o IS DISTINCT FROM n THEN
    RAISE EXCEPTION '% is append-only outside columns %', TG_TABLE_NAME, TG_ARGV
      USING ERRCODE = 'restrict_violation';
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

-- ---- §3.1 currencies ----------------------------------------------------------------
CREATE TABLE currencies (
  code         CHAR(3) PRIMARY KEY,          -- ISO 4217
  minor_units  SMALLINT NOT NULL CHECK (minor_units BETWEEN 0 AND 4),
  enabled      BOOLEAN NOT NULL DEFAULT FALSE,
  display_name TEXT NOT NULL
);

-- ---- §5.1 tenants -------------------------------------------------------------------
CREATE TABLE tenants (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  public_ref     TEXT NOT NULL UNIQUE,
  name           TEXT NOT NULL,
  status         TEXT NOT NULL DEFAULT 'ACTIVE'
                   CHECK (status IN ('ACTIVE','SUSPENDED','OFFBOARDING','TERMINATED')),
  operating_currency CHAR(3) NOT NULL REFERENCES currencies(code),
  timezone       TEXT NOT NULL,
  created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at     TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---- §6 tenant_branding (Spec §4.1 field list) ----------------------------------------
CREATE TABLE tenant_branding (
  id                   BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id            BIGINT NOT NULL UNIQUE REFERENCES tenants(id),
  brand_name           TEXT NOT NULL,
  short_name           TEXT,
  primary_logo_ref     TEXT,
  secondary_logo_ref   TEXT,
  light_logo_ref       TEXT,
  dark_logo_ref        TEXT,
  favicon_ref          TEXT,
  app_icon_ref         TEXT,
  primary_color        TEXT,
  secondary_color      TEXT,
  accent_color         TEXT,
  background_color     TEXT,
  text_color           TEXT,
  login_background_ref TEXT,
  login_title          TEXT,
  login_subtitle       TEXT,
  backoffice_display_name   TEXT,
  agent_portal_display_name TEXT,
  support_telegram_link TEXT,
  support_phone        TEXT,
  support_email        TEXT,
  languages            JSONB NOT NULL DEFAULT '[]',
  datetime_format      TEXT,
  number_format        TEXT,
  notification_branding JSONB,
  updated_at           TIMESTAMPTZ NOT NULL DEFAULT now()
  -- Spec §4.1 "Currency" and "Timezone" live on tenants (operating_currency, timezone).
);

-- ---- §6 tenant_settings (typed, snapshotted into transactions) -------------------------
-- Columns without a documented SaaS default carry no DEFAULT: the tenant-creation
-- command seeds them from SaaS defaults (domains/01 §4); the schema invents no values.
CREATE TABLE tenant_settings (
  id                                   BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id                            BIGINT NOT NULL UNIQUE REFERENCES tenants(id),
  version                              INTEGER NOT NULL DEFAULT 1,     -- optimistic guard (STALE_RESOURCE_VERSION)
  deposit_expiry_seconds               INTEGER NOT NULL CHECK (deposit_expiry_seconds > 0),
  agent_action_sla_seconds             INTEGER NOT NULL CHECK (agent_action_sla_seconds > 0),
  max_reassignments                    INTEGER NOT NULL DEFAULT 2 CHECK (max_reassignments >= 0),  -- domains/10 §6.4
  presence_idle_seconds                INTEGER NOT NULL CHECK (presence_idle_seconds > 0),
  presence_away_seconds                INTEGER NOT NULL CHECK (presence_away_seconds > 0),
  presence_processing_grace_seconds    INTEGER NOT NULL DEFAULT 180,   -- domains/13 §5 (3 min)
  player_max_concurrent_unpaid_deposits INTEGER NOT NULL,
  player_unpaid_deposits_per_hour      INTEGER NOT NULL,
  player_unpaid_deposits_per_day       INTEGER NOT NULL,
  player_max_concurrent_withdrawals    INTEGER NOT NULL,
  player_withdrawal_cancels_per_day    INTEGER NOT NULL DEFAULT 3,     -- domains/27 §6, DEC-019
  min_hold_headroom_seconds            INTEGER NOT NULL DEFAULT 900,   -- R-005
  withdrawal_accept_sla_seconds        INTEGER NOT NULL DEFAULT 300,   -- DEC-005
  withdrawal_processing_sla_seconds    INTEGER NOT NULL DEFAULT 900,   -- DEC-005
  withdrawal_routing_retry_seconds     INTEGER NOT NULL DEFAULT 30,    -- P1-007
  withdrawal_routing_max_window_seconds INTEGER NOT NULL DEFAULT 600,  -- P1-007
  funding_request_review_sla_seconds   INTEGER NOT NULL DEFAULT 14400, -- DEC-022
  funding_full_cashout_only            BOOLEAN NOT NULL DEFAULT FALSE, -- DEC-022
  updated_by                           BIGINT,
  updated_at                           TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE tenant_settings_history (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id      BIGINT NOT NULL REFERENCES tenants(id),
  version        INTEGER NOT NULL,
  prior_row      JSONB NOT NULL,              -- full prior row
  actor_realm    TEXT NOT NULL CHECK (actor_realm IN ('SAAS','TENANT','SYSTEM')),
  actor_id       BIGINT,
  effective_at   TIMESTAMPTZ NOT NULL DEFAULT now(),  -- timezone edits: next local midnight of the old zone (domains/24 §4.2)
  recorded_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, version)
);

-- ---- §6 payment methods ----------------------------------------------------------------
CREATE TABLE payment_methods_catalog (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code               TEXT NOT NULL UNIQUE,    -- stable, immutable (trigger below)
  display_name       TEXT NOT NULL,
  deposit_enabled    BOOLEAN NOT NULL DEFAULT TRUE,
  withdrawal_enabled BOOLEAN NOT NULL DEFAULT TRUE,
  min_amount         NUMERIC(18,2) CHECK (min_amount > 0),
  max_amount         NUMERIC(18,2) CHECK (max_amount > 0),
  instructions       TEXT,
  validation_regex   TEXT,
  maintenance        BOOLEAN NOT NULL DEFAULT FALSE,
  sort_order         INTEGER NOT NULL DEFAULT 0,
  active             BOOLEAN NOT NULL DEFAULT TRUE,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK (min_amount IS NULL OR max_amount IS NULL OR min_amount <= max_amount)
);

CREATE TABLE tenant_payment_methods (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL REFERENCES tenants(id),
  catalog_id         BIGINT NOT NULL REFERENCES payment_methods_catalog(id),
  display_name       TEXT,
  deposit_enabled    BOOLEAN NOT NULL DEFAULT TRUE,
  withdrawal_enabled BOOLEAN NOT NULL DEFAULT TRUE,
  min_amount         NUMERIC(18,2) CHECK (min_amount > 0),
  max_amount         NUMERIC(18,2) CHECK (max_amount > 0),
  instructions       TEXT,
  name_source_declared BOOLEAN NOT NULL DEFAULT FALSE,   -- D-50.11 interim: ACCOUNT_NAME_MISMATCH_WITH_DEPOSIT selectable only where TRUE
  maintenance        BOOLEAN NOT NULL DEFAULT FALSE,
  sort_order         INTEGER NOT NULL DEFAULT 0,
  active             BOOLEAN NOT NULL DEFAULT TRUE,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, catalog_id),
  CHECK (min_amount IS NULL OR max_amount IS NULL OR min_amount <= max_amount)
);

-- ---- §6 per-domain policies (INHERIT/CUSTOM) — column-spec added by R5-015 --------------
CREATE TABLE tenant_presence_policies (
  id         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id  BIGINT NOT NULL UNIQUE REFERENCES tenants(id),
  mode       TEXT NOT NULL DEFAULT 'INHERIT' CHECK (mode IN ('INHERIT','CUSTOM')),
  config     JSONB,
  version    INTEGER NOT NULL DEFAULT 1,
  updated_by BIGINT,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  CHECK ((mode = 'CUSTOM') = (config IS NOT NULL))
);
CREATE TABLE tenant_routing_policies (LIKE tenant_presence_policies INCLUDING DEFAULTS INCLUDING CONSTRAINTS INCLUDING IDENTITY);
ALTER TABLE tenant_routing_policies ADD PRIMARY KEY (id), ADD UNIQUE (tenant_id),
  ADD FOREIGN KEY (tenant_id) REFERENCES tenants(id);
CREATE TABLE tenant_ranking_policies (LIKE tenant_presence_policies INCLUDING DEFAULTS INCLUDING CONSTRAINTS INCLUDING IDENTITY);
ALTER TABLE tenant_ranking_policies ADD PRIMARY KEY (id), ADD UNIQUE (tenant_id),
  ADD FOREIGN KEY (tenant_id) REFERENCES tenants(id);

-- ---- §5.3 tenant_withdrawal_reasons ------------------------------------------------------
CREATE TABLE tenant_withdrawal_reasons (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL REFERENCES tenants(id),
  code               TEXT NOT NULL,
  display_label      TEXT NOT NULL,
  category           TEXT NOT NULL,
  action             TEXT NOT NULL CHECK (action IN ('CANCEL','REDIRECT')),
  performance_impact TEXT NOT NULL CHECK (performance_impact IN ('NONE','NEGATIVE')),
  active             BOOLEAN NOT NULL DEFAULT TRUE,
  version            INTEGER NOT NULL DEFAULT 1,
  protected_by_saas  BOOLEAN NOT NULL DEFAULT FALSE,
  sort_order         INTEGER NOT NULL DEFAULT 0,
  description        TEXT,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  CONSTRAINT ux_withdrawal_reason_code UNIQUE (tenant_id, code)
);

CREATE FUNCTION tg_reason_guard() RETURNS trigger AS $$
BEGIN
  IF NEW.code IS DISTINCT FROM OLD.code THEN
    RAISE EXCEPTION 'withdrawal reason code is immutable' USING ERRCODE = 'restrict_violation';
  END IF;
  IF OLD.protected_by_saas AND NEW.action IS DISTINCT FROM OLD.action THEN
    RAISE EXCEPTION 'protected reason action is locked' USING ERRCODE = 'restrict_violation';
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER tg_reason_code_immutable BEFORE UPDATE ON tenant_withdrawal_reasons
  FOR EACH ROW EXECUTE FUNCTION tg_reason_guard();

-- ---- Identity (database/07 §3) -------------------------------------------------------------
CREATE TABLE saas_users (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  email              TEXT NOT NULL UNIQUE,
  display_name       TEXT NOT NULL,
  password_hash      TEXT NOT NULL,
  status             TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','DISABLED','LOCKED')),
  mfa_enrolled       BOOLEAN NOT NULL DEFAULT FALSE,
  mfa_secret_ref     TEXT,
  failed_login_count INTEGER NOT NULL DEFAULT 0,
  locked_until       TIMESTAMPTZ,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE tenant_users (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL REFERENCES tenants(id),
  email              TEXT NOT NULL,
  display_name       TEXT NOT NULL,
  password_hash      TEXT NOT NULL,
  status             TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','DISABLED','LOCKED')),
  mfa_enrolled       BOOLEAN NOT NULL DEFAULT FALSE,
  mfa_secret_ref     TEXT,
  failed_login_count INTEGER NOT NULL DEFAULT 0,
  locked_until       TIMESTAMPTZ,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, email)
);

CREATE TABLE user_sessions (
  id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_realm   TEXT NOT NULL CHECK (user_realm IN ('SAAS','TENANT','AGENT')),
  user_id      BIGINT NOT NULL,
  tenant_id    BIGINT REFERENCES tenants(id),
  session_ref  TEXT NOT NULL UNIQUE,          -- hashed
  ip           INET,
  device_label TEXT,
  created_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
  last_seen_at TIMESTAMPTZ,
  revoked_at   TIMESTAMPTZ,
  revoked_by   BIGINT,
  CHECK ((user_realm = 'SAAS') = (tenant_id IS NULL))
);
CREATE INDEX ix_user_sessions_user ON user_sessions (user_realm, user_id, revoked_at);  -- R7

-- ---- Permission structure (database/07 §4) ---------------------------------------------------
CREATE TABLE permissions (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  key         TEXT NOT NULL UNIQUE,
  category    TEXT NOT NULL,
  description TEXT,
  dangerous   BOOLEAN NOT NULL DEFAULT FALSE,
  saas_only   BOOLEAN NOT NULL DEFAULT FALSE,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE roles (
  id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id           BIGINT REFERENCES tenants(id),      -- NULL = SaaS-provided template
  name                TEXT NOT NULL,
  is_template         BOOLEAN NOT NULL DEFAULT FALSE,
  cloned_from_role_id BIGINT REFERENCES roles(id),
  active              BOOLEAN NOT NULL DEFAULT TRUE,
  created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
  CONSTRAINT ux_roles_tenant_name UNIQUE NULLS NOT DISTINCT (tenant_id, name)   -- templates (NULL tenant) are unique by name too
);

CREATE TABLE role_permissions (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  role_id       BIGINT NOT NULL REFERENCES roles(id),
  permission_id BIGINT NOT NULL REFERENCES permissions(id),
  updated_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (role_id, permission_id)
);

CREATE TABLE user_roles (
  id         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_realm TEXT NOT NULL CHECK (user_realm IN ('SAAS','TENANT')),
  user_id    BIGINT NOT NULL,
  role_id    BIGINT NOT NULL REFERENCES roles(id),
  granted_by BIGINT NOT NULL,
  granted_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (user_realm, user_id, role_id)
);

CREATE TABLE user_permission_overrides (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_realm    TEXT NOT NULL CHECK (user_realm IN ('SAAS','TENANT')),
  user_id       BIGINT NOT NULL,
  permission_id BIGINT NOT NULL REFERENCES permissions(id),
  effect        TEXT NOT NULL CHECK (effect IN ('ALLOW','DENY')),
  granted_by    BIGINT NOT NULL,
  reason        TEXT NOT NULL,
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (user_realm, user_id, permission_id)
);

CREATE TABLE platform_grant_boundaries (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  permission_id BIGINT NOT NULL UNIQUE REFERENCES permissions(id),
  max_scope     TEXT,                          -- reserved; V1 is binary presence
  updated_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE mfa_reauth_events (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  user_realm  TEXT NOT NULL CHECK (user_realm IN ('SAAS','TENANT','AGENT')),
  user_id     BIGINT NOT NULL,
  action_type TEXT NOT NULL,
  succeeded   BOOLEAN NOT NULL,
  ip          INET,
  session_ref TEXT,
  created_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ix_mfa_reauth_recent ON mfa_reauth_events (user_realm, user_id, action_type, created_at);

-- ---- §5.13 dual_approval_requests (R5-004: realm-qualified actors, SaaS scope) ---------------
CREATE TABLE dual_approval_requests (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id      BIGINT REFERENCES tenants(id),        -- NULL = SaaS/platform-scope action (rail- or platform-wide emergency, saas.*)
  action_type    TEXT NOT NULL,                        -- closed code-owned catalog: database/07 §5.1 (R5-024)
  resource_type  TEXT NOT NULL,
  resource_id    BIGINT NOT NULL,
  payload_hash   TEXT NOT NULL,
  initiated_by_realm TEXT NOT NULL CHECK (initiated_by_realm IN ('SAAS','TENANT')),
  initiated_by   BIGINT NOT NULL,
  approved_by_realm  TEXT CHECK (approved_by_realm IN ('SAAS','TENANT')),
  approved_by    BIGINT,
  status         TEXT NOT NULL DEFAULT 'PENDING'
                   CHECK (status IN ('PENDING','APPROVED','REJECTED','EXPIRED','EXECUTED')),
  evidence_refs  JSONB,
  reason         TEXT NOT NULL,
  expires_at     TIMESTAMPTZ NOT NULL,                 -- api/05 §4 (PENDING→EXPIRED job)
  created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  decided_at     TIMESTAMPTZ,
  executed_at    TIMESTAMPTZ,
  CONSTRAINT ck_dual_distinct_approvers CHECK (
    approved_by IS NULL
    OR (approved_by_realm, approved_by) IS DISTINCT FROM (initiated_by_realm, initiated_by)),
  CONSTRAINT ck_dual_approver_pair CHECK ((approved_by IS NULL) = (approved_by_realm IS NULL)),
  CONSTRAINT ck_dual_saas_scope CHECK (tenant_id IS NOT NULL OR initiated_by_realm = 'SAAS'),
  CONSTRAINT ck_dual_decided CHECK (
    (status IN ('APPROVED','EXECUTED')) <= (approved_by IS NOT NULL))  -- APPROVED/EXECUTED ⇒ a checker is recorded
);
CREATE UNIQUE INDEX ux_one_pending_dual
  ON dual_approval_requests (resource_type, resource_id, action_type)
  WHERE status = 'PENDING';
CREATE INDEX ix_dual_tenant_status ON dual_approval_requests (tenant_id, status, created_at);  -- R8
-- =====================================================================================
-- Part 2/5: provider catalog + credentials + integrations, player refs/vault, agents,
--           feature toggles
-- =====================================================================================

-- ---- Provider catalog (database/08 §3) -------------------------------------------------
CREATE TABLE provider_definitions (
  id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  code                TEXT NOT NULL UNIQUE,
  display_name        TEXT NOT NULL,
  integration_pattern TEXT NOT NULL CHECK (integration_pattern IN ('STANDARD_CONTRACT','ADAPTER','PSP_CALLBACK')),
  active              BOOLEAN NOT NULL DEFAULT TRUE,
  created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE provider_adapter_versions (
  id                         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  provider_id                BIGINT NOT NULL REFERENCES provider_definitions(id),
  semver                     TEXT NOT NULL,
  changelog                  TEXT,
  certified                  BOOLEAN NOT NULL DEFAULT FALSE,
  certified_at               TIMESTAMPTZ,
  certification_evidence_ref TEXT,
  created_at                 TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (provider_id, semver),
  CHECK (certified = (certified_at IS NOT NULL))
);

-- ---- api_credentials (database/07 §7) — metadata only, no secret material ----------------
CREATE TABLE api_credentials (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id       BIGINT NOT NULL REFERENCES tenants(id),
  integration_id  BIGINT,                              -- composite FK added after integrations (cycle)
  credential_type TEXT NOT NULL CHECK (credential_type IN ('OAUTH_CLIENT','HMAC_KEY','MTLS_REF')),
  key_ref         TEXT NOT NULL,                       -- secret-store pointer
  scopes          JSONB NOT NULL DEFAULT '[]',
  status          TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','REVOKED')),
  rotated_from_id BIGINT REFERENCES api_credentials(id),
  expires_at      TIMESTAMPTZ,
  created_by      BIGINT,
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  revoked_by      BIGINT,
  revoked_at      TIMESTAMPTZ,
  UNIQUE (tenant_id, id),
  CHECK ((status = 'REVOKED') = (revoked_at IS NOT NULL))
);

CREATE TABLE tenant_provider_integrations (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL REFERENCES tenants(id),
  provider_id        BIGINT NOT NULL REFERENCES provider_definitions(id),
  adapter_version_id BIGINT NOT NULL REFERENCES provider_adapter_versions(id),
  environment        TEXT NOT NULL CHECK (environment IN ('SANDBOX','PRODUCTION')),
  status             TEXT NOT NULL DEFAULT 'DRAFT'
                       CHECK (status IN ('DRAFT','TESTING','CERTIFIED','ENABLED','DISABLED','DEGRADED')),
  credential_id      BIGINT,
  endpoint_config    JSONB NOT NULL DEFAULT '{}',
  circuit_state      TEXT NOT NULL DEFAULT 'CLOSED' CHECK (circuit_state IN ('CLOSED','OPEN','HALF_OPEN')),
  circuit_opened_at  TIMESTAMPTZ,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, provider_id, environment),
  FOREIGN KEY (tenant_id, credential_id) REFERENCES api_credentials (tenant_id, id)
);
ALTER TABLE api_credentials
  ADD CONSTRAINT fk_api_credentials_integration
  FOREIGN KEY (tenant_id, integration_id) REFERENCES tenant_provider_integrations (tenant_id, id);
-- single ACTIVE credential per (integration, type) where single-active applies (database/07 §7)
CREATE UNIQUE INDEX ux_api_credentials_one_active
  ON api_credentials (tenant_id, integration_id, credential_type) WHERE status = 'ACTIVE';

CREATE TABLE provider_capabilities (
  id                       BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  integration_id           BIGINT NOT NULL UNIQUE REFERENCES tenant_provider_integrations(id),
  withdrawal_mode          TEXT CHECK (withdrawal_mode IN ('RESERVE_CONFIRM_RELEASE','DEBIT_AND_REFUND','PSP_CALLBACK')),
  status_lookup_visibility TEXT CHECK (status_lookup_visibility IN ('COMPLETED_ONLY','ACCEPTED_AND_COMPLETED')),
  callback_ack_semantics   TEXT CHECK (callback_ack_semantics IN ('FINANCIAL_FINALITY','RECEIVED_ONLY')),
  native_idempotency       TEXT NOT NULL DEFAULT 'NONE' CHECK (native_idempotency IN ('NATIVE','EMULATED','NONE')),
  refund_idempotency       BOOLEAN NOT NULL DEFAULT FALSE,
  refund_status_lookup     BOOLEAN NOT NULL DEFAULT FALSE,
  hold_lifetime_seconds    INTEGER CHECK (hold_lifetime_seconds > 0),   -- NULL = unlimited
  hold_renewal_supported   BOOLEAN NOT NULL DEFAULT FALSE,
  transaction_list         BOOLEAN NOT NULL DEFAULT FALSE,
  emits_credit_reversal_events BOOLEAN NOT NULL DEFAULT FALSE,
  emits_hold_revocation_events BOOLEAN NOT NULL DEFAULT FALSE,
  reversal_reference_model TEXT CHECK (reversal_reference_model IN ('OUR_REFERENCE','PROVIDER_REF','BOTH')),
  numeric_representation   TEXT CHECK (numeric_representation IN ('decimal_string','minor_unit_integer','float_json')),
  supports_status_lookup   BOOLEAN NOT NULL DEFAULT FALSE,   -- domains/19 §5 `status_lookup`
  supports_player_lookup   BOOLEAN NOT NULL DEFAULT FALSE,   -- domains/19 §5 `player_lookup`
  supports_balance_inquiry BOOLEAN NOT NULL DEFAULT FALSE,   -- domains/19 §5 `get_balance`
  currency_list            JSONB NOT NULL DEFAULT '[]',
  version                  INTEGER NOT NULL DEFAULT 1,
  updated_at               TIMESTAMPTZ NOT NULL DEFAULT now()
  -- absence/NULL/FALSE ⇒ fail-closed (domains/19 §5): nothing here defaults to "capable".
);

-- ---- Player (database/09 §7) ----------------------------------------------------------------
CREATE TABLE player_pii_vault (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id       BIGINT NOT NULL REFERENCES tenants(id),
  class           TEXT NOT NULL,
  value_encrypted BYTEA NOT NULL,
  search_token    TEXT,
  key_ref         TEXT NOT NULL,
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id)
);
CREATE INDEX ix_pii_vault_search_token ON player_pii_vault (search_token);  -- R13

CREATE TABLE player_refs (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL REFERENCES tenants(id),
  integration_id     BIGINT NOT NULL,
  provider_player_id TEXT NOT NULL,
  display_masked     TEXT,
  pii_vault_id       BIGINT,
  first_seen_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, integration_id, provider_player_id),
  FOREIGN KEY (tenant_id, integration_id) REFERENCES tenant_provider_integrations (tenant_id, id),
  FOREIGN KEY (tenant_id, pii_vault_id)   REFERENCES player_pii_vault (tenant_id, id)
);

-- ---- §5.2 agents ------------------------------------------------------------------------------
CREATE TABLE agents (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id      BIGINT NOT NULL REFERENCES tenants(id),
  public_ref     TEXT NOT NULL,
  display_name   TEXT NOT NULL,
  status         TEXT NOT NULL DEFAULT 'PENDING'
                   CHECK (status IN ('PENDING','ACTIVE','SUSPENDED','BLOCKED','RISK_FROZEN')),
  is_sub_agent   BOOLEAN NOT NULL DEFAULT FALSE,
  created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, public_ref)
);
CREATE INDEX ix_agents_tenant_status ON agents (tenant_id, status);

-- ---- agent_credentials (R5-008: the "agent user table" of backend/08 §2) ------------------------
CREATE TABLE agent_credentials (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL,
  agent_id           BIGINT NOT NULL,
  login_identifier   TEXT NOT NULL,                 -- phone or email, normalized
  password_hash      TEXT NOT NULL,
  mfa_enrolled       BOOLEAN NOT NULL DEFAULT FALSE,
  mfa_secret_ref     TEXT,
  failed_login_count INTEGER NOT NULL DEFAULT 0,
  locked_until       TIMESTAMPTZ,
  last_login_at      TIMESTAMPTZ,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, agent_id),                     -- one portal identity per agent
  UNIQUE (tenant_id, login_identifier),             -- tenant fixed at login (backend/08 §2)
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id)
);

-- ---- Hierarchy (database/06 §4) -----------------------------------------------------------------
CREATE TABLE agent_hierarchy_current (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id       BIGINT NOT NULL,
  agent_id        BIGINT NOT NULL UNIQUE,
  parent_agent_id BIGINT,                           -- NULL = tenant/main level
  updated_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, agent_id)        REFERENCES agents (tenant_id, id),
  FOREIGN KEY (tenant_id, parent_agent_id) REFERENCES agents (tenant_id, id),
  CHECK (parent_agent_id IS NULL OR parent_agent_id <> agent_id)   -- 1-cycle backstop; full cycle check app-side (§10.2)
);

CREATE TABLE agent_hierarchy_history (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id       BIGINT NOT NULL,
  agent_id        BIGINT NOT NULL,
  parent_agent_id BIGINT,
  effective_from  TIMESTAMPTZ NOT NULL DEFAULT now(),
  effective_to    TIMESTAMPTZ,
  actor_id        BIGINT,
  FOREIGN KEY (tenant_id, agent_id)        REFERENCES agents (tenant_id, id),
  FOREIGN KEY (tenant_id, parent_agent_id) REFERENCES agents (tenant_id, id)
);
CREATE UNIQUE INDEX ux_hierarchy_one_open ON agent_hierarchy_history (agent_id) WHERE effective_to IS NULL;  -- R5

-- ---- agent_limit_overrides (database/06 §5; catalog owner domains/24 §3) --------------------------
CREATE TABLE agent_limit_overrides (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id         BIGINT NOT NULL,
  agent_id          BIGINT NOT NULL,
  limit_key         TEXT NOT NULL CHECK (limit_key IN
                      ('deposit_min','deposit_max','withdrawal_min','withdrawal_max',
                       'deposit_daily_amount','withdrawal_daily_amount','daily_transaction_count',
                       'max_concurrent_requests','unpaid_request_capacity',
                       'manual_deposit_max','manual_deposit_daily_amount','manual_deposit_daily_count')),
  payment_method_id BIGINT,
  value             NUMERIC(18,2) CHECK (value >= 0),
  value_int         INTEGER CHECK (value_int >= 0),
  active            BOOLEAN NOT NULL DEFAULT TRUE,
  created_by        BIGINT NOT NULL,
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, agent_id)          REFERENCES agents (tenant_id, id),
  FOREIGN KEY (tenant_id, payment_method_id) REFERENCES tenant_payment_methods (tenant_id, id),
  CONSTRAINT ck_limit_one_value CHECK ((value IS NULL) <> (value_int IS NULL)),
  CONSTRAINT ux_agent_limit UNIQUE NULLS NOT DISTINCT (agent_id, limit_key, payment_method_id)
);

CREATE TABLE agent_presence_aggregates (
  id                     BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id              BIGINT NOT NULL,
  agent_id               BIGINT NOT NULL,
  period_kind            TEXT NOT NULL DEFAULT 'DAY' CHECK (period_kind IN ('DAY')),
  period_start           TIMESTAMPTZ NOT NULL,
  logged_in_seconds      INTEGER NOT NULL DEFAULT 0,
  connected_seconds      INTEGER NOT NULL DEFAULT 0,
  active_screen_seconds  INTEGER NOT NULL DEFAULT 0,
  idle_seconds           INTEGER NOT NULL DEFAULT 0,
  away_seconds           INTEGER NOT NULL DEFAULT 0,
  processing_seconds     INTEGER NOT NULL DEFAULT 0,
  availability_pct       NUMERIC(5,2),
  heartbeat_gaps         INTEGER NOT NULL DEFAULT 0,
  synthetic_suspect_score NUMERIC(6,3),
  updated_at             TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id),
  UNIQUE (agent_id, period_kind, period_start)
);

CREATE TABLE agent_telegram_connections (
  id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id           BIGINT NOT NULL,
  agent_id            BIGINT NOT NULL,
  telegram_numeric_id BIGINT NOT NULL,             -- never username (Spec §10.1)
  is_primary          BOOLEAN NOT NULL DEFAULT FALSE,
  label               TEXT,
  linked_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
  disconnected_at     TIMESTAMPTZ,
  linked_via_token_id BIGINT,
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id),
  UNIQUE (tenant_id, agent_id, telegram_numeric_id)
);

-- ---- §5.4 payment accounts -------------------------------------------------------------------------
CREATE TABLE agent_payment_accounts (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL,
  agent_id           BIGINT NOT NULL,
  payment_method_id  BIGINT NOT NULL,
  status             TEXT NOT NULL DEFAULT 'PENDING_APPROVAL'
                       CHECK (status IN ('PENDING_APPROVAL','ACTIVE','INACTIVE','REMOVED')),
  current_version_id BIGINT,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, agent_id)          REFERENCES agents (tenant_id, id),
  FOREIGN KEY (tenant_id, payment_method_id) REFERENCES tenant_payment_methods (tenant_id, id)  -- tenant-consistent (R5-015)
);
CREATE UNIQUE INDEX ux_one_active_per_method
  ON agent_payment_accounts (tenant_id, agent_id, payment_method_id)
  WHERE status = 'ACTIVE';

CREATE TABLE agent_payment_account_versions (
  id                    BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id             BIGINT NOT NULL,
  account_id            BIGINT NOT NULL,
  version_no            INTEGER NOT NULL,
  account_holder        TEXT NOT NULL,
  account_number_masked TEXT NOT NULL,
  pii_vault_id          BIGINT,
  created_at            TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (account_id, version_no),
  FOREIGN KEY (tenant_id, account_id)   REFERENCES agent_payment_accounts (tenant_id, id),
  FOREIGN KEY (tenant_id, pii_vault_id) REFERENCES player_pii_vault (tenant_id, id)
);
ALTER TABLE agent_payment_accounts
  ADD CONSTRAINT fk_payment_account_current_version
  FOREIGN KEY (tenant_id, current_version_id) REFERENCES agent_payment_account_versions (tenant_id, id);

CREATE TABLE agent_payment_account_approvals (
  id                   BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id            BIGINT NOT NULL,
  account_id           BIGINT NOT NULL,
  requested_version_id BIGINT NOT NULL,
  mode_applied         TEXT NOT NULL CHECK (mode_applied IN ('AUTO_APPROVE','ADMIN_APPROVAL_REQUIRED')),
  status               TEXT NOT NULL DEFAULT 'PENDING' CHECK (status IN ('PENDING','APPROVED','REJECTED')),
  decided_by           BIGINT,
  decided_at           TIMESTAMPTZ,
  note                 TEXT,
  created_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, account_id)           REFERENCES agent_payment_accounts (tenant_id, id),
  FOREIGN KEY (tenant_id, requested_version_id) REFERENCES agent_payment_account_versions (tenant_id, id)
);
CREATE INDEX ix_account_approvals_pending
  ON agent_payment_account_approvals (tenant_id, created_at) WHERE status = 'PENDING';  -- R6

-- ---- Ranking rows (database/06 §9) -------------------------------------------------------------------
CREATE TABLE agent_ranking_snapshots (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id      BIGINT NOT NULL,
  agent_id       BIGINT NOT NULL,
  domain         TEXT NOT NULL CHECK (domain IN ('DEPOSIT','WITHDRAWAL')),
  period_key     TEXT NOT NULL,
  rank           INTEGER NOT NULL CHECK (rank > 0),
  score          NUMERIC(12,6) NOT NULL,
  previous_rank  INTEGER,
  delta          INTEGER,
  config_version INTEGER NOT NULL,
  calculated_at  TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id),
  UNIQUE (tenant_id, domain, period_key, agent_id)
);
CREATE INDEX ix_ranking_latest ON agent_ranking_snapshots (tenant_id, domain, agent_id, period_key DESC);  -- R16

CREATE TABLE agent_ranking_overrides (
  id                     BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id              BIGINT NOT NULL,
  agent_id               BIGINT NOT NULL,
  domain                 TEXT NOT NULL CHECK (domain IN ('DEPOSIT','WITHDRAWAL')),
  automatic_score        NUMERIC(12,6),
  automatic_rank         INTEGER,
  override_score         NUMERIC(12,6),
  override_rank          INTEGER,
  effective_score        NUMERIC(12,6),
  effective_rank         INTEGER,
  reason                 TEXT NOT NULL,
  actor_id               BIGINT NOT NULL,
  created_at             TIMESTAMPTZ NOT NULL DEFAULT now(),
  expires_at_ranking_run TEXT NOT NULL,            -- the next scheduled run's period key
  version                INTEGER NOT NULL DEFAULT 1,
  superseded_by          BIGINT REFERENCES agent_ranking_overrides(id),
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id)
);

-- ---- §5.15 feature toggles (semantics: domains/28) ----------------------------------------------------
CREATE TABLE feature_catalog (
  key            TEXT PRIMARY KEY CHECK (key IN ('manual_deposits','deposit_proof_upload','outbound_webhooks',
                   'telegram_notifications','psp_callback_deposits','withdrawal_payout_proof_required',
                   'player_withdrawal_cancel','agent_topup_requests','agent_cashout_requests','tenant_reconciliation_feed')),
  feature_class  TEXT NOT NULL CHECK (feature_class IN ('OPTIONAL','CAPABILITY_GATED')),
  saas_default   BOOLEAN NOT NULL,
  agent_allowance BOOLEAN NOT NULL DEFAULT FALSE,
  dependencies   JSONB NOT NULL DEFAULT '[]',
  owner_doc      TEXT NOT NULL
);
CREATE TABLE platform_feature_boundaries (
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  key       TEXT NOT NULL REFERENCES feature_catalog(key),
  PRIMARY KEY (tenant_id, key)
);
CREATE TABLE tenant_features (
  tenant_id  BIGINT NOT NULL REFERENCES tenants(id),
  key        TEXT NOT NULL REFERENCES feature_catalog(key),
  enabled    BOOLEAN NOT NULL,
  config     JSONB,
  version    INTEGER NOT NULL DEFAULT 1,
  updated_by BIGINT NOT NULL,
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (tenant_id, key)
);
CREATE INDEX ix_tenant_features_enabled ON tenant_features (tenant_id) WHERE enabled;  -- R20
CREATE TABLE tenant_features_history (                -- DDL added by R5-015 (was a comment in §5.15)
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id   BIGINT NOT NULL REFERENCES tenants(id),
  key         TEXT NOT NULL REFERENCES feature_catalog(key),
  version     INTEGER NOT NULL,
  prior_row   JSONB NOT NULL,
  actor_realm TEXT NOT NULL CHECK (actor_realm IN ('SAAS','TENANT','SYSTEM')),
  actor_id    BIGINT,
  recorded_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, key, version)
);
CREATE TABLE agent_feature_allowances (
  tenant_id  BIGINT NOT NULL, agent_id BIGINT NOT NULL, key TEXT NOT NULL REFERENCES feature_catalog(key),
  enabled    BOOLEAN NOT NULL, granted_by BIGINT NOT NULL, granted_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (tenant_id, agent_id, key),
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id)
);
-- =====================================================================================
-- Part 3/5: provider journal, inbox, idempotency stores, webhooks, API logs, iframe
-- =====================================================================================

-- ---- §5.9 provider_operations (outbound journal) ----------------------------------------
CREATE TABLE provider_operations (
  id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id        BIGINT NOT NULL REFERENCES tenants(id),
  integration_id   BIGINT NOT NULL,
  transaction_ref  TEXT NOT NULL,                     -- DP-/WD-/MD- reference
  operation_type   TEXT NOT NULL
                     CHECK (operation_type IN
                       ('creditPlayer','holdWithdrawal','confirmWithdrawal',
                        'releaseWithdrawal','refundWithdrawal','lookupPlayer',
                        'getTransactionStatus','reportPaymentResult')),
  idempotency_key  TEXT NOT NULL,
  payload_hash     TEXT NOT NULL,
  status           TEXT NOT NULL DEFAULT 'PENDING'
                     CHECK (status IN ('PENDING','IN_FLIGHT','SUCCESS','FAILED','AMBIGUOUS')),
  attempt_count    INTEGER NOT NULL DEFAULT 0,
  provider_ref     TEXT,
  last_attempt_at  TIMESTAMPTZ,
  created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (integration_id, idempotency_key, operation_type),
  FOREIGN KEY (tenant_id, integration_id) REFERENCES tenant_provider_integrations (tenant_id, id)
);
CREATE INDEX ix_provop_recovery
  ON provider_operations (status, last_attempt_at)
  WHERE status IN ('PENDING','IN_FLIGHT','AMBIGUOUS');
CREATE INDEX ix_provop_integration_created ON provider_operations (integration_id, created_at);  -- R9
CREATE INDEX ix_provop_transaction_ref ON provider_operations (tenant_id, transaction_ref);

-- ---- §5.10 inbound_provider_callbacks (inbox) --------------------------------------------
CREATE TABLE inbound_provider_callbacks (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL REFERENCES tenants(id),
  integration_id     BIGINT NOT NULL,
  provider_event_ref TEXT NOT NULL,
  event_type         TEXT NOT NULL,
  body_digest        TEXT NOT NULL,
  signature_valid    BOOLEAN NOT NULL,
  received_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  processed_at       TIMESTAMPTZ,
  processing_result  TEXT,
  CONSTRAINT ux_inbox_event UNIQUE (integration_id, provider_event_ref),
  FOREIGN KEY (tenant_id, integration_id) REFERENCES tenant_provider_integrations (tenant_id, id)
);

-- ---- §5.11 idempotency_records (expiring) + provider_intents (permanent) -------------------
CREATE TABLE idempotency_records (
  id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id        BIGINT REFERENCES tenants(id),     -- NULL for SaaS-scope only
  scope_realm      TEXT NOT NULL CHECK (scope_realm IN
                     ('PROVIDER','IFRAME','AGENT','TENANT_USER','SAAS_USER','SYSTEM')),
  scope_id         TEXT NOT NULL,
  integration_id   BIGINT,
  api_credential_id BIGINT,
  operation_type   TEXT NOT NULL,
  idempotency_key  TEXT NOT NULL,
  request_hash     TEXT NOT NULL,
  response_status  INTEGER,
  response_body    JSONB,
  expires_at       TIMESTAMPTZ NOT NULL,
  created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  CONSTRAINT ux_idem UNIQUE (scope_realm, scope_id, operation_type, idempotency_key)
);
CREATE INDEX ix_idem_expiry ON idempotency_records (expires_at);

CREATE TABLE provider_intents (
  id                        BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id                 BIGINT NOT NULL REFERENCES tenants(id),
  integration_id            BIGINT NOT NULL,
  provider_intent_reference TEXT NOT NULL,
  bound_resource_type       TEXT NOT NULL,            -- checkout_session / deposit / withdrawal
  bound_resource_id         BIGINT NOT NULL,
  created_at                TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  CONSTRAINT ux_provider_intent UNIQUE (integration_id, provider_intent_reference),
  FOREIGN KEY (tenant_id, integration_id) REFERENCES tenant_provider_integrations (tenant_id, id)
);

-- ---- Webhooks + API logs (database/08 §7) ---------------------------------------------------
CREATE TABLE webhook_endpoints (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id      BIGINT NOT NULL REFERENCES tenants(id),
  integration_id BIGINT NOT NULL,
  url            TEXT NOT NULL CHECK (url LIKE 'https://%'),      -- https mandatory (api/07 §7)
  secret_ref     TEXT NOT NULL,
  event_types    JSONB NOT NULL DEFAULT '[]',
  signing_alg    TEXT NOT NULL DEFAULT 'HMAC-SHA256',
  active         BOOLEAN NOT NULL DEFAULT TRUE,
  created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, integration_id) REFERENCES tenant_provider_integrations (tenant_id, id)
);

CREATE TABLE webhook_deliveries (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id      BIGINT NOT NULL,
  endpoint_id    BIGINT NOT NULL,
  event_id       UUID NOT NULL,                       -- outbox linkage
  payload_hash   TEXT NOT NULL,
  signature_meta JSONB,
  attempt_no     INTEGER NOT NULL CHECK (attempt_no > 0),
  response_code  INTEGER,
  response_ms    INTEGER,
  next_retry_at  TIMESTAMPTZ,
  final_state    TEXT NOT NULL DEFAULT 'PENDING' CHECK (final_state IN ('PENDING','DELIVERED','EXHAUSTED')),
  created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (endpoint_id, event_id, attempt_no),
  FOREIGN KEY (tenant_id, endpoint_id) REFERENCES webhook_endpoints (tenant_id, id)
);
CREATE INDEX ix_webhook_retry ON webhook_deliveries (next_retry_at) WHERE final_state = 'PENDING';  -- R10

-- api_logs: RANGE-partitioned monthly from day one (database/02 §6/§8). The primary key
-- therefore includes the partition key. A DEFAULT partition keeps the reference schema
-- insertable; production creates monthly partitions ahead of need (database/11 §9.4).
CREATE TABLE api_logs (
  id             BIGINT GENERATED ALWAYS AS IDENTITY,
  tenant_id      BIGINT,
  integration_id BIGINT,
  direction      TEXT NOT NULL CHECK (direction IN ('INBOUND','OUTBOUND')),
  surface        TEXT NOT NULL,
  status_code    INTEGER,
  duration_ms    INTEGER,
  request        JSONB,                               -- redacted at write (Spec §32)
  response       JSONB,
  correlation_id TEXT NOT NULL,
  occurred_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  PRIMARY KEY (id, occurred_at)
) PARTITION BY RANGE (occurred_at);
CREATE TABLE api_logs_default PARTITION OF api_logs DEFAULT;
CREATE INDEX ix_api_logs_tenant_time ON api_logs (tenant_id, occurred_at);

-- ---- Iframe / checkout (database/08 §8) -------------------------------------------------------
CREATE TABLE tenant_iframe_configurations (
  id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id           BIGINT NOT NULL UNIQUE REFERENCES tenants(id),
  session_ttl_seconds INTEGER NOT NULL CHECK (session_ttl_seconds > 0),
  event_options       JSONB NOT NULL DEFAULT '{}',
  sandbox             BOOLEAN NOT NULL DEFAULT FALSE,
  updated_by          BIGINT,
  updated_at          TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE iframe_allowed_origins (
  id         BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id  BIGINT NOT NULL REFERENCES tenants(id),
  origin     TEXT NOT NULL,                           -- normalized scheme://host[:port]
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, origin)
);

-- ---- §5.12 checkout_sessions (R5-027: creating credential recorded; tenant-consistent) -----------
CREATE TABLE checkout_sessions (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL REFERENCES tenants(id),
  integration_id     BIGINT NOT NULL,
  api_credential_id  BIGINT NOT NULL,                 -- the creating credential = lineage root (api/02 §5, §7.2)
  session_token_hash TEXT NOT NULL UNIQUE,
  direction          TEXT NOT NULL CHECK (direction IN ('DEPOSIT','WITHDRAWAL')),
  player_ref_id      BIGINT NOT NULL,
  amount_policy      JSONB NOT NULL,
  currency           CHAR(3) NOT NULL REFERENCES currencies(code),
  allowed_methods    JSONB,
  provider_intent_id BIGINT,
  return_context     JSONB,                           -- opaque provider context echoed on status/feed rows (api/02 §4, §7.2)
  status             TEXT NOT NULL DEFAULT 'ACTIVE'
                       CHECK (status IN ('ACTIVE','CONSUMED','EXPIRED','REVOKED')),
  expires_at         TIMESTAMPTZ NOT NULL,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, integration_id)     REFERENCES tenant_provider_integrations (tenant_id, id),
  FOREIGN KEY (tenant_id, api_credential_id)  REFERENCES api_credentials (tenant_id, id),
  FOREIGN KEY (tenant_id, player_ref_id)      REFERENCES player_refs (tenant_id, id),
  FOREIGN KEY (tenant_id, provider_intent_id) REFERENCES provider_intents (tenant_id, id)
);
CREATE INDEX ix_checkout_expiry ON checkout_sessions (expires_at) WHERE status = 'ACTIVE';   -- R11
CREATE INDEX ix_checkout_credential ON checkout_sessions (tenant_id, api_credential_id);

CREATE TABLE checkout_events (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id   BIGINT NOT NULL,
  session_id  BIGINT NOT NULL,
  event_type  TEXT NOT NULL,
  metadata    JSONB,
  occurred_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, session_id) REFERENCES checkout_sessions (tenant_id, id)
);
CREATE INDEX ix_checkout_events_session ON checkout_events (session_id, occurred_at);
-- =====================================================================================
-- Part 4/5: financial core (database/03) and transaction tables (database/02 §5.5–5.8)
-- Deployment order is normative (database/12 §3): account + registry first, then the
-- transaction tables, then ledger/exposures/holds/obligations that reference them.
-- =====================================================================================

-- ---- database/03 §3 agent_float_accounts -------------------------------------------------
CREATE TABLE agent_float_accounts (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id       BIGINT NOT NULL REFERENCES tenants(id),
  agent_id        BIGINT NOT NULL,
  currency        CHAR(3) NOT NULL REFERENCES currencies(code),
  ledger_balance  NUMERIC(18,2) NOT NULL DEFAULT 0 CHECK (ledger_balance >= 0),
  last_sequence   BIGINT NOT NULL DEFAULT 0,
  version         BIGINT NOT NULL DEFAULT 0,
  created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  CONSTRAINT ux_float_account UNIQUE (tenant_id, agent_id, currency),
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id)
);

-- ---- database/03 §7 external_transaction_refs (unified registry) ---------------------------
CREATE TABLE external_transaction_refs (
  id            BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id     BIGINT NOT NULL REFERENCES tenants(id),
  scope_key     TEXT NOT NULL,
  ref_norm      TEXT NOT NULL,
  ref_token     TEXT,
  usage_type    TEXT NOT NULL CHECK (usage_type IN
                  ('DEPOSIT_SUBMISSION','MANUAL_DEPOSIT','WITHDRAWAL_PAYOUT')),
  source_id     BIGINT NOT NULL,
  outcome       TEXT NOT NULL DEFAULT 'ACTIVE'
                  CHECK (outcome IN ('ACTIVE','SUCCESSFUL','TERMINAL_FAILED')),
  created_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at    TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  CONSTRAINT ux_external_ref UNIQUE (tenant_id, scope_key, ref_norm)
);
CREATE INDEX ix_extref_lookup ON external_transaction_refs (tenant_id, ref_norm);   -- R15

-- ---- §5.5 deposit_requests -------------------------------------------------------------------
CREATE TABLE deposit_requests (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id         BIGINT NOT NULL REFERENCES tenants(id),
  reference         TEXT NOT NULL CONSTRAINT ck_deposit_reference_format CHECK (reference ~ '^DP-[0-9A-HJKMNP-TV-Z]{26}$'),   -- prefix + ULID (§3.1)
  player_ref_id     BIGINT NOT NULL,
  integration_id    BIGINT NOT NULL,
  checkout_session_id BIGINT NOT NULL,
  payment_method_id BIGINT NOT NULL,
  requested_amount  NUMERIC(18,2) NOT NULL CHECK (requested_amount > 0),
  confirmed_amount  NUMERIC(18,2) CHECK (confirmed_amount > 0),
  currency          CHAR(3) NOT NULL REFERENCES currencies(code),
  status            TEXT NOT NULL DEFAULT 'CREATED'
                      CHECK (status IN
                        ('CREATED','NO_AGENT_AVAILABLE','AGENT_ASSIGNED',
                         'AWAITING_PAYMENT','EXPIRED','PAYMENT_SUBMITTED',
                         'PAYMENT_NOT_FOUND','PROVIDER_CREDIT_PENDING',
                         'RECOVERY_PENDING','FAILED_PROVIDER','CONFIRMED')),
  customization_type TEXT NOT NULL DEFAULT 'NONE'
                      CHECK (customization_type IN ('NONE','DOWNWARD','UPWARD')),
  expiry_at         TIMESTAMPTZ,
  provider_finality_ref TEXT,
  resolved_on_behalf BOOLEAN NOT NULL DEFAULT FALSE,
  cap_day           DATE NOT NULL,                     -- creation day in tenant-local time = PLAYER-level window day (domains/24 §4.3; R5-002)
  finalized_at      TIMESTAMPTZ,
  provider_reversal_status TEXT NOT NULL DEFAULT 'NONE'
                      CHECK (provider_reversal_status IN
                        ('NONE','REPORTED','RESOLVED_AGENT_RECREDITED','RESOLVED_NO_RECREDIT')),
  provider_reversal_event_ref TEXT,
  provider_reversal_case_id   BIGINT,                  -- → fraud_flags(id), FK added in part 5
  provider_reversal_reported_at TIMESTAMPTZ,
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, reference),
  UNIQUE (reference),
  FOREIGN KEY (tenant_id, integration_id)      REFERENCES tenant_provider_integrations (tenant_id, id),
  FOREIGN KEY (tenant_id, player_ref_id)       REFERENCES player_refs (tenant_id, id),
  FOREIGN KEY (tenant_id, checkout_session_id) REFERENCES checkout_sessions (tenant_id, id),
  FOREIGN KEY (tenant_id, payment_method_id)   REFERENCES tenant_payment_methods (tenant_id, id),
  CONSTRAINT ck_deposit_confirmed_requires_terminal CHECK (
    (status = 'CONFIRMED') = (confirmed_amount IS NOT NULL AND provider_finality_ref IS NOT NULL)),
  CONSTRAINT ck_deposit_reversal_only_after_finality CHECK (
    provider_reversal_status = 'NONE' OR status = 'CONFIRMED')          -- domains/25 §4.1: post-finality attribute
);
CREATE INDEX ix_deposit_tenant_status_created ON deposit_requests (tenant_id, status, created_at);
CREATE INDEX ix_deposit_expiry ON deposit_requests (expiry_at) WHERE status = 'AWAITING_PAYMENT';
CREATE INDEX ix_deposit_submitted_aging ON deposit_requests (updated_at) WHERE status = 'PAYMENT_SUBMITTED';  -- R2
CREATE INDEX ix_deposit_finalized ON deposit_requests (tenant_id, integration_id, finalized_at, id)
  WHERE finalized_at IS NOT NULL;                                                                   -- R21
CREATE INDEX ix_deposit_player_day ON deposit_requests (tenant_id, player_ref_id, cap_day);           -- R26 player caps (domains/24 §7)

-- ---- §6 deposit satellites (column semantics: database/04 §4) ---------------------------------
CREATE TABLE deposit_payment_account_snapshots (
  id                    BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id             BIGINT NOT NULL,
  deposit_id            BIGINT NOT NULL UNIQUE,
  payment_method_id     BIGINT NOT NULL,
  account_id            BIGINT NOT NULL,
  account_version_id    BIGINT NOT NULL,
  account_holder        TEXT NOT NULL,
  account_number_masked TEXT NOT NULL,
  pii_vault_id          BIGINT,
  amount_displayed      NUMERIC(18,2) NOT NULL CHECK (amount_displayed > 0),
  snapshotted_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, deposit_id)         REFERENCES deposit_requests (tenant_id, id),
  FOREIGN KEY (tenant_id, account_id)         REFERENCES agent_payment_accounts (tenant_id, id),
  FOREIGN KEY (tenant_id, account_version_id) REFERENCES agent_payment_account_versions (tenant_id, id),
  FOREIGN KEY (tenant_id, payment_method_id)  REFERENCES tenant_payment_methods (tenant_id, id)
);

CREATE TABLE deposit_assignments (
  id                        BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id                 BIGINT NOT NULL,
  deposit_id                BIGINT NOT NULL UNIQUE,      -- exactly once, never redirected (Spec §12.5)
  agent_id                  BIGINT NOT NULL,
  account_snapshot_id       BIGINT NOT NULL,
  effective_parent_agent_id BIGINT,                      -- hierarchy snapshot (Spec §38.1)
  cap_day                   DATE NOT NULL,               -- AGENT-level consumption day, written by the assignment statement (domains/24 §4.3/§5; R5-002)
  assigned_at               TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, deposit_id)          REFERENCES deposit_requests (tenant_id, id),
  FOREIGN KEY (tenant_id, agent_id)            REFERENCES agents (tenant_id, id),
  FOREIGN KEY (tenant_id, account_snapshot_id) REFERENCES deposit_payment_account_snapshots (tenant_id, id),
  FOREIGN KEY (tenant_id, effective_parent_agent_id) REFERENCES agents (tenant_id, id)
);
CREATE INDEX ix_deposit_assign_agent_time ON deposit_assignments (tenant_id, agent_id, assigned_at);  -- R1
CREATE INDEX ix_deposit_assign_agent_day  ON deposit_assignments (tenant_id, agent_id, cap_day);      -- R17

CREATE TABLE deposit_payment_submissions (
  id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id        BIGINT NOT NULL,
  deposit_id       BIGINT NOT NULL UNIQUE,
  external_ref_id  BIGINT NOT NULL,
  proof_object_key TEXT,
  submitted_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, deposit_id)      REFERENCES deposit_requests (tenant_id, id),
  FOREIGN KEY (tenant_id, external_ref_id) REFERENCES external_transaction_refs (tenant_id, id)
);

CREATE TABLE deposit_customization_metadata (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL,
  deposit_id         BIGINT NOT NULL UNIQUE,
  customization_type TEXT NOT NULL CHECK (customization_type IN ('NONE','DOWNWARD','UPWARD')),
  requested_amount   NUMERIC(18,2) NOT NULL CHECK (requested_amount > 0),
  confirmed_amount   NUMERIC(18,2) NOT NULL CHECK (confirmed_amount > 0),
  difference         NUMERIC(18,2) NOT NULL,
  difference_pct     NUMERIC(9,4) NOT NULL,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, deposit_id) REFERENCES deposit_requests (tenant_id, id),
  CONSTRAINT ck_customization_direction CHECK (                         -- domains/08 definitions
       (customization_type = 'NONE'     AND confirmed_amount = requested_amount)
    OR (customization_type = 'DOWNWARD' AND confirmed_amount < requested_amount)
    OR (customization_type = 'UPWARD'   AND confirmed_amount > requested_amount))
);

-- ---- §5.6 manual_deposits -------------------------------------------------------------------------
CREATE TABLE manual_deposits (
  id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id        BIGINT NOT NULL REFERENCES tenants(id),
  reference        TEXT NOT NULL CONSTRAINT ck_manual_reference_format CHECK (reference ~ '^MD-[0-9A-HJKMNP-TV-Z]{26}$'),
  agent_id         BIGINT NOT NULL,
  player_ref_id    BIGINT NOT NULL,
  integration_id   BIGINT NOT NULL,                   -- the integration whose wallet is credited (R5-001: feed + R21)
  payment_method_id BIGINT NOT NULL,
  amount           NUMERIC(18,2) NOT NULL CHECK (amount > 0),
  currency         CHAR(3) NOT NULL REFERENCES currencies(code),
  external_ref_submitted TEXT NOT NULL,               -- the reference as entered at DRAFT (R5-030)
  external_ref_id  BIGINT,                            -- registry row, inserted by Flow 5 Phase A (lock position 4)
  reason_code      TEXT NOT NULL,
  related_deposit_id BIGINT,
  status           TEXT NOT NULL DEFAULT 'DRAFT'
                     CHECK (status IN
                       ('DRAFT','HARD_HOLD_CREATED','PROVIDER_CREDIT_PENDING',
                        'RECOVERY_PENDING','FAILED_PROVIDER','CONFIRMED')),
  provider_finality_ref TEXT,
  cap_day          DATE NOT NULL,                     -- set at DRAFT insert, re-stamped once by the Phase A consumption statement, then immutable (R5-002)
  finalized_at     TIMESTAMPTZ,
  provider_reversal_status TEXT NOT NULL DEFAULT 'NONE'
                     CHECK (provider_reversal_status IN
                       ('NONE','REPORTED','RESOLVED_AGENT_RECREDITED','RESOLVED_NO_RECREDIT')),
  provider_reversal_event_ref TEXT,
  provider_reversal_case_id   BIGINT,
  provider_reversal_reported_at TIMESTAMPTZ,
  created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, reference),
  UNIQUE (reference),
  FOREIGN KEY (tenant_id, agent_id)           REFERENCES agents (tenant_id, id),
  FOREIGN KEY (tenant_id, player_ref_id)      REFERENCES player_refs (tenant_id, id),
  FOREIGN KEY (tenant_id, integration_id)     REFERENCES tenant_provider_integrations (tenant_id, id),
  FOREIGN KEY (tenant_id, payment_method_id)  REFERENCES tenant_payment_methods (tenant_id, id),
  FOREIGN KEY (tenant_id, external_ref_id)    REFERENCES external_transaction_refs (tenant_id, id),
  FOREIGN KEY (tenant_id, related_deposit_id) REFERENCES deposit_requests (tenant_id, id),
  CONSTRAINT ck_manual_registry_after_draft CHECK (status = 'DRAFT' OR external_ref_id IS NOT NULL),
  CONSTRAINT ck_manual_confirmed_requires_finality CHECK (
    status <> 'CONFIRMED' OR provider_finality_ref IS NOT NULL),
  CONSTRAINT ck_manual_reversal_only_after_finality CHECK (
    provider_reversal_status = 'NONE' OR status = 'CONFIRMED')
);
CREATE INDEX ix_manual_agent_day ON manual_deposits (tenant_id, agent_id, cap_day);                 -- R19
CREATE INDEX ix_manual_finalized ON manual_deposits (tenant_id, integration_id, finalized_at, id)
  WHERE finalized_at IS NOT NULL;                                                                   -- R21 (R5-001)
CREATE INDEX ix_manual_tenant_status ON manual_deposits (tenant_id, status, created_at);

-- ---- §5.7 withdrawal_requests ------------------------------------------------------------------------
CREATE TABLE withdrawal_requests (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL REFERENCES tenants(id),
  reference          TEXT NOT NULL CONSTRAINT ck_withdrawal_reference_format CHECK (reference ~ '^WD-[0-9A-HJKMNP-TV-Z]{26}$'),
  player_ref_id      BIGINT NOT NULL,
  integration_id     BIGINT NOT NULL,
  checkout_session_id BIGINT NOT NULL,                -- creating session = cancel-actor binding + feed lineage (R5-027)
  payment_method_id  BIGINT NOT NULL,
  amount             NUMERIC(18,2) NOT NULL CHECK (amount > 0),
  currency           CHAR(3) NOT NULL REFERENCES currencies(code),
  status             TEXT NOT NULL DEFAULT 'CREATED'
                       CHECK (status IN
                         ('CREATED','HOLD_PENDING','HOLD_FAILED',
                          'PLAYER_BALANCE_HELD','AGENT_ASSIGNED','PROCESSING',
                          'FROZEN_FOR_REVIEW','PAYOUT_CLAIMED',
                          'PROVIDER_CONFIRM_PENDING','RECOVERY_PENDING',
                          'CANCEL_PENDING','PROVIDER_RELEASE_PENDING',
                          'CANCELLED','CONFIRMED',
                          'EXCEPTION_REVIEW','EXCEPTION_RESOLVED_CREDIT_AGENT',
                          'EXCEPTION_RESOLVED_UNPAID')),
  assignment_version INTEGER NOT NULL DEFAULT 0,
  redirect_count     INTEGER NOT NULL DEFAULT 0,
  max_reassignments  INTEGER NOT NULL CHECK (max_reassignments >= 0),   -- snapshot
  accept_sla_seconds     INTEGER NOT NULL CHECK (accept_sla_seconds > 0),      -- snapshot of tenant_settings.withdrawal_accept_sla_seconds (R5-009)
  processing_sla_seconds INTEGER NOT NULL CHECK (processing_sla_seconds > 0),  -- snapshot of tenant_settings.withdrawal_processing_sla_seconds (R5-009)
  processing_started_at  TIMESTAMPTZ,                -- AGENT_ASSIGNED → PROCESSING instant of the current assignment (SLA scan input)
  provider_hold_ref  TEXT,
  hold_expires_at    TIMESTAMPTZ,
  hold_disposition   TEXT CHECK (hold_disposition IN ('LAPSED_OR_NOT_FOUND','LIVE_CONFIRM_REJECTED')),
  payout_external_ref_id BIGINT,
  provider_finality_ref  TEXT,
  agent_confirmed_unpaid BOOLEAN,
  frozen_at          TIMESTAMPTZ,
  freeze_cause       TEXT CHECK (freeze_cause IN
                       ('AGENT_BLOCKED','AGENT_RISK_FROZEN','STAFF','EMERGENCY','HOLD_HORIZON','PROVIDER_HOLD_REVOKED')),  -- domains/10 §8.1 (R5-006)
  cap_day            DATE NOT NULL,                   -- creation day in tenant-local time = PLAYER-level window day (R5-002)
  finalized_at       TIMESTAMPTZ,
  resolved_by_staff  BOOLEAN NOT NULL DEFAULT FALSE,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, reference),
  UNIQUE (reference),
  FOREIGN KEY (tenant_id, integration_id)         REFERENCES tenant_provider_integrations (tenant_id, id),
  FOREIGN KEY (tenant_id, player_ref_id)          REFERENCES player_refs (tenant_id, id),
  FOREIGN KEY (tenant_id, checkout_session_id)    REFERENCES checkout_sessions (tenant_id, id),
  FOREIGN KEY (tenant_id, payment_method_id)      REFERENCES tenant_payment_methods (tenant_id, id),
  FOREIGN KEY (tenant_id, payout_external_ref_id) REFERENCES external_transaction_refs (tenant_id, id),
  CONSTRAINT ck_withdrawal_redirect_bound CHECK (redirect_count <= max_reassignments),
  CONSTRAINT ck_withdrawal_payout_requires_ref CHECK (
    status NOT IN ('PAYOUT_CLAIMED','PROVIDER_CONFIRM_PENDING','CONFIRMED',
                   'EXCEPTION_REVIEW','EXCEPTION_RESOLVED_CREDIT_AGENT','EXCEPTION_RESOLVED_UNPAID')
    OR payout_external_ref_id IS NOT NULL),
  CONSTRAINT ck_withdrawal_frozen_fields CHECK (
    (frozen_at IS NULL) = (freeze_cause IS NULL)
    AND (status <> 'FROZEN_FOR_REVIEW' OR frozen_at IS NOT NULL)),
  CONSTRAINT ck_withdrawal_confirmed_requires_finality CHECK (
    status <> 'CONFIRMED' OR provider_finality_ref IS NOT NULL),
  CONSTRAINT ck_withdrawal_exception_disposition CHECK (
    status NOT IN ('EXCEPTION_REVIEW','EXCEPTION_RESOLVED_CREDIT_AGENT','EXCEPTION_RESOLVED_UNPAID')
    OR hold_disposition IS NOT NULL)
);
CREATE INDEX ix_withdrawal_tenant_status ON withdrawal_requests (tenant_id, status, created_at);
CREATE INDEX ix_withdrawal_frozen ON withdrawal_requests (frozen_at) WHERE status = 'FROZEN_FOR_REVIEW';
CREATE INDEX ix_withdrawal_finalized ON withdrawal_requests (tenant_id, integration_id, finalized_at, id)
  WHERE finalized_at IS NOT NULL;                                                                    -- R21
CREATE INDEX ix_withdrawal_hold_horizon ON withdrawal_requests (hold_expires_at)
  WHERE status IN ('PLAYER_BALANCE_HELD','AGENT_ASSIGNED','PROCESSING') AND hold_expires_at IS NOT NULL;  -- R24 hold-horizon scan
CREATE INDEX ix_withdrawal_processing_sla ON withdrawal_requests (processing_started_at)
  WHERE status = 'PROCESSING';                                                                       -- R25 SLA scan
CREATE INDEX ix_withdrawal_player_day ON withdrawal_requests (tenant_id, player_ref_id, cap_day);                               -- R26

-- ---- §5.8 withdrawal_assignments ------------------------------------------------------------------------
CREATE TABLE withdrawal_assignments (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL,
  withdrawal_id      BIGINT NOT NULL,
  agent_id           BIGINT NOT NULL,
  assignment_version INTEGER NOT NULL CHECK (assignment_version >= 1),
  effective_parent_agent_id BIGINT,                   -- hierarchy snapshot per assignment (database/05 §4; R5-007)
  cap_day            DATE NOT NULL,                   -- AGENT-level consumption day of THIS assignment (R5-002)
  assigned_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  revoked_at         TIMESTAMPTZ,
  revoke_cause       TEXT,
  FOREIGN KEY (tenant_id, withdrawal_id) REFERENCES withdrawal_requests (tenant_id, id),
  FOREIGN KEY (tenant_id, agent_id)      REFERENCES agents (tenant_id, id),
  FOREIGN KEY (tenant_id, effective_parent_agent_id) REFERENCES agents (tenant_id, id),
  CONSTRAINT ux_assignment_version UNIQUE (withdrawal_id, assignment_version),
  CONSTRAINT ux_assignee_once      UNIQUE (withdrawal_id, agent_id),
  CONSTRAINT ck_assignment_revoke_pair CHECK ((revoked_at IS NULL) = (revoke_cause IS NULL))
);
CREATE UNIQUE INDEX ux_one_unrevoked_assignment
  ON withdrawal_assignments (withdrawal_id) WHERE revoked_at IS NULL;
CREATE INDEX ix_withdrawal_assign_agent     ON withdrawal_assignments (tenant_id, agent_id, revoked_at);  -- R3
CREATE INDEX ix_withdrawal_assign_agent_day ON withdrawal_assignments (tenant_id, agent_id, cap_day);     -- R18
CREATE INDEX ix_withdrawal_assign_accept_sla ON withdrawal_assignments (assigned_at) WHERE revoked_at IS NULL;  -- R25 accept-SLA scan

-- ---- §6 withdrawal satellites (database/05 §5–§6) ---------------------------------------------------------
CREATE TABLE withdrawal_payout_destination_snapshots (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL,
  withdrawal_id      BIGINT NOT NULL UNIQUE,
  payment_method_id  BIGINT NOT NULL,
  destination_masked TEXT NOT NULL,
  holder_name        TEXT,
  pii_vault_id       BIGINT,
  destination_source TEXT NOT NULL CHECK (destination_source IN ('PROVIDER_SUPPLIED','PLAYER_ENTERED')),  -- D-50.4
  snapshotted_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, withdrawal_id)     REFERENCES withdrawal_requests (tenant_id, id),
  FOREIGN KEY (tenant_id, payment_method_id) REFERENCES tenant_payment_methods (tenant_id, id),
  FOREIGN KEY (tenant_id, pii_vault_id)      REFERENCES player_pii_vault (tenant_id, id)
);

CREATE TABLE withdrawal_reason_snapshots (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL,
  withdrawal_id      BIGINT NOT NULL,
  assignment_version INTEGER NOT NULL,
  reason_id          BIGINT NOT NULL,
  code               TEXT NOT NULL,
  version            INTEGER NOT NULL,
  label              TEXT NOT NULL,
  category           TEXT NOT NULL,
  action             TEXT NOT NULL CHECK (action IN ('CANCEL','REDIRECT')),
  performance_impact TEXT NOT NULL CHECK (performance_impact IN ('NONE','NEGATIVE')),
  agent_confirmed_unpaid BOOLEAN,
  actor_type         TEXT NOT NULL CHECK (actor_type IN ('AGENT','STAFF','SYSTEM','PLAYER')),   -- domains/11 addendum
  actor_id           BIGINT,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, withdrawal_id) REFERENCES withdrawal_requests (tenant_id, id),
  FOREIGN KEY (tenant_id, reason_id)     REFERENCES tenant_withdrawal_reasons (tenant_id, id),
  UNIQUE (withdrawal_id, assignment_version)
);
CREATE INDEX ix_reason_snap_tenant_time ON withdrawal_reason_snapshots (tenant_id, created_at);   -- R4
CREATE INDEX ix_reason_snap_code_time   ON withdrawal_reason_snapshots (code, created_at);        -- R4

-- ---- database/03 §4 agent_float_ledger_entries ---------------------------------------------------------------
CREATE TABLE agent_float_ledger_entries (
  id                    BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id             BIGINT NOT NULL,
  float_account_id      BIGINT NOT NULL,
  sequence              BIGINT NOT NULL CHECK (sequence > 0),
  entry_type            TEXT NOT NULL CHECK (entry_type IN
                          ('DEPOSIT_DEBIT','WITHDRAWAL_CREDIT','MANUAL_DEPOSIT_DEBIT',
                           'ADMIN_TOPUP','ADMIN_DEDUCTION','COMMISSION_CREDIT',
                           'ADJUSTMENT_CREDIT','ADJUSTMENT_DEBIT','REVERSAL',
                           'WITHDRAWAL_EXCEPTION_CREDIT')),
  amount                NUMERIC(18,2) NOT NULL CHECK (amount <> 0),   -- signed
  balance_after         NUMERIC(18,2) NOT NULL CHECK (balance_after >= 0),
  currency              CHAR(3) NOT NULL REFERENCES currencies(code),
  transaction_reference TEXT,
  operation_reference   TEXT,
  provider_operation_id BIGINT,
  reversal_of           BIGINT REFERENCES agent_float_ledger_entries(id),
  actor_type            TEXT NOT NULL CHECK (actor_type IN ('AGENT','TENANT_USER','SAAS_USER','SYSTEM')),
  actor_id              BIGINT,
  reason                TEXT,
  bank_ref              TEXT,                         -- off-platform evidence reference (Spec §8.4; domains/26 tie split; R5-029)
  evidence_refs         JSONB,                        -- proof keys / evidence pointers (domains/29 §5; R5-029)
  correlation_id        TEXT NOT NULL,
  created_at            TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, float_account_id)      REFERENCES agent_float_accounts (tenant_id, id),
  FOREIGN KEY (tenant_id, provider_operation_id) REFERENCES provider_operations (tenant_id, id),
  CONSTRAINT ux_ledger_sequence UNIQUE (float_account_id, sequence)
);
-- Sign discipline: debit types are negative, credit types positive; REVERSAL takes either sign.
ALTER TABLE agent_float_ledger_entries ADD CONSTRAINT ck_ledger_sign CHECK (
  (entry_type IN ('DEPOSIT_DEBIT','MANUAL_DEPOSIT_DEBIT','ADMIN_DEDUCTION','ADJUSTMENT_DEBIT') AND amount < 0)
  OR
  (entry_type IN ('WITHDRAWAL_CREDIT','ADMIN_TOPUP','COMMISSION_CREDIT',
                  'ADJUSTMENT_CREDIT','WITHDRAWAL_EXCEPTION_CREDIT') AND amount > 0)
  OR (entry_type = 'REVERSAL')
);
CREATE UNIQUE INDEX ux_ledger_finality
  ON agent_float_ledger_entries (tenant_id, transaction_reference, entry_type)
  WHERE entry_type IN ('DEPOSIT_DEBIT','WITHDRAWAL_CREDIT','MANUAL_DEPOSIT_DEBIT','WITHDRAWAL_EXCEPTION_CREDIT');
ALTER TABLE agent_float_ledger_entries ADD CONSTRAINT ck_finality_refs CHECK (
  (entry_type NOT IN ('DEPOSIT_DEBIT','WITHDRAWAL_CREDIT','MANUAL_DEPOSIT_DEBIT','WITHDRAWAL_EXCEPTION_CREDIT'))
  OR (entry_type IN ('DEPOSIT_DEBIT','WITHDRAWAL_CREDIT','MANUAL_DEPOSIT_DEBIT')
      AND transaction_reference IS NOT NULL AND provider_operation_id IS NOT NULL)
  OR (entry_type = 'WITHDRAWAL_EXCEPTION_CREDIT' AND transaction_reference IS NOT NULL)
);
ALTER TABLE agent_float_ledger_entries ADD CONSTRAINT ck_reversal_ref CHECK (
  (entry_type = 'REVERSAL') = (reversal_of IS NOT NULL)
);
CREATE UNIQUE INDEX ux_one_reversal_per_original
  ON agent_float_ledger_entries (reversal_of) WHERE reversal_of IS NOT NULL;
CREATE UNIQUE INDEX ux_ledger_operation_ref
  ON agent_float_ledger_entries (tenant_id, operation_reference)
  WHERE operation_reference IS NOT NULL;
CREATE INDEX ix_ledger_tenant_created ON agent_float_ledger_entries (tenant_id, created_at, entry_type);  -- control projection (domains/26 §3)

-- ---- database/03 §5 routing_exposures / float_holds -------------------------------------------------------------
CREATE TABLE routing_exposures (
  id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id        BIGINT NOT NULL,
  float_account_id BIGINT NOT NULL,
  deposit_id       BIGINT NOT NULL,
  amount           NUMERIC(18,2) NOT NULL CHECK (amount > 0),
  status           TEXT NOT NULL DEFAULT 'ACTIVE'
                     CHECK (status IN ('ACTIVE','RELEASED','CONVERTED_TO_HOLD','PARTIALLY_CONVERTED')),
  released_amount  NUMERIC(18,2) NOT NULL DEFAULT 0 CHECK (released_amount >= 0),
  created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  resolved_at      TIMESTAMPTZ,
  FOREIGN KEY (tenant_id, float_account_id) REFERENCES agent_float_accounts (tenant_id, id),
  FOREIGN KEY (tenant_id, deposit_id)       REFERENCES deposit_requests (tenant_id, id),
  CONSTRAINT ux_exposure_per_deposit UNIQUE (deposit_id),
  CONSTRAINT ck_exposure_released_bound CHECK (released_amount <= amount)   -- database/03 §5 note 5
);
CREATE INDEX ix_exposure_active ON routing_exposures (float_account_id, amount) WHERE status = 'ACTIVE';

CREATE TABLE float_holds (
  id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id        BIGINT NOT NULL,
  float_account_id BIGINT NOT NULL,
  source_type      TEXT NOT NULL CHECK (source_type IN ('DEPOSIT','MANUAL_DEPOSIT')),
  source_id        BIGINT NOT NULL,
  amount           NUMERIC(18,2) NOT NULL CHECK (amount > 0),
  status           TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','RELEASED','CONVERTED')),
  converted_ledger_entry_id BIGINT,
  created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  resolved_at      TIMESTAMPTZ,
  FOREIGN KEY (tenant_id, float_account_id) REFERENCES agent_float_accounts (tenant_id, id),
  FOREIGN KEY (tenant_id, converted_ledger_entry_id) REFERENCES agent_float_ledger_entries (tenant_id, id),
  CONSTRAINT ux_hold_per_source UNIQUE (source_type, source_id),
  CONSTRAINT ck_converted_has_entry CHECK ((status = 'CONVERTED') = (converted_ledger_entry_id IS NOT NULL))
);
CREATE INDEX ix_hold_active ON float_holds (float_account_id, amount) WHERE status = 'ACTIVE';
CREATE INDEX ix_hold_aging  ON float_holds (created_at) WHERE status = 'ACTIVE';
CREATE UNIQUE INDEX ux_hold_entry ON float_holds (converted_ledger_entry_id)
  WHERE converted_ledger_entry_id IS NOT NULL;

-- ---- database/03 §6 pending_reversals ----------------------------------------------------------------------------
CREATE TABLE pending_reversals (
  id                       BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id                BIGINT NOT NULL,
  float_account_id         BIGINT NOT NULL,
  original_ledger_entry_id BIGINT NOT NULL,
  amount                   NUMERIC(18,2) NOT NULL CHECK (amount > 0),
  reason                   TEXT NOT NULL,
  evidence_refs            JSONB,
  created_by_type          TEXT NOT NULL CHECK (created_by_type IN ('TENANT_USER','SAAS_USER','SYSTEM')),  -- Flow 22: staff or system fraud workflow (R5-028)
  created_by               BIGINT,
  status                   TEXT NOT NULL DEFAULT 'OUTSTANDING' CHECK (status IN ('OUTSTANDING','POSTED')),
  posted_reversal_entry_id BIGINT,
  created_at               TIMESTAMPTZ NOT NULL DEFAULT now(),
  posted_at                TIMESTAMPTZ,
  FOREIGN KEY (tenant_id, float_account_id)         REFERENCES agent_float_accounts (tenant_id, id),
  FOREIGN KEY (tenant_id, original_ledger_entry_id) REFERENCES agent_float_ledger_entries (tenant_id, id),
  FOREIGN KEY (tenant_id, posted_reversal_entry_id) REFERENCES agent_float_ledger_entries (tenant_id, id),
  CONSTRAINT ux_pending_per_original UNIQUE (original_ledger_entry_id),
  CONSTRAINT ck_posted_has_entry CHECK ((status = 'POSTED') = (posted_reversal_entry_id IS NOT NULL)),
  CONSTRAINT ck_pending_creator CHECK ((created_by_type = 'SYSTEM') = (created_by IS NULL))
);
CREATE INDEX ix_pending_outstanding ON pending_reversals (float_account_id, created_at) WHERE status = 'OUTSTANDING';
CREATE UNIQUE INDEX ux_pending_posted_entry ON pending_reversals (posted_reversal_entry_id)
  WHERE posted_reversal_entry_id IS NOT NULL;
-- =====================================================================================
-- Part 5/5: funding requests, emergency controls, fraud, audit/state/outbox,
--           notification log, cross-part FKs, append-only enforcement, grants
-- =====================================================================================

-- ---- §5.16 float_funding_requests (semantics: domains/29) ---------------------------------
CREATE TABLE float_funding_requests (
  id                 BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id          BIGINT NOT NULL REFERENCES tenants(id),
  reference          TEXT NOT NULL CONSTRAINT ck_ffr_reference_format CHECK (reference ~ '^FR-[0-9A-HJKMNP-TV-Z]{26}$'),
  agent_id           BIGINT NOT NULL,
  kind               TEXT NOT NULL CHECK (kind IN ('TOPUP','CASHOUT')),
  amount             NUMERIC(18,2) NOT NULL CHECK (amount > 0),
  currency           CHAR(3) NOT NULL REFERENCES currencies(code),
  agent_bank_ref     TEXT,
  proof_object_key   TEXT,
  proof_digest       TEXT,
  payload_hash       TEXT NOT NULL,
  status             TEXT NOT NULL DEFAULT 'SUBMITTED'
                       CHECK (status IN ('SUBMITTED','UNDER_REVIEW','APPROVED','REJECTED','EXECUTED','WITHDRAWN')),
  reviewer_id        BIGINT,
  decided_by         BIGINT,
  decided_at         TIMESTAMPTZ,
  decision_reason    TEXT,
  rejection_resubmittable BOOLEAN,
  dual_approval_request_id BIGINT REFERENCES dual_approval_requests(id),
  executed_ledger_entry_id BIGINT UNIQUE,
  executed_at        TIMESTAMPTZ,
  review_sla_at      TIMESTAMPTZ NOT NULL,
  created_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at         TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  UNIQUE (tenant_id, reference),
  UNIQUE (reference),
  FOREIGN KEY (tenant_id, agent_id)                 REFERENCES agents (tenant_id, id),
  FOREIGN KEY (tenant_id, reviewer_id)              REFERENCES tenant_users (tenant_id, id),
  FOREIGN KEY (tenant_id, decided_by)               REFERENCES tenant_users (tenant_id, id),
  FOREIGN KEY (tenant_id, executed_ledger_entry_id) REFERENCES agent_float_ledger_entries (tenant_id, id),
  CONSTRAINT ck_ffr_executed_requires_entry CHECK ((status = 'EXECUTED') = (executed_ledger_entry_id IS NOT NULL)),
  CONSTRAINT ck_ffr_rejection_flag CHECK ((status = 'REJECTED') = (rejection_resubmittable IS NOT NULL)),
  CONSTRAINT ck_ffr_rejection_reason CHECK (status <> 'REJECTED' OR decision_reason IS NOT NULL)
);
CREATE UNIQUE INDEX ux_ffr_one_open_per_agent_kind
  ON float_funding_requests (tenant_id, agent_id, kind)
  WHERE status IN ('SUBMITTED','UNDER_REVIEW','APPROVED');
CREATE UNIQUE INDEX ux_ffr_proof_digest
  ON float_funding_requests (tenant_id, proof_digest)
  WHERE proof_digest IS NOT NULL
    AND status IN ('SUBMITTED','UNDER_REVIEW','APPROVED','EXECUTED');
CREATE INDEX ix_ffr_queue ON float_funding_requests (tenant_id, status, created_at);   -- R22

-- ---- §6 emergency_controls (+history) — semantics: domains/23 §2 (R5-031 row shape) ----------
CREATE TABLE emergency_controls (
  id                  BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  activation_group_id UUID NOT NULL DEFAULT gen_random_uuid(),   -- one activation = one or more rows (multi-method / multi-integration)
  tenant_id           BIGINT REFERENCES tenants(id),             -- NULL = platform-level
  scope_kind          TEXT NOT NULL CHECK (scope_kind IN
                        ('DIRECTION','METHOD','RAIL','INTEGRATION','AGENT','THRESHOLD','TENANT','PLATFORM')),
  direction           TEXT NOT NULL DEFAULT 'BOTH' CHECK (direction IN ('DEPOSITS','WITHDRAWALS','BOTH')),
  payment_method_id   BIGINT,
  rail_code           TEXT REFERENCES payment_methods_catalog(code),
  integration_id      BIGINT REFERENCES tenant_provider_integrations(id),
  provider_id         BIGINT REFERENCES provider_definitions(id),   -- platform "provider-wide" integration scope (domains/23 §2)
  agent_id            BIGINT,
  block_above         NUMERIC(18,2) CHECK (block_above > 0),
  block_below         NUMERIC(18,2) CHECK (block_below > 0),
  reason              TEXT NOT NULL,
  activated_by_realm  TEXT NOT NULL CHECK (activated_by_realm IN ('SAAS','TENANT')),
  activated_by        BIGINT NOT NULL,
  activated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  auto_expires_at     TIMESTAMPTZ,
  deactivated_by_realm TEXT CHECK (deactivated_by_realm IN ('SAAS','TENANT','SYSTEM')),
  deactivated_by      BIGINT,
  deactivated_at      TIMESTAMPTZ,
  status              TEXT NOT NULL DEFAULT 'ACTIVE' CHECK (status IN ('ACTIVE','EXPIRED','DEACTIVATED')),
  dual_approval_request_id BIGINT REFERENCES dual_approval_requests(id),
  FOREIGN KEY (tenant_id, payment_method_id) REFERENCES tenant_payment_methods (tenant_id, id),
  FOREIGN KEY (tenant_id, agent_id)          REFERENCES agents (tenant_id, id),
  -- the scope_kind's own dimension column is present; other dimension columns may narrow the
  -- same row (domains/23 §2 "combinable within an activation" — intersection inside a row,
  -- union across rows):
  CONSTRAINT ck_emergency_scope_columns CHECK (
       (scope_kind = 'DIRECTION'   AND direction <> 'BOTH')
    OR (scope_kind = 'METHOD'      AND payment_method_id IS NOT NULL)
    OR (scope_kind = 'RAIL'        AND rail_code IS NOT NULL)
    OR (scope_kind = 'INTEGRATION' AND (integration_id IS NOT NULL OR provider_id IS NOT NULL))
    OR (scope_kind = 'AGENT'       AND agent_id IS NOT NULL)
    OR (scope_kind = 'THRESHOLD'   AND (block_above IS NOT NULL OR block_below IS NOT NULL))
    OR (scope_kind = 'TENANT'      AND tenant_id IS NOT NULL)
    OR (scope_kind = 'PLATFORM'    AND tenant_id IS NULL)),
  -- level rules (domains/23 §2 "Level" column):
  CONSTRAINT ck_emergency_level CHECK (
        (scope_kind NOT IN ('RAIL','PLATFORM') OR tenant_id IS NULL)
    AND (scope_kind NOT IN ('METHOD','AGENT','TENANT') OR tenant_id IS NOT NULL)
    AND (tenant_id IS NOT NULL OR activated_by_realm = 'SAAS')),
  -- widest scopes are dual-approved (domains/23 §3.3/§4):
  CONSTRAINT ck_emergency_dual_widest CHECK (
    scope_kind NOT IN ('RAIL','PLATFORM') OR dual_approval_request_id IS NOT NULL),
  CONSTRAINT ck_emergency_threshold_order CHECK (
    block_above IS NULL OR block_below IS NULL OR block_below < block_above),
  CONSTRAINT ck_emergency_deactivation CHECK ((status = 'ACTIVE') = (deactivated_at IS NULL))
);
CREATE INDEX ix_emergency_active ON emergency_controls (tenant_id, status) WHERE status = 'ACTIVE';   -- R23

CREATE TABLE emergency_controls_history (
  id          BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  control_id  BIGINT NOT NULL REFERENCES emergency_controls(id),
  change      TEXT NOT NULL CHECK (change IN ('ACTIVATED','DEACTIVATED','EXPIRED')),
  row_image   JSONB NOT NULL,
  actor_realm TEXT NOT NULL CHECK (actor_realm IN ('SAAS','TENANT','SYSTEM')),
  actor_id    BIGINT,
  recorded_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

-- ---- Fraud (database/09 §6) -----------------------------------------------------------------------
CREATE TABLE fraud_rules (
  id               BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id        BIGINT REFERENCES tenants(id),      -- NULL = SaaS template
  rule_key         TEXT NOT NULL,
  config           JSONB NOT NULL DEFAULT '{}',
  severity_default TEXT NOT NULL,
  active           BOOLEAN NOT NULL DEFAULT TRUE,
  version          INTEGER NOT NULL DEFAULT 1,
  created_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at       TIMESTAMPTZ NOT NULL DEFAULT now(),
  CONSTRAINT ux_fraud_rule UNIQUE NULLS NOT DISTINCT (tenant_id, rule_key)
);

CREATE TABLE fraud_signals (
  id           BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id    BIGINT NOT NULL REFERENCES tenants(id),
  rule_key     TEXT NOT NULL,
  rule_version INTEGER NOT NULL,
  subject_type TEXT NOT NULL CHECK (subject_type IN ('AGENT','PLAYER','STAFF','INTEGRATION','TRANSACTION')),
  subject_id   BIGINT NOT NULL,
  severity     TEXT NOT NULL,
  window_start TIMESTAMPTZ,
  window_end   TIMESTAMPTZ,
  evidence     JSONB NOT NULL,
  occurred_at  TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ix_fraud_signals_subject  ON fraud_signals (subject_type, subject_id, occurred_at);   -- R12
CREATE INDEX ix_fraud_signals_severity ON fraud_signals (tenant_id, severity, occurred_at);        -- R12

CREATE TABLE fraud_flags (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id         BIGINT NOT NULL REFERENCES tenants(id),
  subject_type      TEXT NOT NULL CHECK (subject_type IN ('AGENT','PLAYER','STAFF','INTEGRATION','TRANSACTION')),
  subject_id        BIGINT NOT NULL,
  flagged_by_type   TEXT NOT NULL CHECK (flagged_by_type IN ('TENANT_USER','SAAS_USER','SYSTEM')),
  flagged_by        BIGINT,
  assigned_to       BIGINT,
  status            TEXT NOT NULL DEFAULT 'OPEN'
                      CHECK (status IN ('OPEN','UNDER_REVIEW','RESOLVED_ACTIONED','RESOLVED_CLEARED')),  -- stored strings; domains/15 §5 (R5-010)
  linked_signal_ids JSONB NOT NULL DEFAULT '[]',
  resolution_note   TEXT,
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (tenant_id, id),
  CONSTRAINT ck_flag_resolution_note CHECK (status NOT IN ('RESOLVED_ACTIONED','RESOLVED_CLEARED') OR resolution_note IS NOT NULL)
);
-- provider-reversal risk case linkage (domains/25 §4.2: the case IS a fraud_flags row)
ALTER TABLE deposit_requests ADD CONSTRAINT fk_deposit_reversal_case
  FOREIGN KEY (tenant_id, provider_reversal_case_id) REFERENCES fraud_flags (tenant_id, id);
ALTER TABLE manual_deposits ADD CONSTRAINT fk_manual_reversal_case
  FOREIGN KEY (tenant_id, provider_reversal_case_id) REFERENCES fraud_flags (tenant_id, id);

-- ---- §5.14 audit_events / transaction_state_events / outbox_messages ---------------------------------
CREATE TABLE audit_events (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id      BIGINT,                              -- NULL for SaaS-scope events
  actor_type     TEXT NOT NULL CHECK (actor_type IN ('SAAS_USER','TENANT_USER','AGENT','SYSTEM','PROVIDER','PLAYER')),  -- PLAYER: domains/27 §9 (R5-005)
  actor_id       BIGINT,
  action         TEXT NOT NULL,
  entity_type    TEXT NOT NULL,
  entity_id      BIGINT,
  before_value   JSONB,
  after_value    JSONB,
  reason         TEXT,
  ip             INET,
  device_session TEXT,
  correlation_id TEXT NOT NULL,
  occurred_at    TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ix_audit_tenant_time ON audit_events (tenant_id, occurred_at);
CREATE INDEX ix_audit_entity      ON audit_events (entity_type, entity_id, occurred_at);

CREATE TABLE transaction_state_events (
  id              BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id       BIGINT NOT NULL,
  resource_type   TEXT NOT NULL CHECK (resource_type IN
                    ('DEPOSIT','MANUAL_DEPOSIT','WITHDRAWAL','FUNDING_REQUEST')),   -- FUNDING_REQUEST: domains/29 §5 (R5-026)
  resource_id     BIGINT NOT NULL,
  from_status     TEXT,
  to_status       TEXT NOT NULL,
  assignment_version INTEGER,
  cause           TEXT NOT NULL CHECK (cause IN ('AGENT_ACTION','STAFF','SYSTEM','PROVIDER','PLAYER')),  -- actor class (R5-005)
  cause_detail    TEXT,                               -- owner-defined closed value: freeze cause (domains/10 §8.1), system reason code, cancel origin (R5-006)
  actor_id        BIGINT,
  correlation_id  TEXT NOT NULL,
  occurred_at     TIMESTAMPTZ NOT NULL DEFAULT now()
);
CREATE INDEX ix_tse_resource ON transaction_state_events (resource_type, resource_id, id);

CREATE TABLE outbox_messages (
  id             BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id      BIGINT,                              -- NULL for platform-scope events (platform emergency controls)
  event_id       UUID NOT NULL DEFAULT gen_random_uuid(),
  event_type     TEXT NOT NULL,
  schema_version INTEGER NOT NULL DEFAULT 1,
  resource_type  TEXT NOT NULL,
  resource_id    BIGINT NOT NULL,
  resource_version BIGINT,
  payload        JSONB NOT NULL,
  status         TEXT NOT NULL DEFAULT 'PENDING' CHECK (status IN ('PENDING','PUBLISHED','FAILED','DEAD')),
  attempt_count  INTEGER NOT NULL DEFAULT 0,
  available_at   TIMESTAMPTZ NOT NULL DEFAULT now(),
  published_at   TIMESTAMPTZ,
  created_at     TIMESTAMPTZ NOT NULL DEFAULT now(),
  UNIQUE (event_id)
);
CREATE INDEX ix_outbox_pending ON outbox_messages (available_at) WHERE status IN ('PENDING','FAILED');

-- ---- notification_deliveries (database/09 §8) --------------------------------------------------------
CREATE TABLE notification_deliveries (
  id                BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id         BIGINT NOT NULL REFERENCES tenants(id),
  channel           TEXT NOT NULL CHECK (channel IN ('TELEGRAM','IN_APP','PUSH')),
  agent_id          BIGINT,
  user_id           BIGINT,
  notification_type TEXT NOT NULL,
  outbox_event_id   UUID,
  attempt_no        INTEGER NOT NULL DEFAULT 1 CHECK (attempt_no > 0),
  status            TEXT NOT NULL CHECK (status IN ('SENT','FAILED','EXHAUSTED')),
  provider_response_meta JSONB,
  created_at        TIMESTAMPTZ NOT NULL DEFAULT now(),
  FOREIGN KEY (tenant_id, agent_id) REFERENCES agents (tenant_id, id),
  CHECK (agent_id IS NOT NULL OR user_id IS NOT NULL)
);
CREATE INDEX ix_notification_agent ON notification_deliveries (agent_id, created_at);   -- R14

-- =====================================================================================
-- Append-only enforcement (database/02 §3.7, database/03 §4.1)
-- Grants are the primary control; triggers are the belt-and-braces backstop.
-- =====================================================================================
DO $$
DECLARE t text;
BEGIN
  FOREACH t IN ARRAY ARRAY[
    'agent_float_ledger_entries','audit_events','transaction_state_events',
    'deposit_payment_account_snapshots','withdrawal_payout_destination_snapshots',
    'withdrawal_reason_snapshots','deposit_customization_metadata',
    'deposit_assignments','deposit_payment_submissions',
    'agent_payment_account_versions',
    'tenant_settings_history','tenant_features_history','emergency_controls_history',
    'agent_ranking_snapshots','fraud_signals','checkout_events','mfa_reauth_events',
    'notification_deliveries','provider_intents'
  ] LOOP
    EXECUTE format('CREATE TRIGGER tg_%s_append_only BEFORE UPDATE OR DELETE ON %I
                    FOR EACH ROW EXECUTE FUNCTION forbid_mutation()', t, t);
  END LOOP;
END $$;

-- Append-only except whitelisted columns:
CREATE TRIGGER tg_inbox_append_only BEFORE UPDATE OR DELETE ON inbound_provider_callbacks
  FOR EACH ROW EXECUTE FUNCTION forbid_mutation_except('processed_at','processing_result');
CREATE TRIGGER tg_webhook_deliveries_append_only BEFORE UPDATE OR DELETE ON webhook_deliveries
  FOR EACH ROW EXECUTE FUNCTION forbid_mutation_except('response_code','response_ms','next_retry_at','final_state');
CREATE TRIGGER tg_hierarchy_history_append_only BEFORE UPDATE OR DELETE ON agent_hierarchy_history
  FOR EACH ROW EXECUTE FUNCTION forbid_mutation_except('effective_to');
CREATE TRIGGER tg_withdrawal_assignments_guard BEFORE UPDATE OR DELETE ON withdrawal_assignments
  FOR EACH ROW EXECUTE FUNCTION forbid_mutation_except('revoked_at','revoke_cause');
CREATE TRIGGER tg_registry_guard BEFORE UPDATE OR DELETE ON external_transaction_refs
  FOR EACH ROW EXECUTE FUNCTION forbid_mutation_except('outcome','updated_at');

-- Write-once / immutable snapshot columns on the transaction rows (database/04 §3, database/05 §3):
CREATE FUNCTION forbid_change_of() RETURNS trigger AS $$
DECLARE k text; o jsonb := to_jsonb(OLD); n jsonb := to_jsonb(NEW);
BEGIN
  FOREACH k IN ARRAY TG_ARGV LOOP
    IF (o -> k) IS DISTINCT FROM (n -> k) THEN
      RAISE EXCEPTION '%.% is immutable', TG_TABLE_NAME, k USING ERRCODE = 'restrict_violation';
    END IF;
  END LOOP;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE FUNCTION forbid_rewrite_of() RETURNS trigger AS $$   -- write-once: NULL → value allowed, value → other value forbidden
DECLARE k text; o jsonb := to_jsonb(OLD); n jsonb := to_jsonb(NEW);
BEGIN
  FOREACH k IN ARRAY TG_ARGV LOOP
    IF (o -> k) <> 'null'::jsonb AND (o -> k) IS DISTINCT FROM (n -> k) THEN
      RAISE EXCEPTION '%.% is write-once', TG_TABLE_NAME, k USING ERRCODE = 'restrict_violation';
    END IF;
  END LOOP;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;

CREATE TRIGGER tg_deposit_immutable BEFORE UPDATE ON deposit_requests FOR EACH ROW
  EXECUTE FUNCTION forbid_change_of('tenant_id','reference','player_ref_id','integration_id',
                                    'checkout_session_id','payment_method_id','requested_amount','currency','cap_day');
CREATE TRIGGER tg_deposit_write_once BEFORE UPDATE ON deposit_requests FOR EACH ROW
  EXECUTE FUNCTION forbid_rewrite_of('expiry_at','confirmed_amount','provider_finality_ref','finalized_at');
CREATE TRIGGER tg_manual_immutable BEFORE UPDATE ON manual_deposits FOR EACH ROW
  EXECUTE FUNCTION forbid_change_of('tenant_id','reference','agent_id','player_ref_id','integration_id',
                                    'payment_method_id','amount','currency');
CREATE TRIGGER tg_manual_write_once BEFORE UPDATE ON manual_deposits FOR EACH ROW
  EXECUTE FUNCTION forbid_rewrite_of('external_ref_id','provider_finality_ref','finalized_at');
CREATE TRIGGER tg_withdrawal_immutable BEFORE UPDATE ON withdrawal_requests FOR EACH ROW
  EXECUTE FUNCTION forbid_change_of('tenant_id','reference','player_ref_id','integration_id','checkout_session_id',
                                    'payment_method_id','amount','currency','max_reassignments',
                                    'accept_sla_seconds','processing_sla_seconds','cap_day');
CREATE TRIGGER tg_withdrawal_write_once BEFORE UPDATE ON withdrawal_requests FOR EACH ROW
  EXECUTE FUNCTION forbid_rewrite_of('provider_hold_ref','payout_external_ref_id','provider_finality_ref','finalized_at');
CREATE TRIGGER tg_ffr_immutable BEFORE UPDATE ON float_funding_requests FOR EACH ROW
  EXECUTE FUNCTION forbid_change_of('tenant_id','reference','agent_id','kind','amount','currency',
                                    'agent_bank_ref','proof_object_key','proof_digest','payload_hash','review_sla_at');
CREATE TRIGGER tg_catalog_code_immutable BEFORE UPDATE ON payment_methods_catalog FOR EACH ROW
  EXECUTE FUNCTION forbid_change_of('code');

-- Monotonic counters (database/05 §3): assignment_version and redirect_count never decrease.
CREATE FUNCTION tg_withdrawal_monotonic() RETURNS trigger AS $$
BEGIN
  IF NEW.assignment_version < OLD.assignment_version OR NEW.redirect_count < OLD.redirect_count THEN
    RAISE EXCEPTION 'withdrawal counters are monotonic' USING ERRCODE = 'restrict_violation';
  END IF;
  RETURN NEW;
END;
$$ LANGUAGE plpgsql;
CREATE TRIGGER tg_withdrawal_counters BEFORE UPDATE ON withdrawal_requests FOR EACH ROW
  EXECUTE FUNCTION tg_withdrawal_monotonic();

-- =====================================================================================
-- Grants (database/02 §9; database/03 §4.1; database/08 §16)
-- =====================================================================================
GRANT USAGE ON SCHEMA public TO app_rw, app_ro, app_certify;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO app_ro;
GRANT SELECT, INSERT, UPDATE ON ALL TABLES IN SCHEMA public TO app_rw;       -- no DELETE by default, no DDL
GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO app_rw;

-- self-purging operational tables: DELETE permitted (database/02 §8; 98 D-50.8 interim)
GRANT DELETE ON outbox_messages, idempotency_records, user_sessions TO app_rw;
-- DRAFT manual-deposit purge (backend/05 §7): a narrowly-scoped maintenance function instead of a
-- table-wide DELETE grant — manual_deposits stays undeletable for app_rw outside status DRAFT.
CREATE FUNCTION purge_manual_deposit_drafts(older_than INTERVAL) RETURNS BIGINT AS $$
  WITH d AS (DELETE FROM manual_deposits
             WHERE status = 'DRAFT' AND created_at < now() - older_than RETURNING 1)
  SELECT count(*) FROM d;
$$ LANGUAGE sql SECURITY DEFINER SET search_path = public;
REVOKE ALL ON FUNCTION purge_manual_deposit_drafts(INTERVAL) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION purge_manual_deposit_drafts(INTERVAL) TO app_rw;

-- append-only: no UPDATE (and no DELETE) for the application role
REVOKE UPDATE ON
  agent_float_ledger_entries, audit_events, transaction_state_events,
  deposit_payment_account_snapshots, withdrawal_payout_destination_snapshots,
  withdrawal_reason_snapshots, deposit_customization_metadata, deposit_assignments,
  deposit_payment_submissions, agent_payment_account_versions,
  tenant_settings_history, tenant_features_history, emergency_controls_history,
  agent_ranking_snapshots, fraud_signals, checkout_events, mfa_reauth_events,
  notification_deliveries, provider_intents
FROM app_rw;

-- capability rows are written only by the certification pipeline identity (database/08 §16)
REVOKE INSERT, UPDATE ON provider_capabilities FROM app_rw;
GRANT SELECT, INSERT, UPDATE ON provider_capabilities TO app_certify;
-- catalogs and boundaries are SaaS-migration-owned
REVOKE INSERT, UPDATE ON currencies, feature_catalog, permissions FROM app_rw;
