-- A date change is an in-place operation on a confirmed booking. Its original
-- commercial quote, payment, invoice and voucher redemption stay immutable.
ALTER TABLE booking_audit_events
  DROP CONSTRAINT booking_audit_events_event_type_check;

ALTER TABLE booking_audit_events
  ADD CONSTRAINT booking_audit_events_event_type_check CHECK (event_type IN (
    'payment_paid', 'payment_unpaid', 'mail_sent', 'mail_summary',
    'qr_generated', 'invoice_issued', 'rescheduled'
  ));

CREATE FUNCTION reschedule_confirmed_booking(
  p_booking_id bigint,
  p_expected_arrival date,
  p_expected_departure date,
  p_new_arrival date,
  p_reason text
) RETURNS void
LANGUAGE plpgsql AS $$
DECLARE
  v_booking booking_requests%ROWTYPE;
  v_now timestamptz;
  v_today date;
  v_nights integer;
  v_new_departure date;
  v_latest_night date;
BEGIN
  IF p_booking_id IS NULL OR p_booking_id < 1
    OR p_expected_arrival IS NULL OR p_expected_departure IS NULL
    OR p_new_arrival IS NULL OR NOT isfinite(p_new_arrival) OR p_reason IS NULL
    OR char_length(btrim(p_reason)) NOT BETWEEN 1 AND 300 THEN
    RAISE EXCEPTION 'Invalid rescheduling input' USING ERRCODE = 'P5101';
  END IF;

  SELECT * INTO v_booking FROM booking_requests WHERE id = p_booking_id FOR UPDATE;
  IF NOT FOUND OR v_booking.status <> 'confirmed' THEN
    RAISE EXCEPTION 'Booking is not confirmed' USING ERRCODE = 'P5102';
  END IF;

  IF EXISTS (
    SELECT 1 FROM payment_attempts WHERE booking_id = v_booking.id
      AND status IN ('refund_pending', 'refunded')
  ) THEN
    RAISE EXCEPTION 'Refunded booking cannot be rescheduled' USING ERRCODE = 'P5108';
  END IF;

  IF v_booking.arrival_date <> p_expected_arrival OR v_booking.departure_date <> p_expected_departure THEN
    RAISE EXCEPTION 'Booking dates changed in another request' USING ERRCODE = 'P5103';
  END IF;

  -- Same lock as the existing booking/blackout triggers. Check the deadline
  -- after obtaining locks, not at the start of a potentially delayed request.
  PERFORM pg_advisory_xact_lock(47810, 1);
  v_now := clock_timestamp();
  v_today := (v_now AT TIME ZONE 'Europe/Bratislava')::date;

  -- Midnight of the original arrival day; subtract 48 elapsed hours, even
  -- across a daylight-saving transition. Equality is still within the limit.
  IF v_now > (v_booking.arrival_date::timestamp AT TIME ZONE 'Europe/Bratislava') - interval '48 hours' THEN
    RAISE EXCEPTION 'Rescheduling deadline has passed' USING ERRCODE = 'P5104';
  END IF;

  v_nights := v_booking.departure_date - v_booking.arrival_date;
  IF v_nights NOT BETWEEN 1 AND 30 OR p_new_arrival <= v_today
    OR p_new_arrival = v_booking.arrival_date THEN
    RAISE EXCEPTION 'Invalid new arrival or stay length' USING ERRCODE = 'P5105';
  END IF;

  v_new_departure := p_new_arrival + v_nights;

  SELECT NULLIF(value, '')::date INTO v_latest_night
  FROM public_settings WHERE key = 'booking_latest_checkout_date';

  v_latest_night := COALESCE(v_latest_night,
    (date_trunc('month', v_today::timestamp) + interval '12 months' - interval '1 day')::date);

  IF v_new_departure > v_latest_night + 1 THEN
    RAISE EXCEPTION 'New dates exceed the booking horizon' USING ERRCODE = 'P5106';
  END IF;

  -- The original voucher is still redeemed by this booking. Apply the same
  -- arrival-date expiry rule as the public voucher redemption flow.
  IF EXISTS (
    SELECT 1 FROM gift_vouchers
    WHERE redeemed_booking_id = v_booking.id
      AND (status <> 'redeemed' OR expires_at < p_new_arrival)
  ) THEN
    RAISE EXCEPTION 'New arrival exceeds the voucher validity' USING ERRCODE = 'P5107';
  END IF;

  -- Existing exclusion constraints and blackout triggers reject occupied
  -- nights, including active and unresolved Comgate holds (SQLSTATE 23P01).
  -- Updating only dates avoids status/payment/mail triggers entirely.
  UPDATE booking_requests
  SET arrival_date = p_new_arrival,
    departure_date = v_new_departure,
    updated_at = clock_timestamp()
  WHERE id = v_booking.id;

  INSERT INTO booking_audit_events (booking_id, event_type, detail)
  VALUES (v_booking.id, 'rescheduled',
    to_char(v_booking.arrival_date, 'DD.MM.YYYY') || ' – '
    || to_char(v_booking.departure_date, 'DD.MM.YYYY') || ' → '
    || to_char(p_new_arrival, 'DD.MM.YYYY') || ' – '
    || to_char(v_new_departure, 'DD.MM.YYYY') || '; ' || btrim(p_reason));
END;
$$;
