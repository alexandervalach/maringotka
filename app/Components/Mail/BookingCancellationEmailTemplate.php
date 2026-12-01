<?php

declare(strict_types=1);

namespace App\Components\Mail;

use App\Helpers\PaymentEmailTemplate;
use InvalidArgumentException;

/**
 * Editable cancellation notice for the guest; the admin notice remains unchanged.
 */
final class BookingCancellationEmailTemplate
{
  private const SUBJECT = 'R-{{booking_id}} – Rezervácia bola zrušená';

  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public static function defaults(): array
  {
    $body = @file_get_contents(__DIR__ . '/cancelled.md');
    if ($body === false) {
      throw new \RuntimeException('Chýba predvolená Markdown šablóna zrušenia rezervácie.');
    }
    return [
      'subject' => self::SUBJECT,
      'body' => rtrim($body, "\r\n"),
      'show_logo' => true,
    ];
  }

  public static function validate(string $subject, string $body): void
  {
    if (trim($subject) === '' || strlen($subject) > 180 || strpbrk($subject, "\r\n") !== false) {
      throw new InvalidArgumentException('Predmet musí byť jeden riadok s najviac 180 znakmi.');
    }
    if (trim($body) === '' || strlen($body) > 10000) {
      throw new InvalidArgumentException('Text musí mať najviac 10 000 znakov.');
    }
    foreach (['{{booking_id}}', '{{arrival}}', '{{departure}}', '{{reason}}'] as $required) {
      if (!str_contains($body, $required)) {
        throw new InvalidArgumentException('Chýba povinná značka ' . $required . '.');
      }
    }
    foreach ([$subject, $body] as $text) {
      preg_match_all('/\{\{([^{}]*)\}\}/u', $text, $matches);
      foreach ($matches[1] as $name) {
        if (!in_array($name, [
          'booking_id', 'guest_name', 'arrival', 'departure', 'reason',
          'quote', 'contact', 'phone_line',
        ], true)) {
          throw new InvalidArgumentException('Neznáma značka {{' . $name . '}}.');
        }
      }
    }
  }

  /**
   * @param array<string, mixed> $booking Persisted booking and cancellation details.
   * @param list<string> $quoteLines Immutable booking quote, excluding pending-request notices.
   * @param array{subject: string, body: string, show_logo: bool}|null $template
   * @return array{subject: string, body: string, html: string, show_logo: bool}
   */
  public static function content(
    array $booking,
    array $quoteLines,
    string $contact,
    string $phone,
    ?array $template = null,
    string $locale = 'sk',
  ): array {
    $template ??= self::defaults();
    self::validate($template['subject'], $template['body']);
    $reason = trim((string) ($booking['decision_reason'] ?? ''));
    $values = [
      '{{booking_id}}' => str_pad((string) (int) $booking['booking_id'], 6, '0', STR_PAD_LEFT),
      '{{guest_name}}' => (string) $booking['guest_name'],
      '{{arrival}}' => (new \DateTimeImmutable((string) $booking['arrival_date']))->format('d.m.Y'),
      '{{departure}}' => (new \DateTimeImmutable((string) $booking['departure_date']))->format('d.m.Y'),
      '{{reason}}' => $reason !== '' ? $reason : ($locale === 'en' ? 'No reason provided.' : 'Dôvod nebol uvedený.'),
      '{{quote}}' => $quoteLines !== [] ? implode("\n", $quoteLines) : ($locale === 'en' ? 'Price breakdown unavailable.' : 'Cenový rozpis nie je dostupný.'),
      '{{contact}}' => trim($contact) !== '' ? trim($contact) : ($locale === 'en' ? 'the accommodation operator' : 'prevádzkovateľa'),
      '{{phone_line}}' => trim($phone) !== '' ? ($locale === 'en' ? 'Contact phone: ' : 'Telefón prevádzkovateľa: ') . trim($phone) : '',
    ];
    $subject = strtr($template['subject'], $values);
    $body = strtr($template['body'], $values);
    return [
      'subject' => $subject,
      'body' => PaymentEmailTemplate::plainText($body),
      'html' => PaymentEmailTemplate::renderMarkdown($body),
      'show_logo' => $template['show_logo'],
    ];
  }
}
