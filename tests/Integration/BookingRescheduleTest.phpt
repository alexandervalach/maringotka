<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Infrastructure\Database\ConnectionFactory;
use Tester\Assert;
use Tester\Environment;

if (getenv('BOOKING_RESCHEDULE_DB_TEST') !== '1') {
  Environment::skip('Set BOOKING_RESCHEDULE_DB_TEST=1 on an isolated migrated test database.');
}

/** @param list<mixed> $values */
function moveTestValue(PDO $pdo, string $sql, array $values = []): mixed
{
  $statement = $pdo->prepare($sql);
  assert($statement instanceof PDOStatement);
  $statement->execute($values);
  return $statement->fetchColumn();
}

function moveTestBooking(PDO $pdo, string $arrival, string $departure, string $status = 'confirmed', int $price = 10000): int
{
  $quote = json_encode([
    'arrival' => $arrival,
    'departure' => $departure,
    'nights' => 2,
    'items' => [
      ['code' => 'first_night', 'quantity' => 1, 'unit_price_cents' => intdiv($price, 2),
        'total_cents' => intdiv($price, 2), 'unit' => 'night'],
      ['code' => 'additional_night', 'quantity' => 1, 'unit_price_cents' => $price - intdiv($price, 2),
        'total_cents' => $price - intdiv($price, 2), 'unit' => 'night'],
    ],
    'accommodation_cents' => $price,
    'extras_cents' => 0,
    'total_cents' => $price,
  ], JSON_THROW_ON_ERROR);
  return (int) moveTestValue($pdo,
    "INSERT INTO booking_requests (arrival_date, departure_date, status, guest_name, guest_email,
      cancellation_token_hash, price_quote, price_total_cents)
    VALUES (?, ?, ?, 'Test Guest', 'test@example.invalid', ?, CAST(? AS jsonb), ?) RETURNING id",
    [$arrival, $departure, $status, hash('sha256', random_bytes(32)), $quote, $price],
  );
}

function moveBooking(PDO $pdo, int $id, string $oldStart, string $oldEnd, string $newStart): void
{
  moveTestValue($pdo, 'SELECT reschedule_confirmed_booking(?, CAST(? AS date), CAST(? AS date), CAST(? AS date), ?)',
    [$id, $oldStart, $oldEnd, $newStart, 'Test telefonickej dohody']);
}

function expectMoveFailure(PDO $pdo, int $id, string $oldStart, string $oldEnd, string $newStart, string $state): void
{
  $pdo->exec('SAVEPOINT expected_move_failure');
  try {
    moveBooking($pdo, $id, $oldStart, $oldEnd, $newStart);
    Assert::fail('Expected SQLSTATE ' . $state);
  } catch (PDOException $error) {
    Assert::same($state, (string) $error->getCode());
  } finally {
    $pdo->exec('ROLLBACK TO SAVEPOINT expected_move_failure');
    $pdo->exec('RELEASE SAVEPOINT expected_move_failure');
  }
}

$pdo = (new ConnectionFactory())->create();
$pdo->beginTransaction();

try {
  // All fixtures are isolated and rolled back. The temporary horizon allows
  // dates well away from real operations; nothing calls Comgate or sends mail.
  $pdo->exec("INSERT INTO public_settings (key, value) VALUES ('booking_latest_checkout_date', '2999-12-31')
    ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value");

  $id = moveTestBooking($pdo, '2999-06-01', '2999-06-03', 'payment_pending');
  $attempt = (int) moveTestValue($pdo, "INSERT INTO payment_attempts
    (booking_id, merchant_reference, idempotency_key, amount_cents, is_test, expires_at)
    VALUES (?, ?, ?, 10000, true, now() + interval '30 minutes') RETURNING id",
    [$id, bin2hex(random_bytes(16)), bin2hex(random_bytes(32))]);
  $pdo->prepare("INSERT INTO booking_payment_holds (booking_id, payment_attempt_id, expires_at)
    SELECT booking_id, id, expires_at FROM payment_attempts WHERE id = ?")->execute([$attempt]);
  $pdo->prepare("UPDATE payment_attempts SET status = 'pending', provider_trans_id = ? WHERE id = ?")
    ->execute(['TEST-' . $attempt, $attempt]);
  $pdo->prepare("UPDATE payment_attempts SET status = 'paid', paid_at = now() WHERE id = ?")->execute([$attempt]);
  $pdo->prepare("INSERT INTO booking_payments (booking_id, status, paid_at) VALUES (?, 'paid', now())")->execute([$id]);
  $pdo->prepare("UPDATE booking_payment_holds SET status = 'consumed', resolved_at = now() WHERE booking_id = ?")->execute([$id]);
  $pdo->prepare("UPDATE booking_requests SET status = 'confirmed' WHERE id = ?")->execute([$id]);
  $pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');
  $pdo->exec('SET CONSTRAINTS ALL DEFERRED');

  $quote = moveTestValue($pdo, 'SELECT price_quote::text FROM booking_requests WHERE id = ?', [$id]);
  $payment = moveTestValue($pdo, 'SELECT to_jsonb(p)::text FROM booking_payments p WHERE booking_id = ?', [$id]);
  $gateway = moveTestValue($pdo, 'SELECT to_jsonb(a)::text FROM payment_attempts a WHERE id = ?', [$attempt]);
  $hold = moveTestValue($pdo, 'SELECT to_jsonb(h)::text FROM booking_payment_holds h WHERE booking_id = ?', [$id]);
  $mails = moveTestValue($pdo, 'SELECT count(*) FROM booking_mail_outbox WHERE booking_id = ?', [$id]);

  $pdo->prepare("INSERT INTO booking_invoices (booking_id, invoice_number, document)
    VALUES (?, ?, CAST('{}' AS jsonb))")->execute([$id, 'TEST-' . $id]);
  $invoice = moveTestValue($pdo, 'SELECT to_jsonb(i)::text FROM booking_invoices i WHERE booking_id = ?', [$id]);

  $other = moveTestBooking($pdo, '2999-06-10', '2999-06-12', 'pending');
  $pdo->exec("INSERT INTO booking_blackouts (start_date, end_date) VALUES ('2999-06-15', '2999-06-17')");

  $held = moveTestBooking($pdo, '2999-06-20', '2999-06-22', 'payment_pending');
  $heldAttempt = (int) moveTestValue($pdo, "INSERT INTO payment_attempts
    (booking_id, merchant_reference, idempotency_key, amount_cents, is_test, expires_at)
    VALUES (?, ?, ?, 10000, true, now() + interval '30 minutes') RETURNING id",
    [$held, bin2hex(random_bytes(16)), bin2hex(random_bytes(32))]);
  $pdo->prepare("INSERT INTO booking_payment_holds (booking_id, payment_attempt_id, expires_at)
    SELECT booking_id, id, expires_at FROM payment_attempts WHERE id = ?")->execute([$heldAttempt]);

  expectMoveFailure($pdo, $id, '2999-06-01', '2999-06-03', '2999-06-10', '23P01');
  expectMoveFailure($pdo, $id, '2999-06-01', '2999-06-03', '2999-06-15', '23P01');
  expectMoveFailure($pdo, $id, '2999-06-01', '2999-06-03', '2999-06-20', '23P01');
  expectMoveFailure($pdo, $held, '2999-06-20', '2999-06-22', '2999-06-24', 'P5102');
  expectMoveFailure($pdo, $id, '2999-06-01', '2999-06-03', '2999-12-31', 'P5106');
  expectMoveFailure($pdo, $id, '2999-06-01', '2999-06-03', '2000-01-01', 'P5105');
  expectMoveFailure($pdo, $id, '2999-06-01', '2999-06-03', '2999-06-01', 'P5105');
  expectMoveFailure($pdo, $other, '2999-06-10', '2999-06-12', '2999-06-20', 'P5102');
  Assert::same('2999-06-01', moveTestValue($pdo, 'SELECT arrival_date::text FROM booking_requests WHERE id = ?', [$id]));
  Assert::same(0, (int) moveTestValue($pdo, "SELECT count(*) FROM booking_audit_events WHERE booking_id = ? AND event_type = 'rescheduled'", [$id]));

  // The target may overlap the booking's own original nights.
  moveBooking($pdo, $id, '2999-06-01', '2999-06-03', '2999-06-02');
  Assert::same('2999-06-02', moveTestValue($pdo, 'SELECT arrival_date::text FROM booking_requests WHERE id = ?', [$id]));
  Assert::same('2999-06-04', moveTestValue($pdo, 'SELECT departure_date::text FROM booking_requests WHERE id = ?', [$id]));
  Assert::same('confirmed', moveTestValue($pdo, 'SELECT status FROM booking_requests WHERE id = ?', [$id]));
  Assert::same(10000, (int) moveTestValue($pdo, 'SELECT price_total_cents FROM booking_requests WHERE id = ?', [$id]));
  Assert::same($quote, moveTestValue($pdo, 'SELECT price_quote::text FROM booking_requests WHERE id = ?', [$id]));
  Assert::same($payment, moveTestValue($pdo, 'SELECT to_jsonb(p)::text FROM booking_payments p WHERE booking_id = ?', [$id]));
  Assert::same($gateway, moveTestValue($pdo, 'SELECT to_jsonb(a)::text FROM payment_attempts a WHERE id = ?', [$attempt]));
  Assert::same($hold, moveTestValue($pdo, 'SELECT to_jsonb(h)::text FROM booking_payment_holds h WHERE booking_id = ?', [$id]));
  Assert::same($invoice, moveTestValue($pdo, 'SELECT to_jsonb(i)::text FROM booking_invoices i WHERE booking_id = ?', [$id]));
  Assert::same($mails, moveTestValue($pdo, 'SELECT count(*) FROM booking_mail_outbox WHERE booking_id = ?', [$id]));
  Assert::contains('01.06.2999', (string) moveTestValue($pdo, "SELECT detail FROM booking_audit_events WHERE booking_id = ? AND event_type = 'rescheduled'", [$id]));
  Assert::contains('04.06.2999', (string) moveTestValue($pdo, "SELECT detail FROM booking_audit_events WHERE booking_id = ? AND event_type = 'rescheduled'", [$id]));

  // A stale tab cannot move the booking again using its former dates.
  expectMoveFailure($pdo, $id, '2999-06-01', '2999-06-03', '2999-06-24', 'P5103');
  Assert::same(1, (int) moveTestValue($pdo, "SELECT count(*) FROM booking_audit_events WHERE booking_id = ? AND event_type = 'rescheduled'", [$id]));
  // The old first night is immediately reusable.
  moveTestBooking($pdo, '2999-05-31', '2999-06-02', 'pending');

  // Past stays cannot move, regardless of the free target dates.
  $past = moveTestBooking($pdo, '2000-01-10', '2000-01-12');
  expectMoveFailure($pdo, $past, '2000-01-10', '2000-01-12', '2999-06-20', 'P5104');
  $near = new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/Bratislava'));
  $nearStart = $near->format('Y-m-d');
  $nearEnd = $near->modify('+2 days')->format('Y-m-d');
  $nearId = moveTestBooking($pdo, $nearStart, $nearEnd);
  expectMoveFailure($pdo, $nearId, $nearStart, $nearEnd, '2999-08-01', 'P5104');

  // The voucher remains redeemed and the same expiry criterion applies.
  $voucherBooking = moveTestBooking($pdo, '2999-07-01', '2999-07-03', 'confirmed', 0);
  $campaign = (int) moveTestValue($pdo, "INSERT INTO voucher_campaigns (name, price_cents, nights, validity_months)
    VALUES ('Test', 10000, 2, 1) RETURNING id");
  $voucher = (int) moveTestValue($pdo, "INSERT INTO gift_vouchers (campaign_id, code, document, expires_at, status, redeemed_booking_id)
    VALUES (?, ?, CAST('{}' AS jsonb), '2999-07-10', 'redeemed', ?) RETURNING id",
    [$campaign, bin2hex(random_bytes(16)), $voucherBooking]);
  $pdo->prepare("INSERT INTO booking_payments (booking_id, status, paid_at) VALUES (?, 'paid', now())")->execute([$voucherBooking]);
  $originalVoucher = moveTestValue($pdo, 'SELECT to_jsonb(v)::text FROM gift_vouchers v WHERE id = ?', [$voucher]);
  expectMoveFailure($pdo, $voucherBooking, '2999-07-01', '2999-07-03', '2999-07-11', 'P5107');
  moveBooking($pdo, $voucherBooking, '2999-07-01', '2999-07-03', '2999-07-10');
  Assert::same('2999-07-12', moveTestValue($pdo, 'SELECT departure_date::text FROM booking_requests WHERE id = ?', [$voucherBooking]));
  Assert::same($originalVoucher, moveTestValue($pdo, 'SELECT to_jsonb(v)::text FROM gift_vouchers v WHERE id = ?', [$voucher]));

  $pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');
} finally {
  $pdo->rollBack();
}
