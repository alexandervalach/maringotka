<?php

declare(strict_types=1);

use Nette\Mail\Message;
use Nette\Mail\SmtpMailer;
use App\Model\SmtpTransportFactory;
use App\Helpers\BookingRequestEmailTemplate;
use App\Components\Mail\BookingConfirmationEmailTemplate;
use App\Components\Mail\AdminNotificationEmailTemplate;
use App\Components\Mail\BookingPaymentReceivedEmailTemplate;
use App\Components\Mail\BookingCancellationEmailTemplate;
use App\Components\Mail\BookingMailEnglishDefaults;
use App\Components\Invoice\InvoicePdf;
use App\Infrastructure\Database\ConnectionFactory;
use App\Model\PricingRepository;
use App\Model\BookingInvoiceRepository;
use App\Model\BookingPaymentDetails;
use App\Model\BookingPaymentQr;
use App\Helpers\PaymentEmailTemplate;

require __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/booking-stay-mail-worker.php';

/**
 * Loads a required environment variable without exposing its value.
 *
 * @param string $name Variable name.
 * @return string Configured value.
 */
function bookingMailEnv(string $name): string
{
  $value = getenv($name);

  if (!is_string($value) || $value === '') {
    throw new RuntimeException(sprintf('Missing environment variable: %s', $name));
  }

  return $value;
}

/**
 * Loads saved booking e-mail template, preserving existing Slovak override keys.
 * English defaults are used only when there is no English override.
 *
 * @return array{subject: string, body: string, show_logo: bool}|null
 */
function bookingMailTemplate(PDO $pdo, string $event, string $locale): ?array
{
  if (!in_array($event, ['received', 'confirmed', 'paid', 'cancelled'], true)) {
    throw new InvalidArgumentException('Unsupported e-mail template.');
  }

  $english = $locale === 'en';
  $stmt = $pdo->prepare('SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?');
  $stmt->execute([$event . ($english ? '_en' : '')]);
  $row = $stmt->fetch(PDO::FETCH_ASSOC);

  if (is_array($row)) {
    return [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }
  return $english ? BookingMailEnglishDefaults::forEvent($event) : null;
}

/**
 * Formats a price in integer eurocents for booking notification emails.
 *
 * @param int $cents Exact price in eurocents.
 * @return string Human-readable euro amount.
 */
function bookingMailEuros(int $cents, string $locale = 'sk'): string
{
  return number_format($cents / 100, 2, $locale === 'en' ? '.' : ',', $locale === 'en' ? ',' : ' ') . ' €';
}

/**
 * Renders only the immutable booking quote persisted at request time.
 * Older bookings intentionally have no quote, and are not re-priced.
 *
 * @param mixed $storedQuote JSONB value returned by PDO (usually a JSON string).
 * @param mixed $storedTotal Total amount in cents returned by PDO.
 * @return list<string> Quote lines; empty for legacy bookings without a snapshot.
 */
function bookingMailQuoteLines(mixed $storedQuote, mixed $storedTotal, string $locale = 'sk'): array
{
  if ($storedQuote === null && $storedTotal === null) {
    return [];
  }

  if (!is_string($storedQuote) || (!is_int($storedTotal) && !is_string($storedTotal))) {
    throw new RuntimeException('Invalid booking price snapshot.');
  }

  $quote = json_decode($storedQuote, true, 512, JSON_THROW_ON_ERROR);

  if (!is_array($quote) || !isset($quote['items']) || !is_array($quote['items'])
    || !isset($quote['total_cents']) || !is_int($quote['total_cents'])
    || !is_numeric($storedTotal) || (string) (int) $storedTotal !== (string) $storedTotal
    || (int) $storedTotal !== $quote['total_cents']) {
    throw new RuntimeException('Inconsistent booking price snapshot.');
  }

  $labels = $locale === 'en' ? [
    'first_night' => 'First night',
    'additional_night' => 'Additional nights',
    'wellness' => 'Private wellness (sauna and hot tub)',
    'breakfast' => 'Breakfast basket for two',
    'romance' => 'Romantic surprise',
    'frizzante' => 'Tokaj Frizzante',
    'canvas_bag' => 'Canvas bag',
  ] : [
    'first_night' => 'Prvá noc',
    'additional_night' => 'Ďalšie noci',
    'wellness' => 'Wellness (sauna a kúpacia kaďa)',
    'breakfast' => 'Raňajkový kôš pre 2 osoby',
    'romance' => 'Romantické prekvapenie',
    'frizzante' => 'Tokajské Frizzante',
    'canvas_bag' => 'Plátená taška',
  ];
  
  $rows = [];
  $sum = 0;

  foreach ($quote['items'] as $item) {
    if (!is_array($item)
      || !isset($item['code'], $item['quantity'], $item['unit_price_cents'], $item['total_cents'])
      || !is_string($item['code']) || !isset($labels[$item['code']])
      || !is_int($item['quantity']) || $item['quantity'] < 1
      || !is_int($item['unit_price_cents']) || $item['unit_price_cents'] < 0
      || !is_int($item['total_cents']) || $item['total_cents'] < 0
      || $item['quantity'] * $item['unit_price_cents'] !== $item['total_cents']) {
      throw new RuntimeException('Invalid booking quote line item.');
    }

    $sum += $item['total_cents'];
    $rows[] = sprintf(
      '| %s | %d × %s | %s |',
      $labels[$item['code']],
      $item['quantity'],
      bookingMailEuros($item['unit_price_cents'], $locale),
      bookingMailEuros($item['total_cents'], $locale),
    );
  }

  if ($sum !== $quote['total_cents']) {
    throw new RuntimeException('Booking quote total does not match its items.');
  }

  $file = dirname(__DIR__) . '/app/Components/Mail/booking-quote.' . ($locale === 'en' ? 'en' : 'sk') . '.md';
  $markdown = file_get_contents($file);

  if ($markdown === false) {
    throw new RuntimeException('Missing booking quote Markdown template.');
  }

  $rendered = strtr(rtrim($markdown, "\r\n"), [
    '{{items}}' => implode("\n", $rows),
    '{{total}}' => bookingMailEuros((int) $storedTotal, $locale),
  ]);

  return explode("\n", $rendered);
}

/**
 * Formats one e-mail without disclosing cancellation credentials.
 *
 * @param array<string, mixed> $row Outbox event and reservation data.
 * @param string $contactAddress Public contact e-mail for cancellation requests.
 * @param string $contactPhone Optional public contact phone number.
 * @param array{subject: string, body: string, show_logo: bool}|null $receivedTemplate
 * @param array{subject: string, body: string, show_logo: bool}|null $confirmedTemplate
 * @param array{subject: string, body: string, show_logo: bool}|null $cancelledTemplate
 * @return array{subject: string, body: string, html?: string, show_logo?: bool}
 */
function bookingMailContent(
  array $row,
  string $contactAddress = '',
  string $contactPhone = '',
  ?array $receivedTemplate = null,
  ?array $confirmedTemplate = null,
  ?string $paymentInstructions = null,
  ?array $cancelledTemplate = null,
): array
{
  $number = 'R-' . str_pad((string) $row['booking_id'], 6, '0', STR_PAD_LEFT);
  $guest = (string) $row['guest_name'];
  $arrival = (string) $row['arrival_date'];
  $departure = (string) $row['departure_date'];
  $event = (string) $row['event_type'];
  $admin = $row['recipient_type'] === 'admin';
  $locale = !$admin && ($row['locale'] ?? 'sk') === 'en' ? 'en' : 'sk';

  if ($admin) {
    return AdminNotificationEmailTemplate::booking(
      $row,
      bookingMailQuoteLines($row['price_quote'] ?? null, $row['price_total_cents'] ?? null, 'sk'),
    );
  }

  if (!$admin && $event === 'received') {
    $rendered = BookingRequestEmailTemplate::content(
      $row,
      bookingMailQuoteLines($row['price_quote'] ?? null, $row['price_total_cents'] ?? null, $locale),
      $contactAddress,
      $receivedTemplate,
    );
    return $rendered;
  }

  if (!$admin && $event === 'confirmed') {
    $quoteLines = bookingMailQuoteLines($row['price_quote'] ?? null, $row['price_total_cents'] ?? null, $locale);

    // The common quote builder adds a warning intended only for pending requests.
    if ($quoteLines !== [] && (str_starts_with($quoteLines[count($quoteLines) - 1], 'Žiadosť ešte neznamená')
      || str_starts_with($quoteLines[count($quoteLines) - 1], 'A request does not yet'))) {
      array_pop($quoteLines);
    }

    return BookingConfirmationEmailTemplate::content(
      $row,
      $quoteLines,
      $contactAddress,
      $paymentInstructions ?? ($locale === 'en'
        ? 'We will send you payment details separately. Please do not send payment yet.'
        : 'Platobné údaje vám zašleme samostatne. Zatiaľ platbu neposielajte.'),
      $confirmedTemplate,
    );
  }

  if (!$admin && $event === 'cancelled') {
    $quoteLines = bookingMailQuoteLines($row['price_quote'] ?? null, $row['price_total_cents'] ?? null, $locale);
    
    // The pending-request warning must not appear in a cancellation message.
    if ($quoteLines !== [] && (str_starts_with($quoteLines[count($quoteLines) - 1], 'Žiadosť ešte neznamená')
      || str_starts_with($quoteLines[count($quoteLines) - 1], 'A request does not yet'))) {
      array_pop($quoteLines);
    }

    return BookingCancellationEmailTemplate::content(
      $row, $quoteLines, $contactAddress, $contactPhone, $cancelledTemplate, $locale,
    );
  }

  if (!$admin && $locale === 'en' && $event === 'rejected') {
    $reason = trim((string) ($row['decision_reason'] ?? ''));

    $lines = [
      'Your reservation request ' . $number . ' has been declined.',
      'Arrival: ' . (new DateTimeImmutable($arrival))->format('d.m.Y'),
      'Departure: ' . (new DateTimeImmutable($departure))->format('d.m.Y'),
    ];

    if ($reason !== '') {
      $lines[] = 'Reason: ' . $reason;
    }

    $lines[] = 'For further information, contact us at ' . $contactAddress . '.';
    
    return [
      'subject' => $number . ' – Reservation request declined',
      'body' => implode("\n", $lines) . "\n",
    ];
  }

  $headings = [
    'received' => 'Žiadosť bola prijatá',
    'confirmed' => 'Rezervácia bola potvrdená',
    'rejected' => 'Rezervácia bola zamietnutá',
    'cancelled' => 'Rezervácia bola zrušená',
  ];

  if (!isset($headings[$event])) {
    throw new RuntimeException('Unknown booking event.');
  }

  $subject = sprintf('%s – %s', $number, $headings[$event]);

  $lines = [
    $headings[$event] . '.',
    'Číslo rezervácie: ' . $number,
    'Hosť: ' . $guest,
    'Príchod: ' . $arrival,
    'Odchod: ' . $departure,
  ];

  if ($event === 'received') {
    $lines[] = 'Žiadosť čaká na schválenie; pobyt zatiaľ nie je potvrdený.';
  }

  if (in_array($event, ['rejected', 'cancelled'], true) && trim((string) ($row['decision_reason'] ?? '')) !== '') {
    $lines[] = 'Dôvod ' . ($event === 'cancelled' ? 'zrušenia' : 'zamietnutia') . ': ' . trim((string) $row['decision_reason']);
  }

  if (!$admin) {
    if ($event === 'received' || $event === 'confirmed') {
      $lines[] = 'Ak potrebujete rezerváciu zrušiť, kontaktujte prevádzkovateľa. Zrušenie vybaví manuálne.';
    }

    if ($contactAddress !== '') {
      $lines[] = 'Kontakt prevádzkovateľa: ' . $contactAddress;
    }

    if ($contactPhone !== '') {
      $lines[] = 'Telefón prevádzkovateľa: ' . $contactPhone;
    }
  }

  foreach (bookingMailQuoteLines($row['price_quote'] ?? null, $row['price_total_cents'] ?? null, $locale) as $quoteLine) {
    $lines[] = $quoteLine;
  }

  if ($admin) {
    $lines[] = 'Kontakt: ' . (string) $row['guest_email'];

    if ($row['guest_phone'] !== null && (string) $row['guest_phone'] !== '') {
      $lines[] = 'Telefón: ' . (string) $row['guest_phone'];
    }

    if (trim((string) $row['guest_note']) !== '') {
      $lines[] = 'Poznámka: ' . (string) $row['guest_note'];
    }
  }
  return ['subject' => $subject, 'body' => implode("\n", $lines) . "\n"];
}

/**
 * Reuses the QR cache or generates the code when a confirmed guest email is due.
 * Missing payment settings do not prevent sending a booking confirmation.
 *
 * @param array{iban: string|null, account_holder: string|null, bic: string|null}|null $settings
 * @param int|null $amountCents Stored booking amount in eurocents.
 * @param string $variableSymbol Payment reference of this booking.
 * @return string|null Cached or freshly generated PAY by square PNG bytes.
 */
function bookingMailConfirmedQr(
  ?array $settings,
  ?int $amountCents,
  string $variableSymbol,
): ?string {
  if ($settings === null || $amountCents === null || $amountCents <= 0) {
    return null;
  }

  $iban = trim((string) ($settings['iban'] ?? ''));
  $holder = trim((string) ($settings['account_holder'] ?? ''));

  if ($iban === '' || $holder === '' || mb_strlen($holder) > 70) {
    return null;
  }

  // This is the same private directory used by the admin booking detail.
  $qr = new BookingPaymentQr(dirname(__DIR__) . '/var/temp/payment-qr');
  $document = BookingPaymentQr::document($iban, $holder, $amountCents, $variableSymbol);
  $cached = $qr->cached($document);

  if ($cached !== null) {
    return $cached;
  }

  $apiKey = getenv('BYSQUARE_API_KEY');

  if (!is_string($apiKey) || trim($apiKey) === '') {
    return null;
  }

  return $qr->generate($document, $apiKey);
}

/**
 * Sends at most the requested number of due messages.
 *
 * @param PDO $pdo Database connection.
 * @param SmtpMailer $mailer SMTP transport.
 * @param string $from Sender address.
 * @param string $adminAddress Administrator address.
 * @param int $limit Maximum messages in one run.
 * @return array{sent: int, failed: int} Processing statistics.
 */
function bookingMailDrain(PDO $pdo, SmtpMailer $mailer, string $from, string $adminAddress, int $limit): array
{
  $sent = 0;
  $failed = 0;

  for ($i = 0; $i < $limit; $i++) {
    $pdo->beginTransaction();

    try {
      $stmt = $pdo->query(<<<'SQL'
SELECT o.id AS outbox_id, o.booking_id, o.event_type, o.recipient_type,
       b.guest_name, b.guest_email, b.guest_phone, b.guest_note,
       b.arrival_date, b.departure_date, b.created_at, b.decision_reason,
       b.price_quote, b.price_total_cents, b.locale
FROM booking_mail_outbox o
JOIN booking_requests b ON b.id = o.booking_id
WHERE o.sent_at IS NULL AND o.next_attempt_at <= now() AND o.attempts < 10
ORDER BY o.next_attempt_at, o.id
LIMIT 1 FOR UPDATE OF o SKIP LOCKED
SQL);
      $event = $stmt->fetch(PDO::FETCH_ASSOC);

      if ($event === false) {
        $pdo->commit();
        break;
      }

      // A verified Comgate payment already generates the guest's paid email
      // with the invoice. Do not send a second confirmation or payment request.
      if ($event['event_type'] === 'confirmed' && $event['recipient_type'] === 'guest') {
        $online = $pdo->prepare(<<<'SQL'
SELECT 1 FROM payment_attempts a
WHERE a.booking_id = ? AND a.status = 'paid'
  AND EXISTS (
    SELECT 1 FROM booking_mail_outbox p
    WHERE p.booking_id = a.booking_id AND p.event_type = 'paid' AND p.recipient_type = 'guest'
  )
LIMIT 1
SQL);
        $online->execute([(int) $event['booking_id']]);
        if ($online->fetchColumn() !== false) {
          $pdo->prepare('UPDATE booking_mail_outbox SET sent_at = now(), attempts = attempts + 1 WHERE id = ?')
            ->execute([(int) $event['outbox_id']]);
          $pdo->prepare(
            "INSERT INTO booking_audit_events (booking_id, event_type, detail, event_key) VALUES (?, 'mail_skipped', ?, ?)"
            . ' ON CONFLICT (event_key) DO NOTHING'
          )->execute([
            (int) $event['booking_id'],
            'Samostatné potvrdenie rezervácie neodoslané – nahrádza ho potvrdenie úhrady cez Comgate.',
            'outbox:' . (string) $event['outbox_id'] . ':skipped',
          ]);
          $pdo->commit();
          continue;
        }
      }

      // Fully redeemed voucher stays must not generate a second payment invoice.
      // Preserve this existing payment-flow rule while editing cancellation mail.
      $storedQuote = json_decode((string) ($event['price_quote'] ?? ''), true);
      
      $paidWithVoucher = is_array($storedQuote)
        && (int) ($storedQuote['gift_voucher_id'] ?? 0) > 0
        && (int) ($event['price_total_cents'] ?? -1) === 0;
      if ($event['event_type'] === 'paid' && $event['recipient_type'] === 'guest' && $paidWithVoucher) {
        $skipped = $pdo->prepare(
          'UPDATE booking_mail_outbox SET sent_at = now(), attempts = attempts + 1'
          . ' WHERE id = ? AND sent_at IS NULL'
        );

        $skipped->execute([(int) $event['outbox_id']]);
        $auditSkipped = $pdo->prepare(
          'INSERT INTO booking_audit_events (booking_id, event_type, detail, event_key)'
          . " VALUES (?, 'mail_skipped', ?, ?) ON CONFLICT (event_key) DO NOTHING"
        );

        $auditSkipped->execute([
          (int) $event['booking_id'],
          'Platobný e-mail neodoslaný – pobyt uhradený darčekovým poukazom.',
          'outbox:' . (string) $event['outbox_id'] . ':skipped',
        ]);

        $pdo->commit();
        continue;
      }

      $contactPhone = getenv('BOOKING_CONTACT_PHONE');
      $guestLocale = $event['recipient_type'] === 'guest' && ($event['locale'] ?? 'sk') === 'en' ? 'en' : 'sk';
      $receivedGuest = $event['event_type'] === 'received' && $event['recipient_type'] === 'guest';
      $receivedTemplate = $receivedGuest ? bookingMailTemplate($pdo, 'received', $guestLocale) : null;
      $cancelledGuest = $event['event_type'] === 'cancelled' && $event['recipient_type'] === 'guest';
      $cancelledTemplate = $cancelledGuest ? bookingMailTemplate($pdo, 'cancelled', $guestLocale) : null;
      $paidGuest = $event['event_type'] === 'paid' && $event['recipient_type'] === 'guest';
      $paidInvoice = null;
      $paidTemplate = null;

      if ($paidGuest) {
        // Maintain immutable invoice issuance and retry-on-error behavior.
        $connections = new ConnectionFactory();
        $invoices = new BookingInvoiceRepository($connections, new PricingRepository($connections));
        $paidInvoice = $invoices->issue((int) $event['booking_id'], []);
        $paidTemplate = bookingMailTemplate($pdo, 'paid', $guestLocale);
      }

      $confirmedGuest = $event['event_type'] === 'confirmed' && $event['recipient_type'] === 'guest';
      $confirmedTemplate = null;
      $paymentInstructions = null;
      $paymentQrPng = null;

      if ($confirmedGuest) {
        $confirmedTemplate = bookingMailTemplate($pdo, 'confirmed', $guestLocale);
        $account = $pdo->query(
          'SELECT iban, account_holder, bic FROM booking_payment_settings WHERE id = 1'
        )->fetch(PDO::FETCH_ASSOC);
        $settings = is_array($account) ? [
          'iban' => $account['iban'] === null ? null : (string) $account['iban'],
          'account_holder' => $account['account_holder'] === null ? null : (string) $account['account_holder'],
          'bic' => $account['bic'] === null ? null : (string) $account['bic'],
        ] : null;

        $createdAt = new DateTimeImmutable((string) $event['created_at']);
        $year = (int) $createdAt->setTimezone(new DateTimeZone('Europe/Bratislava'))->format('Y');
        $variableSymbol = BookingPaymentDetails::variableSymbol((int) $event['booking_id'], $year);

        $amountCents = $event['price_total_cents'] === null
          ? null
          : (int) $event['price_total_cents'];

        $voucherCheck = $pdo->prepare(
          'SELECT 1 FROM gift_vouchers WHERE redeemed_booking_id = ? AND status = ? LIMIT 1',
        );

        $voucherCheck->execute([(int) $event['booking_id'], 'redeemed']);
        $redeemedVoucher = $voucherCheck->fetchColumn() !== false;

        $onlineCheck = $pdo->prepare(
          "SELECT 1 FROM payment_attempts WHERE booking_id = ? AND status IN ('paid', 'refund_pending', 'refunded') LIMIT 1",
        );
        $onlineCheck->execute([(int) $event['booking_id']]);
        $onlinePaid = $onlineCheck->fetchColumn() !== false;

        if ($redeemedVoucher) {
          $paymentInstructions = $guestLocale === 'en'
            ? 'Your stay is prepaid with a gift voucher. No additional payment is required.'
            : 'Pobyt je uhradený darčekovým poukazom. Ďalšiu platbu neposielajte.';
        } elseif ($onlinePaid) {
          $paymentInstructions = $guestLocale === 'en'
            ? 'Your online payment has been verified. No additional payment is required.'
            : 'Platba cez Comgate bola overená. Ďalšiu platbu neposielajte.';
        } else {
          $paymentInstructions = BookingConfirmationEmailTemplate::paymentInstructions(
            $settings,
            $amountCents,
            $variableSymbol,
            $guestLocale,
          );

          try {
            $paymentQrPng = bookingMailConfirmedQr($settings, $amountCents, $variableSymbol);
          } catch (Throwable $error) {
            // A temporary API failure must not block a confirmed booking email.
            error_log('PAY by square unavailable for booking confirmation (' . get_class($error) . ').');
          }
        }
      }
      $content = $paidGuest && $paidInvoice !== null
        ? BookingPaymentReceivedEmailTemplate::content(
          $event,
          $paidInvoice['number'],
          (int) $event['price_total_cents'],
          $paidTemplate,
          $guestLocale,
        )
        : bookingMailContent(
          $event,
          $adminAddress,
          is_string($contactPhone) ? trim($contactPhone) : '',
          $receivedTemplate,
          $confirmedTemplate,
          $paymentInstructions,
          $cancelledTemplate,
        );
      $recipient = $event['recipient_type'] === 'admin' ? $adminAddress : (string) $event['guest_email'];
      $message = new Message();
      $message->setFrom($from)
        ->addTo($recipient)
        ->setSubject($content['subject'])
        ->setBody($content['body']);
      if (isset($content['html'], $content['show_logo'])) {
        $logoPath = dirname(__DIR__) . '/www/assets/images/logo.png';
        $message->setHtmlBody(
          PaymentEmailTemplate::htmlDocument($content['html'], $content['show_logo'], is_file($logoPath), 'logo.png', $guestLocale),
          dirname($logoPath),
        );
      }

      if ($confirmedGuest && $paymentQrPng !== null) {
        $message->addAttachment(
          'pay-by-square.png',
          $paymentQrPng,
          'image/png',
        );
      }

      if ($paidGuest && $paidInvoice !== null) {
        $message->addAttachment(
          'faktura-' . $paidInvoice['number'] . '.pdf',
          (new InvoicePdf())->render($paidInvoice['document']),
          'application/pdf',
        );
      }

      $mailer->send($message);
      $stmt = $pdo->prepare('UPDATE booking_mail_outbox SET sent_at = now(), attempts = attempts + 1 WHERE id = ?');
      $stmt->execute([(int) $event['outbox_id']]);

      $mailKind = match ((string) $event['event_type']) {
        'received' => 'Potvrdenie prijatia žiadosti',
        'confirmed' => 'Potvrdenie rezervácie',
        'paid' => 'Potvrdenie prijatia platby s PDF faktúrou',
        'rejected' => 'Oznámenie o zamietnutí',
        'cancelled' => 'Oznámenie o zrušení',
        default => 'Oznámenie o rezervácii',
      };

      $recipientKind = $event['recipient_type'] === 'admin' ? 'administrátorovi' : 'hosťovi';
      
      $audit = $pdo->prepare(
        'INSERT INTO booking_audit_events (booking_id, event_type, detail, event_key)'
        . " VALUES (?, 'mail_sent', ?, ?) ON CONFLICT (event_key) DO NOTHING"
      );

      $audit->execute([
        (int) $event['booking_id'],
        $mailKind . ' odoslané ' . $recipientKind,
        'outbox:' . (string) $event['outbox_id'],
      ]);

      $pdo->commit();
      $sent++;
    } catch (Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }

      if (!isset($event) || $event === false) {
        throw $error;
      }

      // Only a generic error is logged. SMTP messages may contain credentials/PII.
      error_log('Booking mail delivery failed (' . get_class($error) . ').');
      $retry = $pdo->prepare(<<<'SQL'
UPDATE booking_mail_outbox
SET attempts = attempts + 1,
    next_attempt_at = now() + (LEAST(3600, 60 * (attempts + 1)) * interval '1 second')
WHERE id = ? AND sent_at IS NULL
SQL);
      $retry->execute([(int) $event['outbox_id']]);
      $failed++;
    }
    unset($event);
  }
  return ['sent' => $sent, 'failed' => $failed];
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
  try {
    if (!class_exists(SmtpMailer::class)) {
      throw new RuntimeException('Missing dependency nette/mail. Run composer require nette/mail.');
    }

    $from = bookingMailEnv('MAIL_FROM');
    $adminAddress = bookingMailEnv('BOOKING_ADMIN_EMAIL');

    if (!filter_var($from, FILTER_VALIDATE_EMAIL) || !filter_var($adminAddress, FILTER_VALIDATE_EMAIL)) {
      throw new RuntimeException('Invalid sender or administrator email address.');
    }

    $mailer = SmtpTransportFactory::create();
    $dsn = sprintf(
      'pgsql:host=%s;port=%s;dbname=%s',
      bookingMailEnv('DB_HOST'),
      bookingMailEnv('DB_PORT'),
      bookingMailEnv('DB_NAME'),
    );

    $pdo = new PDO($dsn, bookingMailEnv('DB_USER'), bookingMailEnv('DB_PASSWORD'), [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    $result = bookingMailDrain($pdo, $mailer, $from, $adminAddress, 25);
    $stayResult = bookingStayMailDrain($pdo, $mailer, $from, $adminAddress, 25);
    $result['sent'] += $stayResult['sent'];
    $result['failed'] += $stayResult['failed'];
    echo sprintf("Sent: %d; failed: %d\n", $result['sent'], $result['failed']);
    
    exit($result['failed'] === 0 ? 0 : 1);
  } catch (Throwable $error) {
    fwrite(STDERR, 'Booking mail worker error: ' . get_class($error) . "\n");
    exit(1);
  }
}
