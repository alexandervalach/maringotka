-- Identify automatic Comgate payments in the existing booking audit trail.
CREATE OR REPLACE FUNCTION record_booking_payment_event() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP = 'INSERT' OR OLD.status IS DISTINCT FROM NEW.status THEN
    INSERT INTO booking_audit_events (booking_id, event_type, detail)
    VALUES (
      NEW.booking_id,
      CASE WHEN NEW.status = 'paid' THEN 'payment_paid' ELSE 'payment_unpaid' END,
      CASE WHEN NEW.status = 'paid' AND EXISTS (
        SELECT 1 FROM payment_attempts WHERE booking_id = NEW.booking_id AND status = 'paid'
      ) THEN 'Úhrada overená prostredníctvom Comgate'
      ELSE 'Stav úhrady zmenil administrátor' END
    );
  END IF;
  RETURN NEW;
END;
$$;
