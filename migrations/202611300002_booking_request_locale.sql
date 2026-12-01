-- Keep previously created reservations in Slovak; store new guests' preferred language.
ALTER TABLE booking_requests
  ADD COLUMN IF NOT EXISTS locale varchar(5) NOT NULL DEFAULT 'sk';

DO $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'booking_requests_locale_allowed') THEN
    ALTER TABLE booking_requests ADD CONSTRAINT booking_requests_locale_allowed
      CHECK (locale IN ('sk', 'en'));
  END IF;
END $$;
