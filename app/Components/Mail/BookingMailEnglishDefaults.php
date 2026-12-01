<?php

declare(strict_types=1);

namespace App\Components\Mail;

use InvalidArgumentException;
use RuntimeException;

/** Default English booking e-mails; saved templates always take precedence. */
final class BookingMailEnglishDefaults
{
  /** @return array{subject: string, body: string, show_logo: bool} */
  public static function forEvent(string $event): array
  {
    $subjects = [
      'received' => 'R-{{booking_id}} – We received your request',
      'confirmed' => 'R-{{booking_id}} – Booking request confirmed',
      'paid' => 'R-{{booking_id}} – Payment received',
      'cancelled' => 'R-{{booking_id}} – Booking request cancelled',
    ];

    if (!isset($subjects[$event])) {
      throw new InvalidArgumentException('Unsupported booking e-mail event.');
    }

    $body = file_get_contents(__DIR__ . '/' . $event . '.en.md');

    if ($body === false) {
      throw new RuntimeException('Missing English booking e-mail Markdown template.');
    }
    
    return [
      'subject' => $subjects[$event],
      'body' => rtrim($body, "\r\n"),
      'show_logo' => true,
    ];
  }
}
