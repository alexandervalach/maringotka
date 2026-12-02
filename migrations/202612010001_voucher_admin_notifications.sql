-- Separate admin voucher notifications from guest delivery and retries.
-- Existing rows remain guest messages. Do not backfill to avoid sending old notices.
ALTER TABLE gift_voucher_mail_outbox
  ADD COLUMN recipient_type varchar(8) NOT NULL DEFAULT 'guest'
  CHECK (recipient_type IN ('guest', 'admin'));

ALTER TABLE gift_voucher_mail_outbox
  DROP CONSTRAINT gift_voucher_mail_outbox_order_id_event_type_key;

ALTER TABLE gift_voucher_mail_outbox
  ADD CONSTRAINT gift_voucher_mail_recipient_unique
  UNIQUE (order_id, event_type, recipient_type);
