-- Persistent, per-device admin sessions; tokens themselves are never stored.
CREATE TABLE admin_remember_tokens (
  selector char(24) PRIMARY KEY,
  validator_hash char(64) NOT NULL,
  previous_validator_hash char(64),
  previous_valid_until timestamptz,
  created_at timestamptz NOT NULL DEFAULT now(),
  rotated_at timestamptz NOT NULL DEFAULT now(),
  expires_at timestamptz NOT NULL,
  CONSTRAINT admin_remember_selector_hex CHECK (selector ~ '^[0-9a-f]{24}$')
);
CREATE INDEX admin_remember_tokens_expires_idx ON admin_remember_tokens (expires_at);
