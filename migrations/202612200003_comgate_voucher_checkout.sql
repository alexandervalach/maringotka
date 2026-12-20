-- An online order's commercial snapshot and fulfillment must stay consistent.
CREATE FUNCTION comgate_voucher_order_snapshot_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
  IF EXISTS (SELECT 1 FROM payment_attempts WHERE voucher_order_id = OLD.id) THEN
    IF ROW(OLD.campaign_id, OLD.reference, OLD.customer_name, OLD.customer_email, OLD.locale, OLD.document, OLD.price_cents)
      IS DISTINCT FROM
      ROW(NEW.campaign_id, NEW.reference, NEW.customer_name, NEW.customer_email, NEW.locale, NEW.document, NEW.price_cents) THEN
      RAISE EXCEPTION 'Online voucher order snapshot is immutable' USING ERRCODE = '23514';
    END IF;
    IF OLD.voucher_id IS NOT NULL AND NEW.voucher_id IS DISTINCT FROM OLD.voucher_id THEN
      RAISE EXCEPTION 'Issued online voucher cannot be replaced' USING ERRCODE = '23514';
    END IF;
    IF OLD.paid_at IS NOT NULL AND NEW.paid_at IS DISTINCT FROM OLD.paid_at THEN
      RAISE EXCEPTION 'Online voucher payment timestamp is immutable' USING ERRCODE = '23514';
    END IF;
  END IF;
  RETURN NEW;
END;
$$;

CREATE TRIGGER comgate_voucher_order_snapshot_immutable
BEFORE UPDATE ON gift_voucher_orders
FOR EACH ROW EXECUTE FUNCTION comgate_voucher_order_snapshot_guard();

CREATE FUNCTION comgate_voucher_fulfillment_invariants() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
  v_order_id bigint;
  v_order gift_voucher_orders%ROWTYPE;
BEGIN
  IF TG_TABLE_NAME = 'gift_voucher_orders' THEN
    v_order_id := NEW.id;
  ELSE
    v_order_id := NEW.voucher_order_id;
  END IF;

  IF v_order_id IS NULL THEN
    RETURN NEW;
  END IF;

  SELECT * INTO v_order FROM gift_voucher_orders WHERE id = v_order_id;

  IF NOT EXISTS (SELECT 1 FROM payment_attempts WHERE voucher_order_id = v_order_id) THEN
    RETURN NEW;
  END IF;

  IF v_order.status = 'paid' OR EXISTS (
    SELECT 1 FROM payment_attempts WHERE voucher_order_id = v_order_id AND status = 'paid'
  ) THEN
    IF v_order.status <> 'paid' OR v_order.voucher_id IS NULL OR v_order.paid_at IS NULL
      OR NOT EXISTS (
        SELECT 1 FROM payment_attempts a
        JOIN payment_observations o ON o.payment_attempt_id = a.id
        WHERE a.voucher_order_id = v_order_id AND a.status IN ('paid', 'refund_pending', 'refunded')
          AND a.amount_cents = v_order.price_cents
          AND o.observed_status = 'PAID' AND o.verified_from_api = true
      ) OR NOT EXISTS (
        SELECT 1 FROM gift_vouchers v WHERE v.id = v_order.voucher_id AND v.campaign_id = v_order.campaign_id
      ) THEN
      RAISE EXCEPTION 'Online voucher requires verified payment and an issued voucher' USING ERRCODE = '23514';
    END IF;
  ELSE
    IF v_order.voucher_id IS NOT NULL OR v_order.paid_at IS NOT NULL THEN
      RAISE EXCEPTION 'Unpaid online order cannot have an issued voucher' USING ERRCODE = '23514';
    END IF;
  END IF;

  IF v_order.status = 'cancelled' AND EXISTS (
    SELECT 1 FROM payment_attempts WHERE voucher_order_id = v_order_id AND status IN ('created', 'pending', 'review')
  ) THEN
    RAISE EXCEPTION 'Cannot close an unresolved online voucher payment' USING ERRCODE = '23514';
  END IF;

  RETURN NEW;
END;
$$;

CREATE CONSTRAINT TRIGGER comgate_voucher_fulfillment_order
AFTER INSERT OR UPDATE OF status, voucher_id, paid_at ON gift_voucher_orders
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW EXECUTE FUNCTION comgate_voucher_fulfillment_invariants();

CREATE CONSTRAINT TRIGGER comgate_voucher_fulfillment_attempt
AFTER INSERT OR UPDATE OF status ON payment_attempts
DEFERRABLE INITIALLY DEFERRED
FOR EACH ROW EXECUTE FUNCTION comgate_voucher_fulfillment_invariants();
