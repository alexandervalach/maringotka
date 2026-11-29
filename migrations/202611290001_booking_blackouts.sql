-- Admin-defined unavailable *nights* for a single accommodation.
-- Half-open intervals: Dec 24-26 are stored as [Dec 24, Dec 27).
-- The same transaction-scoped advisory lock protects booking and blackout writes.

CREATE TABLE booking_blackouts (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  start_date date NOT NULL,
  end_date date NOT NULL,
  reason varchar(160) NOT NULL DEFAULT '',
  created_at timestamptz NOT NULL DEFAULT now(),
  CONSTRAINT booking_blackouts_valid_range CHECK (start_date < end_date),
  CONSTRAINT booking_blackouts_nonoverlap EXCLUDE USING gist (
    daterange(start_date, end_date, '[)') WITH &&
  )
);

CREATE OR REPLACE FUNCTION booking_check_blackout() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF NEW.status IN ('pending', 'confirmed') THEN
    -- Serializes date-changing booking and blackout writes even in concurrent sessions.
    PERFORM pg_advisory_xact_lock(47810, 1);
    IF EXISTS (
      SELECT 1 FROM booking_blackouts c
      WHERE c.start_date < NEW.departure_date
        AND c.end_date > NEW.arrival_date
    ) THEN
      RAISE EXCEPTION 'Booking overlaps administrator-blocked nights.' USING ERRCODE = '23P01';
    END IF;
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER booking_requests_blocked_nights_guard
BEFORE INSERT OR UPDATE OF status, arrival_date, departure_date
ON booking_requests
FOR EACH ROW EXECUTE FUNCTION booking_check_blackout();

CREATE OR REPLACE FUNCTION booking_check_blackout_against_requests() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  PERFORM pg_advisory_xact_lock(47810, 1);
  IF EXISTS (
    SELECT 1 FROM booking_requests b
    WHERE b.status IN ('pending', 'confirmed')
      AND b.arrival_date < NEW.end_date
      AND b.departure_date > NEW.start_date
  ) THEN
    RAISE EXCEPTION 'Cannot close nights containing pending or confirmed reservations.'
      USING ERRCODE = '23P01';
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER booking_blackouts_existing_requests_guard
BEFORE INSERT OR UPDATE OF start_date, end_date
ON booking_blackouts
FOR EACH ROW EXECUTE FUNCTION booking_check_blackout_against_requests();
