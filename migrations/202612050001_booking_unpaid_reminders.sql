-- One administrator reminder per confirmed, unpaid booking.
-- The worker records the send only after SMTP accepts the message.
-- Cancellation and payment changes continue to use existing admin forms.
CREATE TABLE booking_unpaid_reminders (
  booking_id bigint PRIMARY KEY REFERENCES booking_requests(id) ON DELETE RESTRICT,
  sent_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP
);

COMMENT ON TABLE booking_unpaid_reminders IS
  'Administrator notified once about an unpaid booking due within two calendar days of arrival (Europe/Bratislava).';
