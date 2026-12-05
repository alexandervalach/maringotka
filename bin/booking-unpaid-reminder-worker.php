<?php

declare(strict_types=1);

use App\Components\Mail\BookingUnpaidReminderEmailTemplate;
use App\Helpers\PaymentEmailTemplate;
use App\Infrastructure\Database\ConnectionFactory;
use App\Model\SmtpTransportFactory;
use Nette\Mail\Message;
use Nette\Mail\SmtpMailer;

require __DIR__ . '/../vendor/autoload.php';

/**
 * A booking becomes due at midnight two calendar days before arrival, in Slovakia.
 * Include last-minute bookings confirmed after that moment, but never past arrivals.
 */
const BOOKING_UNPAID_REMINDER_WHERE = <<<'SQL'
b.status = 'confirmed'
AND b.price_total_cents > 0
AND (p.status IS NULL OR p.status = 'unpaid')
AND b.arrival_date BETWEEN (CURRENT_TIMESTAMP AT TIME ZONE 'Europe/Bratislava')::date
  AND (CURRENT_TIMESTAMP AT TIME ZONE 'Europe/Bratislava')::date + 2
AND NOT EXISTS (
  SELECT 1 FROM booking_unpaid_reminders r WHERE r.booking_id = b.id
)
SQL;

/** @return int Number of currently eligible reminders, without changing any record. */
function bookingUnpaidReminderDueCount(PDO $pdo): int
{
  return (int) $pdo->query(
    'SELECT COUNT(*) FROM booking_requests b'
    . ' LEFT JOIN booking_payments p ON p.booking_id = b.id'
    . ' WHERE ' . BOOKING_UNPAID_REMINDER_WHERE,
  )->fetchColumn();
}

/**
 * SMTP and sent_at are committed under the same reservation row lock.
 * Concurrent workers skip locked bookings; failed sends remain eligible for a later CRON.
 * As with the existing mail outbox, an abrupt crash after SMTP accepts a message but
 * before the database commit can exceptionally cause a retry.
 *
 * @return array{sent: int, failed: int}
 */
function bookingUnpaidReminderDrain(
  PDO $pdo,
  SmtpMailer $mailer,
  string $from,
  string $adminAddress,
  int $limit = 25,
): array {
  if ($limit < 1 || $limit > 100) {
    throw new InvalidArgumentException('Invalid reminder batch size.');
  }

  $sent = 0;
  $failed = 0;
  for ($i = 0; $i < $limit; $i++) {
    $pdo->beginTransaction();
    try {
      $booking = $pdo->query(
        'SELECT b.id, b.guest_name, b.guest_email, b.arrival_date,'
        . ' b.departure_date, b.created_at, b.price_total_cents'
        . ' FROM booking_requests b'
        . ' LEFT JOIN booking_payments p ON p.booking_id = b.id'
        . ' WHERE ' . BOOKING_UNPAID_REMINDER_WHERE
        . ' ORDER BY b.arrival_date, b.id'
        . ' LIMIT 1 FOR UPDATE OF b SKIP LOCKED',
      )->fetch(PDO::FETCH_ASSOC);

      if ($booking === false) {
        $pdo->commit();
        break;
      }

      // Lock the payment record too, so it cannot change while this message is sent.
      // A new payment row needs a foreign-key lock on the already locked booking.
      $statusQuery = $pdo->prepare('SELECT status FROM booking_payments WHERE booking_id = ? FOR UPDATE');
      $statusQuery->execute([(int) $booking['id']]);
      if ($statusQuery->fetchColumn() === 'paid') {
        $pdo->commit();
        continue;
      }

      $content = BookingUnpaidReminderEmailTemplate::content($booking);
      $message = new Message();
      $message->setFrom($from)
        ->addTo($adminAddress)
        ->setSubject($content['subject'])
        ->setBody($content['body']);

      $logoPath = dirname(__DIR__) . '/www/assets/images/logo.png';
      $message->setHtmlBody(
        PaymentEmailTemplate::htmlDocument(
          $content['html'], true, is_file($logoPath), 'logo.png', 'sk',
        ),
        dirname($logoPath),
      );

      $mailer->send($message);
      $pdo->prepare('INSERT INTO booking_unpaid_reminders (booking_id, sent_at) VALUES (?, CURRENT_TIMESTAMP)')
        ->execute([(int) $booking['id']]);
      $pdo->prepare(
        "INSERT INTO booking_audit_events (booking_id, event_type, detail, event_key)"
        . " VALUES (?, 'mail_sent', ?, ?) ON CONFLICT (event_key) DO NOTHING",
      )->execute([
        (int) $booking['id'],
        'Upozornenie na nezaplatenú rezerváciu odoslané administrátorovi',
        'unpaid-reminder:' . (string) $booking['id'],
      ]);
      $pdo->commit();
      $sent++;
    } catch (Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      // No personal details, bank information or SMTP credentials in public logs.
      error_log('Booking unpaid reminder failed (' . get_class($error) . ').');
      $failed++;
      // Do not immediately select and retry the same failing booking 25 times.
      break;
    }
  }

  return ['sent' => $sent, 'failed' => $failed];
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
  try {
    $dryRun = ($argv[1] ?? null) === '--dry-run';
    if ($argc > 2 || ($argc === 2 && !$dryRun)) {
      throw new InvalidArgumentException('Usage: php bin/booking-unpaid-reminder-worker.php [--dry-run]');
    }

    $pdo = (new ConnectionFactory())->create();
    if ($dryRun) {
      echo 'Eligible unpaid reminders: ' . bookingUnpaidReminderDueCount($pdo) . "\n";
      exit(0);
    }

    $from = getenv('MAIL_FROM');
    $adminAddress = getenv('BOOKING_ADMIN_EMAIL');
    if (!is_string($from) || !is_string($adminAddress)
      || filter_var($from, FILTER_VALIDATE_EMAIL) === false
      || filter_var($adminAddress, FILTER_VALIDATE_EMAIL) === false) {
      throw new RuntimeException('Invalid reminder sender or administrator email configuration.');
    }

    $mailer = SmtpTransportFactory::create();
    $result = bookingUnpaidReminderDrain($pdo, $mailer, $from, $adminAddress);
    echo sprintf("Sent: %d; failed: %d\n", $result['sent'], $result['failed']);
    exit($result['failed'] === 0 ? 0 : 1);
  } catch (Throwable $error) {
    fwrite(STDERR, 'Unpaid reminder worker error: ' . get_class($error) . "\n");
    exit(1);
  }
}
