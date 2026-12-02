<?php

declare(strict_types=1);

namespace App\Components\Mail;

use App\Helpers\PaymentEmailTemplate;
use App\Infrastructure\Admin\AdminDeepLink;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Branded, Markdown-file-backed notices sent only to the administrator. */
final class AdminNotificationEmailTemplate
{
  /** @param array<string,mixed> $booking
   *  @param list<string> $quoteLines
   *  @return array{subject:string,body:string,html:string,show_logo:bool}
   */
  public static function booking(array $booking, array $quoteLines): array
  {
    $event = (string) ($booking['event_type'] ?? '');
    $headings = [
      'received' => 'Žiadosť bola prijatá',
      'confirmed' => 'Rezervácia bola potvrdená',
      'rejected' => 'Rezervácia bola zamietnutá',
      'cancelled' => 'Rezervácia bola zrušená',
      'paid' => 'Rezervácia bola uhradená',
    ];
    
    if (!isset($headings[$event])) {
      throw new RuntimeException('Unknown booking admin email event.');
    }

    $bookingId = (int) ($booking['booking_id'] ?? 0);
    $number = 'R-' . str_pad((string) $bookingId, 6, '0', STR_PAD_LEFT);
    $arrival = new DateTimeImmutable((string) $booking['arrival_date']);
    $departure = new DateTimeImmutable((string) $booking['departure_date']);
    $nights = (int) $arrival->diff($departure)->format('%r%a');
    $url = AdminDeepLink::booking($bookingId);
    $status = [
      'received' => 'Čaká na schválenie',
      'confirmed' => 'Potvrdená',
      'rejected' => 'Zamietnutá',
      'cancelled' => 'Zrušená',
      'paid' => 'Zaplatená',
    ][$event];

    if ($event !== 'received' && $quoteLines !== []) {
      $last = $quoteLines[count($quoteLines) - 1];
      if (str_starts_with($last, 'Žiadosť ešte neznamená')) {
        array_pop($quoteLines);
      }
    }
    
    $vars = [
      'heading' => $headings[$event],
      'number' => $number,
      'guest_name' => self::field($booking['guest_name'] ?? ''),
      'guest_email' => self::field($booking['guest_email'] ?? ''),
      'guest_phone' => self::field($booking['guest_phone'] ?? ''),
      'arrival' => $arrival->format('d.m.Y'),
      'departure' => $departure->format('d.m.Y'),
      'nights' => (string) $nights,
      'status' => $status,
      'guest_note' => self::field($booking['guest_note'] ?? ''),
      'decision_reason' => self::field($booking['decision_reason'] ?? ''),
      'quote' => $quoteLines !== [] ? implode("\n", $quoteLines) : 'Cenový rozpis nie je dostupný.',
      'admin_url' => $url,
    ];

    return self::compose(
      $number . ' – ' . $headings[$event],
      self::fill('admin-booking.md', $vars),
      $url,
      'Zobraziť rezerváciu',
    );
  }

  /** @param array<string,mixed> $order
   *  @return array{subject:string,body:string,html:string,show_logo:bool}
   */
  public static function voucher(array $order): array
  {
    $event = (string) ($order['event_type'] ?? '');
    $headings = [
      'ordered' => 'Nová objednávka darčekového poukazu',
      'paid' => 'Darčekový poukaz bol uhradený',
    ];

    if (!isset($headings[$event])) {
      throw new RuntimeException('Unknown voucher admin email event.');
    }

    $document = $order['document'] ?? null;
    $snapshot = is_string($document) ? json_decode($document, true, 512, JSON_THROW_ON_ERROR) : $document;
    
    if (!is_array($snapshot)) {
      throw new RuntimeException('Invalid voucher admin email snapshot.');
    }

    $url = AdminDeepLink::voucherOrder((int) $order['order_id']);
    $vars = [
      'heading' => $headings[$event],
      'reference' => self::field($order['reference'] ?? ''),
      'customer_name' => self::field($order['customer_name'] ?? ''),
      'customer_email' => self::field($order['customer_email'] ?? ''),
      'locale' => ($order['locale'] ?? 'sk') === 'en' ? 'Angličtina' : 'Slovenčina',
      'campaign_name' => self::field($snapshot['campaign_name'] ?? ''),
      'nights' => (string) (int) ($snapshot['nights'] ?? 0),
      'wellness' => !empty($snapshot['includes_wellness']) ? 'Áno' : 'Nie',
      'wine' => !empty($snapshot['includes_wine']) ? 'Áno' : 'Nie',
      'amount' => number_format((int) $order['price_cents'] / 100, 2, ',', ' ') . ' €',
      'status' => ($order['status'] ?? '') === 'paid' ? 'Zaplatená' : 'Čaká na úhradu',
      'created_at' => self::dateTime((string) $order['created_at']),
      'admin_url' => $url,
    ];

    return self::compose(
      $headings[$event] . ' – ' . self::field($order['reference'] ?? ''),
      self::fill('admin-voucher.md', $vars),
      $url,
      'Zobraziť objednávku',
    );
  }

  private static function field(mixed $value): string
  {
    $text = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
    return $text === '' ? '—' : str_replace(['*', '`'], '', $text);
  }

  private static function dateTime(string $value): string
  {
    return (new DateTimeImmutable($value))
      ->setTimezone(new DateTimeZone('Europe/Bratislava'))
      ->format('d.m.Y H:i');
  }

  /** @param array<string,string> $vars */
  private static function fill(string $file, array $vars): string
  {
    $template = file_get_contents(__DIR__ . '/' . $file);

    if ($template === false) {
      throw new RuntimeException('Missing admin email Markdown file.');
    }

    $replacements = [];
    foreach ($vars as $key => $value) {
      $replacements['{{' . $key . '}}'] = $value;
    }

    return strtr(rtrim($template, "\r\n"), $replacements);
  }

  /** @return array{subject:string,body:string,html:string,show_logo:bool} */
  private static function compose(string $subject, string $markdown, string $url, string $button): array
  {
    $safeUrl = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeLabel = htmlspecialchars($button, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = PaymentEmailTemplate::renderMarkdown($markdown)
      . '<p style="margin:22px 0 0">'
      . '<a href="' . $safeUrl . '" style="display:inline-block;background:#405e48;color:#ffffff;'
      . 'text-decoration:none;font-weight:700;padding:12px 20px;border-radius:8px">'
      . $safeLabel . '</a></p>';

    return [
      'subject' => $subject,
      'body' => PaymentEmailTemplate::plainText($markdown) . "\n",
      'html' => $html,
      'show_logo' => true,
    ];
  }
}
