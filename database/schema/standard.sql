-- The standard connection: one way for every betting site to connect, where the site changes the player's balance itself
-- and Lala Pay only sends the result. See docs/DECISIONS.md, "The standard connection".

ALTER TABLE checkout_sessions
  -- Where the full payment page takes the player afterwards.
  ADD COLUMN return_url TEXT CHECK (length(return_url) <= 2000),
  -- Who ended a page nobody used. The betting site was told, so it can close its order.
  ADD COLUMN closed_by TEXT CHECK (closed_by IN ('PLAYER','SITE','TIME','KEY'));

-- Which connection did this player use last?
CREATE INDEX ix_session_player ON checkout_sessions (player_ref_id, id);

-- What the player must send after paying. One of the two is always needed.
ALTER TABLE tenant_settings
  ADD COLUMN deposit_code_required BOOLEAN NOT NULL DEFAULT TRUE,
  ADD COLUMN deposit_picture_required BOOLEAN NOT NULL DEFAULT FALSE,
  ADD CONSTRAINT ck_settings_deposit_proof CHECK (deposit_code_required OR deposit_picture_required);

-- With a picture only, the agent types the bank reference from the picture. It is registered then, so it still counts once.
ALTER TABLE deposit_payment_submissions
  ALTER COLUMN external_ref_id DROP NOT NULL,
  ADD CONSTRAINT ck_submission_has_proof CHECK (external_ref_id IS NOT NULL OR proof_file_id IS NOT NULL);
ALTER TABLE deposit_requests
  ADD COLUMN typed_ref TEXT,
  ADD COLUMN typed_ref_id BIGINT,
  ADD CONSTRAINT fk_deposit_typed_ref FOREIGN KEY (tenant_id, typed_ref_id) REFERENCES external_transaction_refs (tenant_id, id);

-- A player says "I paid" for a deposit that ended without the money. The betting site asks us to look again.
CREATE TABLE payment_searches (
  id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  tenant_id BIGINT NOT NULL REFERENCES tenants(id),
  reference TEXT NOT NULL UNIQUE CHECK (reference ~ '^PS-[0-9A-HJKMNP-TV-Z]{26}$'),
  integration_id BIGINT NOT NULL,
  deposit_id BIGINT NOT NULL,
  status TEXT NOT NULL DEFAULT 'OPEN' CHECK (status IN ('OPEN','AGENT_SAYS_NO','FOUND','NOT_FOUND')),
  bank_reference TEXT,
  note TEXT,
  file_ids JSONB NOT NULL DEFAULT '[]',
  agent_note TEXT,
  staff_note TEXT,
  manual_deposit_id BIGINT,
  closed_by BIGINT,
  created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
  closed_at TIMESTAMPTZ,
  UNIQUE (tenant_id, id),
  FOREIGN KEY (tenant_id, integration_id) REFERENCES tenant_provider_integrations (tenant_id, id),
  FOREIGN KEY (tenant_id, deposit_id) REFERENCES deposit_requests (tenant_id, id),
  FOREIGN KEY (tenant_id, manual_deposit_id) REFERENCES manual_deposits (tenant_id, id),
  CHECK ((status IN ('FOUND','NOT_FOUND')) = (closed_at IS NOT NULL)),
  CHECK ((status = 'FOUND') = (manual_deposit_id IS NOT NULL))
);
CREATE UNIQUE INDEX ux_payment_search_open ON payment_searches (deposit_id) WHERE closed_at IS NULL;
CREATE INDEX ix_payment_search_tenant ON payment_searches (tenant_id, id DESC);

GRANT SELECT, INSERT, UPDATE ON payment_searches TO app_rw;
GRANT SELECT ON payment_searches TO app_ro;
GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO app_rw;
