<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Database\ConnectionFactory;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/** Administrator-defined last bookable night for public reservations. */
final class BookingHorizonRepository
{
  // Keep the existing setting key so previously saved admin settings remain available.
  // Its value now means the last bookable night, not the checkout date.
  private const SETTING = 'booking_latest_checkout_date';

  private readonly PDO $database;

  public function __construct(ConnectionFactory $connections)
  {
    $this->database = $connections->create();
  }

  /** Null means that the existing twelve-calendar-month limit applies. */
  public function latestNightDate(): ?string
  {
    $statement = $this->database->prepare('SELECT value FROM public_settings WHERE key = ?');
    $statement->execute([self::SETTING]);
    $value = $statement->fetchColumn();
    if ($value === false || $value === '') {
      return null;
    }

    return self::validateDate((string) $value);
  }

  /** Inclusive latest permitted night, in ISO format. */
  public function effectiveLastNightDate(): string
  {
    return $this->latestNightDate()
      ?? (new DateTimeImmutable('first day of this month'))->modify('+12 months -1 day')->format('Y-m-d');
  }

  /** Inclusive latest checkout date: the morning following the last bookable night. */
  public function effectiveCheckoutDate(): string
  {
    return self::checkoutAfterLastNight($this->effectiveLastNightDate());
  }

  public static function checkoutAfterLastNight(string $lastNight): string
  {
    return (new DateTimeImmutable(self::validateDate($lastNight)))->modify('+1 day')->format('Y-m-d');
  }

  /** Empty value removes the setting and restores the original limit. */
  public function save(?string $date): void
  {
    $date = trim((string) $date);
    if ($date === '') {
      $statement = $this->database->prepare('DELETE FROM public_settings WHERE key = ?');
      $statement->execute([self::SETTING]);
      return;
    }

    $date = self::validateDate($date);
    $statement = $this->database->prepare(
      'INSERT INTO public_settings (key, value) VALUES (?, ?)'
      . ' ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
    );
    $statement->execute([self::SETTING, $date]);
  }

  public static function validateDate(string $date): string
  {
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
      throw new InvalidArgumentException('Dátum musí byť platný a vo formáte RRRR-MM-DD.');
    }

    return $date;
  }
}
