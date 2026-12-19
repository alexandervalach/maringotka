-- Comgate / payment gateway foundation (Stage 1): booking state and constraints.

DO $$
BEGIN
  -- Fail closed instead of silently rewriting a recently customized schema.
  IF NOT EXISTS (
    SELECT 1 FROM pg_constraint WHERE conrelid = 'booking_requests'::regclass
      AND conname = 'booking_requests_no_active_overlap' AND contype = 'x'
  ) OR NOT EXISTS (
    SELECT 1 FROM pg_trigger WHERE tgrelid = 'booking_requests'::regclass
      AND tgname = 'booking_mail_enqueue' AND NOT tgisinternal
  ) OR NOT EXISTS (
    SELECT 1 FROM pg_trigger WHERE tgrelid = 'booking_requests'::regclass
      AND tgname = 'booking_requests_blocked_nights_guard' AND NOT tgisinternal
  ) OR NOT EXISTS (
    SELECT 1 FROM pg_trigger WHERE tgrelid = 'booking_blackouts'::regclass
      AND tgname = 'booking_blackouts_existing_requests_guard' AND NOT tgisinternal
  ) THEN
    RAISE EXCEPTION 'Unexpected booking schema; reconcile the migration with your current code first';
  END IF;
END;
$$;

-- PostgreSQL 17/18 cannot widen a column used by a column-specific trigger
-- (e.g. AFTER UPDATE OF status).  Preserve the EXACT installed trigger DDL,
-- including any changes made after the last source archive.  All statements
-- run inside MigrationRunner's single transaction: failure rolls back both
-- the type changes and the temporary trigger recreation.
--
-- Unlike hard-coded CREATE TRIGGER statements, pg_get_triggerdef() does not
-- revert a customized trigger definition to an older commit.  Preserve its
-- enablement mode too (ordinary / disabled / replica / always).
CREATE TEMP TABLE comgate_stage1_saved_booking_triggers ON COMMIT DROP AS
SELECT tgname, pg_get_triggerdef(oid, false) AS trigger_ddl, tgenabled
FROM pg_trigger
WHERE tgrelid = 'booking_requests'::regclass
  AND NOT tgisinternal;

DO $$
DECLARE
  tr record;
BEGIN
  -- Do not use CASCADE: an unexpected dependency must abort the migration.
  FOR tr IN
    SELECT tgname FROM comgate_stage1_saved_booking_triggers ORDER BY tgname
  LOOP
    EXECUTE format('DROP TRIGGER %I ON booking_requests', tr.tgname);
  END LOOP;
END;
$$;

ALTER TABLE booking_requests ALTER COLUMN status TYPE varchar(24);
ALTER TABLE booking_status_history ALTER COLUMN previous_status TYPE varchar(24);
ALTER TABLE booking_status_history ALTER COLUMN current_status TYPE varchar(24);

DO $$
DECLARE
  tr record;
  mode_sql text;
BEGIN
  FOR tr IN
    SELECT tgname, trigger_ddl, tgenabled
    FROM comgate_stage1_saved_booking_triggers
    ORDER BY tgname
  LOOP
    EXECUTE tr.trigger_ddl;
    mode_sql := CASE tr.tgenabled
      WHEN 'O' THEN NULL
      WHEN 'D' THEN 'DISABLE'
      WHEN 'R' THEN 'ENABLE REPLICA'
      WHEN 'A' THEN 'ENABLE ALWAYS'
      ELSE NULL
    END;
    IF tr.tgenabled NOT IN ('O', 'D', 'R', 'A') THEN
      RAISE EXCEPTION 'Unsupported enable mode for booking trigger %: %',
        tr.tgname, tr.tgenabled;
    END IF;
    IF mode_sql IS NOT NULL THEN
      EXECUTE format('ALTER TABLE booking_requests %s TRIGGER %I', mode_sql, tr.tgname);
    END IF;
  END LOOP;
END;
$$;

ALTER TABLE booking_requests DROP CONSTRAINT booking_requests_valid_status;
ALTER TABLE booking_requests ADD CONSTRAINT booking_requests_valid_status CHECK (
  status IN ('pending', 'confirmed', 'rejected', 'cancelled',
             'payment_pending', 'payment_review', 'payment_expired')
);
ALTER TABLE booking_status_history DROP CONSTRAINT booking_status_history_previous_status_check;
ALTER TABLE booking_status_history ADD CONSTRAINT booking_status_history_previous_status_check CHECK (
  previous_status IS NULL OR previous_status IN (
    'pending', 'confirmed', 'rejected', 'cancelled',
    'payment_pending', 'payment_review', 'payment_expired'
  )
);
ALTER TABLE booking_status_history DROP CONSTRAINT booking_status_history_current_status_check;
ALTER TABLE booking_status_history ADD CONSTRAINT booking_status_history_current_status_check CHECK (
  current_status IN ('pending', 'confirmed', 'rejected', 'cancelled',
                     'payment_pending', 'payment_review', 'payment_expired')
);

-- Keep PostgreSQL as the final arbiter of concurrent bookings. Static predicate:
-- NEVER use now()/expires_at inside the exclusion predicate; the reconciliation
-- worker transitions the booking to payment_expired only after provider verification.
ALTER TABLE booking_requests ADD CONSTRAINT booking_requests_comgate_active_overlap
  EXCLUDE USING gist (daterange(arrival_date, departure_date, '[)') WITH &&)
  WHERE (status IN ('pending', 'confirmed', 'payment_pending', 'payment_review'));

-- Supplement the existing blackout checks; DO NOT replace their functions or triggers.
-- The original checks continue protecting legacy pending/confirmed bookings.
CREATE FUNCTION comgate_check_new_booking_blackout() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.status IN ('payment_pending', 'payment_review') THEN
    PERFORM pg_advisory_xact_lock(47810, 1);
    IF EXISTS (
      SELECT 1 FROM booking_blackouts c
      WHERE c.start_date < NEW.departure_date AND c.end_date > NEW.arrival_date
    ) THEN
      RAISE EXCEPTION 'Payment hold overlaps administrator-blocked nights.' USING ERRCODE = '23P01';
    END IF;
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER comgate_booking_blackout_guard
BEFORE INSERT OR UPDATE OF status, arrival_date, departure_date
ON booking_requests
FOR EACH ROW EXECUTE FUNCTION comgate_check_new_booking_blackout();

CREATE FUNCTION comgate_check_new_holds_against_blackout() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  PERFORM pg_advisory_xact_lock(47810, 1);
  IF EXISTS (
    SELECT 1 FROM booking_requests b
    WHERE b.status IN ('payment_pending', 'payment_review')
      AND b.arrival_date < NEW.end_date
      AND b.departure_date > NEW.start_date
  ) THEN
    RAISE EXCEPTION 'Cannot close nights containing an active online payment hold.'
      USING ERRCODE = '23P01';
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER comgate_blackouts_against_payment_holds
BEFORE INSERT OR UPDATE OF start_date, end_date
ON booking_blackouts
FOR EACH ROW EXECUTE FUNCTION comgate_check_new_holds_against_blackout();

-- PostgreSQL runs same-kind triggers in lexical name order. The existing
-- booking_mail_enqueue runs before zz_comgate_booking_mail_adjust. We preserve
-- its function and all old behavior, removing only the premature 'received'
-- event that the legacy trigger would enqueue for a new payment hold.
CREATE FUNCTION comgate_adjust_booking_mail() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP = 'INSERT' THEN
    IF NEW.status IN ('payment_pending', 'payment_review') THEN
      DELETE FROM booking_mail_outbox
      WHERE booking_id = NEW.id AND event_type = 'received';
    END IF;
  ELSIF OLD.status IN ('payment_pending', 'payment_review') AND NEW.status = 'confirmed' THEN
    INSERT INTO booking_mail_outbox (booking_id, event_type, recipient_type)
    VALUES (NEW.id, 'confirmed', 'guest'), (NEW.id, 'confirmed', 'admin')
    ON CONFLICT (booking_id, event_type, recipient_type) DO NOTHING;
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER zz_comgate_booking_mail_adjust
AFTER INSERT OR UPDATE OF status ON booking_requests
FOR EACH ROW EXECUTE FUNCTION comgate_adjust_booking_mail();

-- These checks are DEFERRABLE because the booking, attempt, hold and manual-
-- compatibility payment ledger must be updated atomically inside one transaction.
CREATE FUNCTION comgate_booking_invariants() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
  v_booking_id bigint;
  v_booking_status varchar(24);
  v_hold_status varchar(16);
  v_attempt_status varchar(24);
  v_booking_total integer;
  v_attempt_amount integer;
  v_hold_expires timestamptz;
  v_attempt_expires timestamptz;
  v_has_hold boolean;
BEGIN
  IF TG_TABLE_NAME = 'booking_requests' THEN
    v_booking_id := NEW.id;
  ELSIF TG_TABLE_NAME = 'booking_payment_holds' THEN
    v_booking_id := NEW.booking_id;
  ELSE
    v_booking_id := NEW.booking_id;
  END IF;

  IF v_booking_id IS NULL THEN
    RETURN NEW;
  END IF;

  SELECT b.status, b.price_total_cents INTO v_booking_status, v_booking_total
  FROM booking_requests b WHERE b.id = v_booking_id;
  IF NOT FOUND THEN
    RETURN NEW;
  END IF;

  SELECT h.status, a.status, a.amount_cents, h.expires_at, a.expires_at
  INTO v_hold_status, v_attempt_status, v_attempt_amount, v_hold_expires, v_attempt_expires
  FROM booking_payment_holds h
  JOIN payment_attempts a ON a.id = h.payment_attempt_id AND a.booking_id = h.booking_id
  WHERE h.booking_id = v_booking_id;
  v_has_hold := FOUND;

  IF v_has_hold AND (
    v_booking_total IS NULL OR v_booking_total <> v_attempt_amount
    OR v_hold_expires IS DISTINCT FROM v_attempt_expires
  ) THEN
    RAISE EXCEPTION 'Online booking price and hold expiration must match the immutable payment attempt'
      USING ERRCODE = '23514';
  END IF;

  IF v_booking_status IN ('payment_pending', 'payment_review') THEN
    IF NOT v_has_hold OR v_hold_status NOT IN ('active', 'review')
       OR v_attempt_status NOT IN ('created', 'pending', 'review', 'paid') THEN
      RAISE EXCEPTION 'Blocking online booking requires an unresolved payment hold and attempt'
        USING ERRCODE = '23514';
    END IF;
    IF v_booking_status = 'payment_pending' AND v_attempt_status = 'paid' THEN
      RAISE EXCEPTION 'Already paid booking must be resolved, not remain payment_pending'
        USING ERRCODE = '23514';
    END IF;
  ELSIF v_booking_status = 'confirmed' THEN
    -- Historical manually confirmed bookings have no Comgate attempt and remain valid.
    IF EXISTS (SELECT 1 FROM payment_attempts a WHERE a.booking_id = v_booking_id) THEN
      IF NOT v_has_hold OR v_hold_status <> 'consumed' OR v_attempt_status NOT IN ('paid', 'refund_pending', 'refunded')
         OR NOT EXISTS (
           SELECT 1 FROM booking_payments bp
           WHERE bp.booking_id = v_booking_id AND bp.status = 'paid'
         ) THEN
        RAISE EXCEPTION 'Online booking confirmation requires a verified paid attempt and consumed hold'
          USING ERRCODE = '23514';
      END IF;
    END IF;
  ELSIF v_booking_status IN ('payment_expired', 'cancelled', 'rejected') THEN
    IF v_has_hold AND v_hold_status IN ('active', 'review') THEN
      RAISE EXCEPTION 'Closed booking cannot retain an unresolved payment hold'
        USING ERRCODE = '23514';
    END IF;
    IF EXISTS (
      SELECT 1 FROM payment_attempts a
      WHERE a.booking_id = v_booking_id
        AND a.status IN ('created', 'pending', 'review')
    ) THEN
      RAISE EXCEPTION 'Cannot release a booking while provider payment is unresolved'
        USING ERRCODE = '23514';
    END IF;
  END IF;

  RETURN NEW;
END;
$$;

CREATE CONSTRAINT TRIGGER comgate_booking_invariants_on_booking
AFTER INSERT OR UPDATE OF status ON booking_requests
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW EXECUTE FUNCTION comgate_booking_invariants();

CREATE CONSTRAINT TRIGGER comgate_booking_invariants_on_hold
AFTER INSERT OR UPDATE ON booking_payment_holds
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW EXECUTE FUNCTION comgate_booking_invariants();

CREATE CONSTRAINT TRIGGER comgate_booking_invariants_on_booking_payment
AFTER INSERT OR UPDATE OF status ON booking_payments
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW EXECUTE FUNCTION comgate_booking_invariants();

CREATE CONSTRAINT TRIGGER comgate_booking_invariants_on_attempt
AFTER INSERT OR UPDATE OF status ON payment_attempts
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW EXECUTE FUNCTION comgate_booking_invariants();

-- Protect booking price snapshots from alteration once a payment attempt exists.
-- Old manually managed bookings (without gateway attempts) remain unaffected.
CREATE FUNCTION comgate_booking_price_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF (OLD.price_total_cents IS DISTINCT FROM NEW.price_total_cents
      OR OLD.price_quote IS DISTINCT FROM NEW.price_quote)
     AND EXISTS (SELECT 1 FROM payment_attempts a WHERE a.booking_id = NEW.id) THEN
    RAISE EXCEPTION 'Online booking price snapshot cannot change after payment initialization'
      USING ERRCODE = '23514';
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER comgate_booking_price_immutable
BEFORE UPDATE OF price_total_cents, price_quote ON booking_requests
FOR EACH ROW EXECUTE FUNCTION comgate_booking_price_guard();

-- Voucher orders have their own finalization path; no redeemable voucher can be
-- issued via an online attempt with a mismatched amount or an unpaid attempt.
CREATE FUNCTION comgate_voucher_invariants() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
  v_order_id bigint;
  v_status varchar(16);
  v_total integer;
BEGIN
  IF TG_TABLE_NAME = 'gift_voucher_orders' THEN
    v_order_id := NEW.id;
  ELSE
    v_order_id := NEW.voucher_order_id;
  END IF;
  IF v_order_id IS NULL THEN
    RETURN NEW;
  END IF;

  SELECT status, price_cents INTO v_status, v_total
  FROM gift_voucher_orders WHERE id = v_order_id;

  IF EXISTS (
    SELECT 1 FROM payment_attempts a
    WHERE a.voucher_order_id = v_order_id AND a.amount_cents <> v_total
  ) THEN
    RAISE EXCEPTION 'Voucher order and payment attempt have different prices'
      USING ERRCODE = '23514';
  END IF;

  IF v_status = 'paid'
    AND EXISTS (SELECT 1 FROM payment_attempts a WHERE a.voucher_order_id = v_order_id)
    AND NOT EXISTS (
      SELECT 1 FROM payment_attempts a
      WHERE a.voucher_order_id = v_order_id
        AND a.status IN ('paid', 'refund_pending', 'refunded')
    ) THEN
    RAISE EXCEPTION 'Voucher order cannot be issued from an unverified payment attempt'
      USING ERRCODE = '23514';
  END IF;
  RETURN NEW;
END;
$$;

CREATE CONSTRAINT TRIGGER comgate_voucher_invariants_on_order
AFTER INSERT OR UPDATE OF status, price_cents ON gift_voucher_orders
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW EXECUTE FUNCTION comgate_voucher_invariants();

CREATE CONSTRAINT TRIGGER comgate_voucher_invariants_on_attempt
AFTER INSERT OR UPDATE OF status ON payment_attempts
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW EXECUTE FUNCTION comgate_voucher_invariants();

CREATE FUNCTION comgate_voucher_price_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF OLD.price_cents IS DISTINCT FROM NEW.price_cents
     AND EXISTS (SELECT 1 FROM payment_attempts a WHERE a.voucher_order_id = NEW.id) THEN
    RAISE EXCEPTION 'Voucher price cannot change after gateway payment initialization'
      USING ERRCODE = '23514';
  END IF;
  RETURN NEW;
END;
$$;
CREATE TRIGGER comgate_voucher_price_immutable
BEFORE UPDATE OF price_cents ON gift_voucher_orders
FOR EACH ROW EXECUTE FUNCTION comgate_voucher_price_guard();

COMMENT ON CONSTRAINT booking_requests_comgate_active_overlap ON booking_requests IS
  'Protects confirmed/legacy pending plus payment holds and review; expiry is an explicit verified state change.';
