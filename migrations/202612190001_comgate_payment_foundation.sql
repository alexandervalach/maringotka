-- Comgate / payment gateway foundation (Stage 1).

CREATE TABLE payment_attempts (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  booking_id bigint REFERENCES booking_requests(id) ON DELETE RESTRICT,
  voucher_order_id bigint REFERENCES gift_voucher_orders(id) ON DELETE RESTRICT,
  merchant_reference varchar(48) NOT NULL UNIQUE,
  idempotency_key char(64) NOT NULL UNIQUE,
  provider varchar(24) NOT NULL DEFAULT 'comgate',
  provider_trans_id varchar(64),
  amount_cents integer NOT NULL,
  currency char(3) NOT NULL DEFAULT 'EUR',
  is_test boolean NOT NULL,
  status varchar(24) NOT NULL DEFAULT 'created',
  expires_at timestamptz NOT NULL,
  paid_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now(),
  updated_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT payment_attempts_one_order CHECK (
    (booking_id IS NOT NULL AND voucher_order_id IS NULL)
    OR (booking_id IS NULL AND voucher_order_id IS NOT NULL)
  ),
  CONSTRAINT payment_attempts_reference_format CHECK (
    merchant_reference ~ '^[A-Za-z0-9._-]{1,48}$'
  ),
  CONSTRAINT payment_attempts_idempotency_format CHECK (
    idempotency_key ~ '^[0-9a-f]{64}$'
  ),
  CONSTRAINT payment_attempts_provider_check CHECK (provider = 'comgate'),
  CONSTRAINT payment_attempts_amount_check CHECK (amount_cents BETWEEN 10 AND 4000000),
  CONSTRAINT payment_attempts_currency_check CHECK (currency = 'EUR'),
  CONSTRAINT payment_attempts_expiration_check CHECK (expires_at > created_at),
  CONSTRAINT payment_attempts_status_check CHECK (
    status IN ('created', 'pending', 'review', 'paid', 'failed', 'cancelled',
               'expired', 'refund_pending', 'refunded')
  ),
  CONSTRAINT payment_attempts_paid_at_check CHECK (
    (paid_at IS NULL AND status IN ('created', 'pending', 'review', 'failed', 'cancelled', 'expired'))
    OR (paid_at IS NOT NULL AND status IN ('paid', 'refund_pending', 'refunded'))
  ),
  CONSTRAINT payment_attempts_id_booking_unique UNIQUE (id, booking_id)
);

CREATE UNIQUE INDEX payment_attempts_provider_trans_unique
  ON payment_attempts (provider, provider_trans_id) WHERE provider_trans_id IS NOT NULL;

-- Multiple failed attempts are allowed, but never two simultaneously unresolved or
-- paid attempts for the same booking/order. Re-attempts require a verified terminal state.
CREATE UNIQUE INDEX payment_attempts_booking_active_unique
  ON payment_attempts (booking_id)
  WHERE booking_id IS NOT NULL AND status IN (
    'created', 'pending', 'review', 'paid', 'refund_pending', 'refunded'
  );
CREATE UNIQUE INDEX payment_attempts_voucher_active_unique
  ON payment_attempts (voucher_order_id)
  WHERE voucher_order_id IS NOT NULL AND status IN (
    'created', 'pending', 'review', 'paid', 'refund_pending', 'refunded'
  );

CREATE INDEX payment_attempts_status_expiry_idx
  ON payment_attempts (expires_at, id)
  WHERE status IN ('created', 'pending', 'review');

-- A hold is always linked to the attempt for the SAME booking, enforced by
-- the composite foreign key. Expiry never releases a booking by itself.
CREATE TABLE booking_payment_holds (
  booking_id bigint PRIMARY KEY REFERENCES booking_requests(id) ON DELETE RESTRICT,
  payment_attempt_id bigint NOT NULL UNIQUE,
  status varchar(16) NOT NULL DEFAULT 'active',
  expires_at timestamptz NOT NULL,
  resolved_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT booking_payment_holds_attempt_fk
    FOREIGN KEY (payment_attempt_id, booking_id)
    REFERENCES payment_attempts (id, booking_id) ON DELETE RESTRICT,
  CONSTRAINT booking_payment_holds_status_check
    CHECK (status IN ('active', 'review', 'consumed', 'released')),
  CONSTRAINT booking_payment_holds_expiration_check CHECK (expires_at > created_at),
  CONSTRAINT booking_payment_holds_resolution_check CHECK (
    (status IN ('active', 'review') AND resolved_at IS NULL)
    OR (status IN ('consumed', 'released') AND resolved_at IS NOT NULL)
  )
);
CREATE INDEX booking_payment_holds_due_idx
  ON booking_payment_holds (expires_at, booking_id)
  WHERE status IN ('active', 'review');

-- Comgate push notifications do not necessarily supply a globally unique event id.
-- This is an append-only observation log, NOT proof of payment. Application-level
-- idempotence is based on locked attempts, verified provider status and state changes.
CREATE TABLE payment_observations (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  payment_attempt_id bigint NOT NULL REFERENCES payment_attempts(id) ON DELETE RESTRICT,
  observed_status varchar(24) NOT NULL CHECK (
    observed_status IN ('PENDING', 'PAID', 'CANCELLED', 'AUTHORIZED', 'UNKNOWN')
  ),
  source varchar(16) NOT NULL CHECK (source IN ('webhook', 'reconcile', 'admin')),
  verified_from_api boolean NOT NULL DEFAULT false,
  observed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  -- No raw webhook body, card number, customer PII or authentication tokens.
  CONSTRAINT payment_observations_paid_verified CHECK (
    observed_status <> 'PAID' OR verified_from_api
  )
);
CREATE INDEX payment_observations_attempt_idx
  ON payment_observations (payment_attempt_id, id DESC);

-- Every payment attempt must begin unpaid. A "paid" record can only be reached
-- through an explicit transition performed after independent provider verification.
CREATE FUNCTION payment_attempt_create_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.status <> 'created' OR NEW.paid_at IS NOT NULL OR NEW.provider_trans_id IS NOT NULL THEN
    RAISE EXCEPTION 'Payment attempts must be created in an unverified state'
      USING ERRCODE = '23514';
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER payment_attempt_insert_guard
BEFORE INSERT ON payment_attempts
FOR EACH ROW EXECUTE FUNCTION payment_attempt_create_guard();

-- Restrict corrections to one authenticated provider payment. A terminal paid
-- status cannot be silently reverted to unpaid, and money/target cannot change.
CREATE FUNCTION payment_attempt_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF ROW(
    NEW.booking_id, NEW.voucher_order_id, NEW.merchant_reference,
    NEW.idempotency_key, NEW.provider, NEW.amount_cents, NEW.currency,
    NEW.is_test, NEW.expires_at, NEW.created_at
  ) IS DISTINCT FROM ROW(
    OLD.booking_id, OLD.voucher_order_id, OLD.merchant_reference,
    OLD.idempotency_key, OLD.provider, OLD.amount_cents, OLD.currency,
    OLD.is_test, OLD.expires_at, OLD.created_at
  ) THEN
    RAISE EXCEPTION 'Immutable payment attempt fields cannot be changed'
      USING ERRCODE = '23514';
  END IF;

  IF OLD.provider_trans_id IS NOT NULL
     AND NEW.provider_trans_id IS DISTINCT FROM OLD.provider_trans_id THEN
    RAISE EXCEPTION 'Provider transaction ID is immutable once assigned'
      USING ERRCODE = '23514';
  END IF;
  IF OLD.paid_at IS NOT NULL AND NEW.paid_at IS DISTINCT FROM OLD.paid_at THEN
    RAISE EXCEPTION 'Payment timestamp cannot be changed'
      USING ERRCODE = '23514';
  END IF;

  IF OLD.status IS DISTINCT FROM NEW.status AND NOT (
    (OLD.status = 'created' AND NEW.status IN ('pending', 'review', 'failed', 'cancelled', 'expired')) OR
    (OLD.status = 'pending' AND NEW.status IN ('review', 'paid', 'failed', 'cancelled', 'expired')) OR
    (OLD.status = 'review' AND NEW.status IN ('pending', 'paid', 'failed', 'cancelled', 'expired')) OR
    (OLD.status = 'paid' AND NEW.status = 'refund_pending') OR
    (OLD.status = 'refund_pending' AND NEW.status IN ('paid', 'refunded'))
  ) THEN
    RAISE EXCEPTION 'Invalid payment attempt transition: % -> %', OLD.status, NEW.status
      USING ERRCODE = '23514';
  END IF;

  IF NEW.status IN ('pending', 'paid', 'refund_pending', 'refunded')
     AND NEW.provider_trans_id IS NULL THEN
    RAISE EXCEPTION 'Provider transaction ID is required for this state'
      USING ERRCODE = '23514';
  END IF;

  NEW.updated_at := clock_timestamp();
  RETURN NEW;
END;
$$;

CREATE TRIGGER payment_attempt_state_guard
BEFORE UPDATE ON payment_attempts
FOR EACH ROW EXECUTE FUNCTION payment_attempt_guard();

COMMENT ON TABLE payment_attempts IS
  'Stage 1 only: inert Comgate payment ledger. No API calls or payment acceptance until later stages.';
COMMENT ON TABLE payment_observations IS
  'Provider status observations; PAID must be verified via authenticated Comgate status API.';
