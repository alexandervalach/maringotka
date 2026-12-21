<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/bin/booking-stay-mail-worker.php';

use App\Components\Mail\BookingStayEmailTemplate;
use App\Infrastructure\Database\ConnectionFactory;
use Tester\Assert;
use Tester\Environment;

if (getenv('BOOKING_STAY_MAIL_DB_TEST') !== '1') {
  Environment::skip('Set BOOKING_STAY_MAIL_DB_TEST=1 on an isolated migrated test database.');
}

/** @param list<mixed> $values */
function stayMailValue(PDO $pdo, string $sql, array $values = []): mixed
{
  $statement = $pdo->prepare($sql);
  assert($statement instanceof PDOStatement);
  $statement->execute($values);
  return $statement->fetchColumn();
}

function stayMailCount(PDO $pdo, int $id, string $event, int $revision): int
{
  return (int) stayMailValue(
    $pdo,
    'SELECT count(*) FROM booking_stay_mail_outbox WHERE booking_id = ? AND event_type = ? AND stay_revision = ?',
    [$id, $event, $revision],
  );
}

$pdo = (new ConnectionFactory())->create();
$pdo->beginTransaction();

try {
  $pdo->exec("INSERT INTO public_settings (key, value) VALUES ('booking_latest_checkout_date', '2999-12-31')
    ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value");
  $pdo->exec("DELETE FROM booking_mail_templates WHERE template_key IN ('arrival', 'arrival_en')");
  $id = (int) stayMailValue($pdo, <<<'SQL'
INSERT INTO booking_requests (arrival_date, departure_date, status, guest_name, guest_email, cancellation_token_hash, locale)
VALUES ('2999-06-01', '2999-06-03', 'confirmed', 'Test guest', 'guest@example.invalid', ?, 'sk')
RETURNING id
SQL, [hash('sha256', random_bytes(32))]);

  $before = new DateTimeImmutable('2999-05-29T13:59:59+02:00');
  $due = new DateTimeImmutable('2999-05-29T14:00:00+02:00');
  $late = new DateTimeImmutable('2999-05-30T14:00:00+02:00');

  // Unpaid bookings never receive access instructions.
  bookingStayMailEnqueue($pdo, '14:00', $due);
  Assert::same(0, stayMailCount($pdo, $id, 'arrival', 0));

  $pdo->prepare("INSERT INTO booking_payments (booking_id, status, paid_at) VALUES (?, 'paid', now())
    ON CONFLICT (booking_id) DO UPDATE SET status = 'paid', paid_at = now()")->execute([$id]);

  // A default template has not yet been reviewed and activated by the owner.
  bookingStayMailEnqueue($pdo, '14:00', $due);
  Assert::same(0, stayMailCount($pdo, $id, 'arrival', 0));
  $template = BookingStayEmailTemplate::defaults('arrival');
  $pdo->prepare("INSERT INTO booking_mail_templates (template_key, subject, body, show_logo) VALUES ('arrival', ?, ?, true)")
    ->execute([$template['subject'], $template['body']]);

  bookingStayMailEnqueue($pdo, '14:00', $before);
  Assert::same(0, stayMailCount($pdo, $id, 'arrival', 0));
  bookingStayMailEnqueue($pdo, '14:00', $due);
  bookingStayMailEnqueue($pdo, '14:00', $late);
  Assert::same(1, stayMailCount($pdo, $id, 'arrival', 0));

  // A booking paid after the cutoff becomes eligible immediately on the next poll.
  $lateId = (int) stayMailValue($pdo, <<<'SQL'
INSERT INTO booking_requests (arrival_date, departure_date, status, guest_name, guest_email, cancellation_token_hash, locale)
VALUES ('2999-06-05', '2999-06-06', 'confirmed', 'Late guest', 'late@example.invalid', ?, 'sk')
RETURNING id
SQL, [hash('sha256', random_bytes(32))]);
  $latePayment = new DateTimeImmutable('2999-06-04T18:00:00+02:00');
  bookingStayMailEnqueue($pdo, '14:00', $latePayment);
  Assert::same(0, stayMailCount($pdo, $lateId, 'arrival', 0));
  $pdo->prepare("INSERT INTO booking_payments (booking_id, status, paid_at) VALUES (?, 'paid', now())
    ON CONFLICT (booking_id) DO UPDATE SET status = 'paid', paid_at = now()")->execute([$lateId]);
  bookingStayMailEnqueue($pdo, '14:00', $latePayment);
  Assert::same(1, stayMailCount($pdo, $lateId, 'arrival', 0));
  $pdo->prepare("UPDATE booking_payments SET status = 'unpaid', paid_at = NULL WHERE booking_id = ?")->execute([$lateId]);
  Assert::false((bool) stayMailValue($pdo, 'SELECT booking_arrival_mail_due(?, CAST(? AS timestamptz), CAST(? AS time))',
    [$lateId, $latePayment->format(DATE_ATOM), '14:00']));

  // Rescheduling preserves prior audit rows but creates a new revision.
  stayMailValue($pdo, "SELECT reschedule_confirmed_booking(?, '2999-06-01', '2999-06-03', '2999-06-10', 'Test move')", [$id]);
  Assert::same(1, stayMailCount($pdo, $id, 'rescheduled', 1));
  Assert::same('2999-06-01', (string) stayMailValue($pdo,
    "SELECT old_arrival_date FROM booking_stay_mail_outbox WHERE booking_id = ? AND event_type = 'rescheduled'", [$id]));
  bookingStayMailEnqueue($pdo, '14:00', $late);
  Assert::same(0, stayMailCount($pdo, $id, 'arrival', 1));
  bookingStayMailEnqueue($pdo, '14:00', new DateTimeImmutable('2999-06-08T15:00:00+02:00'));
  Assert::same(1, stayMailCount($pdo, $id, 'arrival', 1));

  // Check the DST transition using elapsed hours rather than three local dates.
  $dstId = (int) stayMailValue($pdo, <<<'SQL'
INSERT INTO booking_requests (arrival_date, departure_date, status, guest_name, guest_email, cancellation_token_hash, locale)
VALUES ('2027-03-29', '2027-03-30', 'confirmed', 'Test guest', 'guest@example.invalid', ?, 'sk')
RETURNING id
SQL, [hash('sha256', random_bytes(32))]);
  $pdo->prepare("INSERT INTO booking_payments (booking_id, status, paid_at) VALUES (?, 'paid', now())
    ON CONFLICT (booking_id) DO UPDATE SET status = 'paid', paid_at = now()")->execute([$dstId]);
  Assert::false((bool) stayMailValue($pdo, "SELECT booking_arrival_mail_due(?, '2027-03-26 12:59:59+01', '14:00')", [$dstId]));
  Assert::true((bool) stayMailValue($pdo, "SELECT booking_arrival_mail_due(?, '2027-03-26 13:00:00+01', '14:00')", [$dstId]));
} finally {
  $pdo->rollBack();
}
