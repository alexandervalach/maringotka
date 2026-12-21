<?php

declare(strict_types=1);

use App\Components\Mail\BookingStayEmailTemplate;
use App\Helpers\PaymentEmailTemplate;
use Nette\Mail\Message;
use Nette\Mail\SmtpMailer;

function bookingStayCheckInTime(PDO $pdo): string
{
  $stored = $pdo->query("SELECT value FROM public_settings WHERE key = 'booking_check_in_time'")->fetchColumn();
  $time = $stored === false ? BookingStayEmailTemplate::DEFAULT_CHECK_IN_TIME : (string) $stored;
  BookingStayEmailTemplate::validateCheckInTime($time);
  return $time;
}

/**
 * Polling also finds reservations paid after the 72-hour threshold. An arrival
 * template must have been explicitly saved in that guest's language.
 */
function bookingStayMailEnqueue(PDO $pdo, string $checkInTime, ?DateTimeImmutable $now = null): void
{
  BookingStayEmailTemplate::validateCheckInTime($checkInTime);
  $statement = $pdo->prepare(<<<'SQL'
WITH schedule AS (
  SELECT COALESCE(CAST(? AS timestamptz), now()) AS instant, CAST(? AS time) AS check_in
)
INSERT INTO booking_stay_mail_outbox (booking_id, stay_revision, event_type, arrival_date, departure_date)
SELECT b.id, b.stay_mail_revision, 'arrival', b.arrival_date, b.departure_date
FROM booking_requests b CROSS JOIN schedule s
WHERE b.status = 'confirmed'
  AND b.arrival_date BETWEEN (s.instant AT TIME ZONE 'Europe/Bratislava')::date
    AND (s.instant AT TIME ZONE 'Europe/Bratislava')::date + 4
  AND booking_arrival_mail_due(b.id, s.instant, s.check_in)
  AND EXISTS (
    SELECT 1 FROM booking_mail_templates t
    WHERE t.template_key = CASE WHEN b.locale = 'en' THEN 'arrival_en' ELSE 'arrival' END
  )
ON CONFLICT (booking_id, stay_revision, event_type) DO NOTHING
SQL);
  $statement->execute([$now?->format(DATE_ATOM), $checkInTime]);
}

/** @return array{subject: string, body: string, show_logo: bool}|null */
function bookingStayMailTemplate(PDO $pdo, string $event, string $locale): ?array
{
  $statement = $pdo->prepare('SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?');
  $statement->execute([$event . ($locale === 'en' ? '_en' : '')]);
  $row = $statement->fetch(PDO::FETCH_ASSOC);
  return $row === false ? null : [
    'subject' => (string) $row['subject'],
    'body' => (string) $row['body'],
    'show_logo' => (bool) $row['show_logo'],
  ];
}

/** @return array{sent: int, failed: int} */
function bookingStayMailDrain(PDO $pdo, SmtpMailer $mailer, string $from, string $adminAddress, int $limit): array
{
  $sent = 0;
  $failed = 0;
  bookingStayMailEnqueue($pdo, bookingStayCheckInTime($pdo));

  for ($i = 0; $i < $limit; $i++) {
    $event = false;
    $pdo->beginTransaction();

    try {
      // Lock the booking as well as the queue row: a concurrent reschedule or
      // cancellation must not commit between the final check and SMTP delivery.
      $event = $pdo->query(<<<'SQL'
SELECT o.*, b.status, b.stay_mail_revision, b.guest_name, b.guest_email, b.locale,
       b.arrival_date AS current_arrival, b.departure_date AS current_departure,
       (b.arrival_date < (now() AT TIME ZONE 'Europe/Bratislava')::date) AS past_arrival
FROM booking_stay_mail_outbox o
JOIN booking_requests b ON b.id = o.booking_id
WHERE o.sent_at IS NULL AND o.skipped_at IS NULL AND o.next_attempt_at <= now() AND o.attempts < 10
ORDER BY o.next_attempt_at, o.id
LIMIT 1 FOR UPDATE OF b, o SKIP LOCKED
SQL)->fetch(PDO::FETCH_ASSOC);

      if ($event === false) {
        $pdo->commit();
        break;
      }

      $id = (int) $event['id'];
      $bookingId = (int) $event['booking_id'];
      $eventType = (string) $event['event_type'];
      $locale = $event['locale'] === 'en' ? 'en' : 'sk';
      $refund = $pdo->prepare("SELECT 1 FROM payment_attempts WHERE booking_id = ? AND status IN ('refund_pending', 'refunded') LIMIT 1");
      $refund->execute([$bookingId]);

      if ($event['status'] !== 'confirmed'
        || (int) $event['stay_revision'] !== (int) $event['stay_mail_revision']
        || $event['arrival_date'] !== $event['current_arrival']
        || $event['departure_date'] !== $event['current_departure']
        || (bool) $event['past_arrival']
        || $refund->fetchColumn() !== false) {
        $pdo->prepare('UPDATE booking_stay_mail_outbox SET skipped_at = now() WHERE id = ?')->execute([$id]);
        $pdo->prepare(
          "INSERT INTO booking_audit_events (booking_id, event_type, detail, event_key) VALUES (?, 'mail_skipped', ?, ?)"
          . ' ON CONFLICT (event_key) DO NOTHING'
        )->execute([$bookingId, 'Neaktuálne oznámenie o pobyte neodoslané.', 'stay-outbox:' . $id . ':skipped']);
        $pdo->commit();
        continue;
      }

      $template = bookingStayMailTemplate($pdo, $eventType, $locale);
      $checkIn = bookingStayCheckInTime($pdo);
      $map = null;

      if ($eventType === 'arrival') {
        // Hold the payment ledger stable during SMTP. The same SQL predicate as
        // enqueue rechecks payment, local time and gateway state after locking.
        $payment = $pdo->prepare('SELECT status FROM booking_payments WHERE booking_id = ? FOR SHARE');
        $payment->execute([$bookingId]);
        $paid = $payment->fetchColumn() === 'paid';
        $due = $pdo->prepare('SELECT booking_arrival_mail_due(?, clock_timestamp(), CAST(? AS time))');
        $due->execute([$bookingId, $checkIn]);

        if (!$paid || !(bool) $due->fetchColumn() || $template === null) {
          $pdo->prepare("UPDATE booking_stay_mail_outbox SET next_attempt_at = now() + interval '5 minutes' WHERE id = ?")
            ->execute([$id]);
          $pdo->commit();
          continue;
        }

        $encoded = $pdo->query("SELECT encode(document, 'base64') FROM booking_arrival_attachment WHERE id = 1")->fetchColumn();
        if (is_string($encoded)) {
          $map = base64_decode($encoded, true);
          if ($map === false) {
            throw new RuntimeException('Invalid arrival attachment.');
          }
        }
      }

      $settings = $pdo->query(<<<'SQL'
SELECT key, value FROM public_settings
WHERE key IN ('contact_email', 'contact_phone', 'operator_establishment_address')
SQL)->fetchAll(PDO::FETCH_KEY_PAIR);
      $contact = trim((string) ($settings['contact_email'] ?? ''));
      $phone = trim((string) ($settings['contact_phone'] ?? getenv('BOOKING_CONTACT_PHONE')));
      $content = BookingStayEmailTemplate::content(
        $eventType, $event, $contact !== '' ? $contact : $adminAddress, $phone,
        (string) ($settings['operator_establishment_address'] ?? ''),
        $template, $locale, $checkIn, $map !== null,
      );

      $message = new Message();
      $message->setFrom($from)
        ->addTo((string) $event['guest_email'])
        ->setSubject($content['subject'])
        ->setBody($content['body']);
      $logoPath = dirname(__DIR__) . '/www/assets/images/logo.png';
      $message->setHtmlBody(
        PaymentEmailTemplate::htmlDocument($content['html'], $content['show_logo'], is_file($logoPath), 'logo.png', $locale),
        dirname($logoPath),
      );
      if ($map !== null) {
        $message->addAttachment('Maringotka-pokyny.pdf', $map, 'application/pdf');
      }

      $mailer->send($message);
      $pdo->prepare('UPDATE booking_stay_mail_outbox SET sent_at = now(), attempts = attempts + 1 WHERE id = ?')->execute([$id]);
      $pdo->prepare(
        "INSERT INTO booking_audit_events (booking_id, event_type, detail, event_key) VALUES (?, 'mail_sent', ?, ?)"
        . ' ON CONFLICT (event_key) DO NOTHING'
      )->execute([
        $bookingId,
        $eventType === 'arrival' ? 'Pokyny k príchodu odoslané hosťovi' : 'Oznámenie o presunutí rezervácie odoslané hosťovi',
        'stay-outbox:' . $id,
      ]);
      $pdo->commit();
      $sent++;
    } catch (Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      if ($event === false) {
        throw $error;
      }
      // Never log a private template, guest data, attachment or access codes.
      error_log('Booking stay mail delivery failed (' . get_class($error) . ').');
      $pdo->prepare(<<<'SQL'
UPDATE booking_stay_mail_outbox
SET attempts = attempts + 1,
  next_attempt_at = now() + (LEAST(3600, 60 * (attempts + 1)) * interval '1 second')
WHERE id = ? AND sent_at IS NULL AND skipped_at IS NULL
SQL)->execute([(int) $event['id']]);
      $failed++;
    }
  }

  return ['sent' => $sent, 'failed' => $failed];
}
