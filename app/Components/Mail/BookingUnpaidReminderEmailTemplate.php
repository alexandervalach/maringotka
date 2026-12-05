<?php

declare(strict_types=1);

namespace App\Components\Mail;

use App\Helpers\PaymentEmailTemplate;
use App\Infrastructure\Admin\AdminDeepLink;
use App\Model\BookingPaymentDetails;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** A one-off unpaid-booking notice addressed to the accommodation owner. */
final class BookingUnpaidReminderEmailTemplate
{
  /**
   * @param array<string, mixed> $booking Confirmed, unpaid reservation selected by the worker.
   * @return array{subject: string, body: string, html: string}
   */
  public static function content(array $booking): array
  {
    $id = (int) ($booking['id'] ?? 0);
    $cents = (int) ($booking['price_total_cents'] ?? 0);
    if ($id < 1 || $cents <= 0) {
      throw new RuntimeException('Invalid booking for unpaid reminder.');
    }

    $created = new DateTimeImmutable((string) $booking['created_at']);
    $year = (int) $created->setTimezone(new DateTimeZone('Europe/Bratislava'))->format('Y');
    $number = 'R-' . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    $url = AdminDeepLink::booking($id);
    $paidUrl = $url . '#booking-payment-heading';
    $cancelUrl = $url . '#booking-cancellation';
    $template = file_get_contents(__DIR__ . '/admin-unpaid-reminder.md');
    if ($template === false) {
      throw new RuntimeException('Missing unpaid reminder Markdown template.');
    }

    $markdown = strtr(rtrim($template, "\r\n"), [
      '{{number}}' => $number,
      '{{guest_name}}' => self::field($booking['guest_name'] ?? ''),
      '{{guest_email}}' => self::field($booking['guest_email'] ?? ''),
      '{{arrival}}' => (new DateTimeImmutable((string) $booking['arrival_date']))->format('d.m.Y'),
      '{{departure}}' => (new DateTimeImmutable((string) $booking['departure_date']))->format('d.m.Y'),
      '{{amount}}' => number_format($cents / 100, 2, ',', ' ') . ' €',
      '{{variable_symbol}}' => BookingPaymentDetails::variableSymbol($id, $year),
      '{{paid_url}}' => $paidUrl,
      '{{cancel_url}}' => $cancelUrl,
    ]);

    $safePaid = htmlspecialchars($paidUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safeCancel = htmlspecialchars($cancelUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $html = PaymentEmailTemplate::renderMarkdown($markdown)
      . '<p style="margin:20px 0 0">'
      . '<a href="' . $safePaid . '" style="display:inline-block;background:#405e48;color:#fff;'
      . 'text-decoration:none;font-weight:bold;padding:12px 18px;border-radius:8px;margin:0 10px 10px 0">'
      . 'Označiť ako zaplatenú</a>'
      . '<a href="' . $safeCancel . '" style="display:inline-block;background:#805d38;color:#fff;'
      . 'text-decoration:none;font-weight:bold;padding:12px 18px;border-radius:8px">'
      . 'Zrušiť rezerváciu</a></p>';

    return [
      'subject' => $number . ' – Upozornenie: rezervácia nie je zaplatená',
      'body' => PaymentEmailTemplate::plainText($markdown) . "\n",
      'html' => $html,
    ];
  }

  private static function field(mixed $value): string
  {
    $normalized = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
    return $normalized === '' ? '—' : str_replace(['*', '`'], '', $normalized);
  }
}
