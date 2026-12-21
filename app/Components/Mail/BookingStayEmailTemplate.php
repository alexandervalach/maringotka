<?php

declare(strict_types=1);

namespace App\Components\Mail;

use App\Helpers\PaymentEmailTemplate;
use DateTimeImmutable;
use InvalidArgumentException;
use RuntimeException;

final class BookingStayEmailTemplate
{
  public const DEFAULT_CHECK_IN_TIME = '14:00';

  /** @return list<string> */
  public static function placeholders(string $event): array
  {
    $common = ['booking_id', 'guest_name', 'arrival', 'departure', 'contact', 'phone_line'];
    return match ($event) {
      'rescheduled' => [...$common, 'old_arrival', 'old_departure'],
      'arrival' => [...$common, 'address_line', 'check_in_time', 'map_line'],
      default => throw new InvalidArgumentException('Neznáma e-mailová šablóna.'),
    };
  }

  /** @return array{subject: string, body: string, show_logo: bool} */
  public static function defaults(string $event, string $locale = 'sk'): array
  {
    self::placeholders($event);
    if (!in_array($locale, ['sk', 'en'], true)) {
      throw new InvalidArgumentException('Neznámy jazyk šablóny.');
    }

    $title = match ($event) {
      'rescheduled' => $locale === 'en' ? 'Your reservation has been rescheduled' : 'Termín rezervácie bol zmenený',
      'arrival' => $locale === 'en' ? 'Arrival instructions' : 'Pokyny k príchodu',
      default => throw new InvalidArgumentException('Neznáma e-mailová šablóna.'),
    };
    $body = file_get_contents(__DIR__ . '/' . $event . ($locale === 'en' ? '.en.md' : '.md'));
    if ($body === false) {
      throw new RuntimeException('Chýba predvolená Markdown šablóna.');
    }

    return [
      'subject' => 'R-{{booking_id}} – ' . $title,
      'body' => rtrim($body, "\r\n"),
      'show_logo' => true,
    ];
  }

  public static function validate(string $event, string $subject, string $body): void
  {
    $allowed = self::placeholders($event);
    if (trim($subject) === '' || mb_strlen($subject) > 180 || strpbrk($subject, "\r\n") !== false) {
      throw new InvalidArgumentException('Predmet musí byť jeden riadok s najviac 180 znakmi.');
    }
    if (trim($body) === '' || mb_strlen($body) > 10000) {
      throw new InvalidArgumentException('Text musí mať najviac 10 000 znakov.');
    }
    $required = ['booking_id', 'arrival', 'departure'];
    if ($event === 'rescheduled') {
      $required = [...$required, 'old_arrival', 'old_departure'];
    }
    foreach ($required as $name) {
      if (!str_contains($body, '{{' . $name . '}}')) {
        throw new InvalidArgumentException('Chýba povinná značka {{' . $name . '}}.');
      }
    }
    foreach ([$subject, $body] as $text) {
      preg_match_all('/\{\{([^{}]*)\}\}/u', $text, $matches);
      foreach ($matches[1] as $name) {
        if (!in_array($name, $allowed, true)) {
          throw new InvalidArgumentException('Neznáma značka {{' . $name . '}}.');
        }
      }
    }
  }

  public static function validateCheckInTime(string $time): void
  {
    if (preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $time) !== 1) {
      throw new InvalidArgumentException('Čas príchodu zadajte vo formáte HH:MM.');
    }
  }

  /**
   * @param array<string, mixed> $booking
   * @param array{subject: string, body: string, show_logo: bool}|null $template
   * @return array{subject: string, body: string, html: string, show_logo: bool}
   */
  public static function content(
    string $event,
    array $booking,
    string $contact,
    string $phone,
    string $address,
    ?array $template = null,
    string $locale = 'sk',
    string $checkInTime = self::DEFAULT_CHECK_IN_TIME,
    bool $hasMap = false,
  ): array {
    $template ??= self::defaults($event, $locale);
    self::validate($event, $template['subject'], $template['body']);
    $english = $locale === 'en';
    $values = [
      '{{booking_id}}' => str_pad((string) (int) $booking['booking_id'], 6, '0', STR_PAD_LEFT),
      '{{guest_name}}' => (string) $booking['guest_name'],
      '{{arrival}}' => (new DateTimeImmutable((string) $booking['arrival_date']))->format('d.m.Y'),
      '{{departure}}' => (new DateTimeImmutable((string) $booking['departure_date']))->format('d.m.Y'),
      '{{contact}}' => trim($contact),
      '{{phone_line}}' => trim($phone) !== '' ? ($english ? 'Phone: ' : 'Telefón: ') . trim($phone) : '',
      '{{check_in_time}}' => $checkInTime,
      '{{map_line}}' => $hasMap ? ($english ? 'See the attached map for directions.' : 'Mapku s vysvetlivkami nájdete v prílohe.') : '',
      '{{address_line}}' => trim($address) !== '' ? ($english ? 'Address: ' : 'Adresa: ') . trim($address) : '',
    ];
    if ($event === 'rescheduled') {
      $values['{{old_arrival}}'] = (new DateTimeImmutable((string) $booking['old_arrival_date']))->format('d.m.Y');
      $values['{{old_departure}}'] = (new DateTimeImmutable((string) $booking['old_departure_date']))->format('d.m.Y');
    }

    $subject = str_replace(["\r", "\n"], ' ', strtr($template['subject'], $values));
    $body = strtr($template['body'], $values);

    return [
      'subject' => $subject,
      'body' => PaymentEmailTemplate::plainText($body),
      'html' => PaymentEmailTemplate::renderMarkdown($body),
      'show_logo' => $template['show_logo'],
    ];
  }
}
