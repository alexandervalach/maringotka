-- Per-IP quotas using keyed (not reversible) hashes. No stored raw IP addresses.
CREATE TABLE public_request_limits (
  scope VARCHAR(48) NOT NULL,
  client_hash CHAR(64) NOT NULL,
  bucket BIGINT NOT NULL,
  attempts INTEGER NOT NULL CHECK (attempts > 0),
  PRIMARY KEY (scope, client_hash, bucket)
);
