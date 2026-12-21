-- A separate revision-aware guest outbox preserves existing transactional mail.
ALTER TABLE booking_requests ADD COLUMN stay_mail_revision bigint NOT NULL DEFAULT 0
  CHECK (stay_mail_revision >= 0);

CREATE TABLE booking_stay_mail_outbox (
  id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
  booking_id bigint NOT NULL REFERENCES booking_requests(id) ON DELETE CASCADE,
  stay_revision bigint NOT NULL CHECK (stay_revision >= 0),
  event_type varchar(16) NOT NULL CHECK (event_type IN ('rescheduled', 'arrival')),
  arrival_date date NOT NULL,
  departure_date date NOT NULL,
  old_arrival_date date,
  old_departure_date date,
  created_at timestamptz NOT NULL DEFAULT now(),
  next_attempt_at timestamptz NOT NULL DEFAULT now(),
  attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
  sent_at timestamptz,
  skipped_at timestamptz,
  UNIQUE (booking_id, stay_revision, event_type),
  CHECK (departure_date > arrival_date),
  CHECK ((event_type = 'rescheduled' AND old_arrival_date IS NOT NULL AND old_departure_date IS NOT NULL
    AND old_departure_date > old_arrival_date)
    OR (event_type = 'arrival' AND old_arrival_date IS NULL AND old_departure_date IS NULL)),
  CHECK (sent_at IS NULL OR skipped_at IS NULL)
);

CREATE INDEX booking_stay_mail_due ON booking_stay_mail_outbox (next_attempt_at, id)
  WHERE sent_at IS NULL AND skipped_at IS NULL;

ALTER TABLE booking_audit_events DROP CONSTRAINT booking_audit_events_event_type_check;
ALTER TABLE booking_audit_events ADD CONSTRAINT booking_audit_events_event_type_check
  CHECK (event_type IN ('payment_paid', 'payment_unpaid', 'mail_sent', 'mail_summary',
    'qr_generated', 'invoice_issued', 'rescheduled', 'mail_skipped'));

CREATE FUNCTION booking_stay_mail_revision_update() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  NEW.stay_mail_revision := OLD.stay_mail_revision + 1;
  RETURN NEW;
END;
$$;

CREATE TRIGGER booking_stay_mail_revision_update
BEFORE UPDATE OF arrival_date, departure_date ON booking_requests
FOR EACH ROW WHEN (OLD.arrival_date IS DISTINCT FROM NEW.arrival_date
  OR OLD.departure_date IS DISTINCT FROM NEW.departure_date)
EXECUTE FUNCTION booking_stay_mail_revision_update();

CREATE FUNCTION booking_rescheduled_mail_enqueue() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  INSERT INTO booking_stay_mail_outbox
    (booking_id, stay_revision, event_type, arrival_date, departure_date, old_arrival_date, old_departure_date)
  VALUES (NEW.id, NEW.stay_mail_revision, 'rescheduled', NEW.arrival_date, NEW.departure_date,
    OLD.arrival_date, OLD.departure_date);
  RETURN NEW;
END;
$$;

CREATE TRIGGER booking_rescheduled_mail_enqueue
AFTER UPDATE OF arrival_date, departure_date ON booking_requests
FOR EACH ROW WHEN (OLD.status = 'confirmed' AND NEW.status = 'confirmed'
  AND (OLD.arrival_date IS DISTINCT FROM NEW.arrival_date OR OLD.departure_date IS DISTINCT FROM NEW.departure_date))
EXECUTE FUNCTION booking_rescheduled_mail_enqueue();

-- One shared eligibility rule for enqueue and delivery. A paid ledger alone
-- cannot unlock access for a booking with an unresolved/refunded gateway attempt.
CREATE FUNCTION booking_arrival_mail_due(p_booking_id bigint, p_now timestamptz, p_check_in time)
RETURNS boolean LANGUAGE sql STABLE AS $$
  SELECT EXISTS (
    SELECT 1 FROM booking_requests b
    JOIN booking_payments p ON p.booking_id = b.id AND p.status = 'paid'
    WHERE b.id = p_booking_id AND b.status = 'confirmed'
      AND b.arrival_date >= (p_now AT TIME ZONE 'Europe/Bratislava')::date
      AND p_now >= ((b.arrival_date + p_check_in) AT TIME ZONE 'Europe/Bratislava') - interval '72 hours'
      AND NOT EXISTS (SELECT 1 FROM payment_attempts a WHERE a.booking_id = b.id
        AND a.status IN ('refund_pending', 'refunded'))
      AND (NOT EXISTS (SELECT 1 FROM payment_attempts a WHERE a.booking_id = b.id)
        OR EXISTS (SELECT 1 FROM payment_attempts a WHERE a.booking_id = b.id AND a.status = 'paid'))
  );
$$;
