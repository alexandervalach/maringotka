<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Database\ConnectionFactory;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * Administrator closures for accommodation nights: [start, end) intervals.
 */
final class BookingBlackoutRepository
{
  private readonly PDO $database;

  public function __construct(ConnectionFactory $connections)
  {
    $this->database = $connections->create();
  }

  /**
   * @return list<array{id: int, start: string, end: string, last: string, reason: string}>
   */
  public function all(): array
  {
    $statement = $this->database->query(
      'SELECT id, start_date, end_date, end_date - 1 AS last_night, reason'
      . ' FROM booking_blackouts ORDER BY start_date DESC, id DESC',
    );
    if ($statement === false) {
      return [];
    }
    $result = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
      $result[] = [
        'id' => (int) $row['id'],
        'start' => (string) $row['start_date'],
        'end' => (string) $row['end_date'],
        'last' => (string) $row['last_night'],
        'reason' => (string) $row['reason'],
      ];
    }
    return $result;
  }

  /**
   * @param string $from Inclusive lower bound, ISO date.
   * @param string $until Exclusive upper bound, ISO date.
   * @return list<array{start: string, end: string, last: string}>
   */
  public function intervals(string $from, string $until): array
  {
    $statement = $this->database->prepare(
      'SELECT start_date, end_date, end_date - 1 AS last_night FROM booking_blackouts'
      . ' WHERE start_date < ? AND end_date > ? ORDER BY start_date',
    );
    $statement->execute([$until, $from]);
    $result = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
      $result[] = ['start' => (string) $row['start_date'], 'end' => (string) $row['end_date'], 'last' => (string) $row['last_night']];
    }
    return $result;
  }

  /**
   * Checks blocked nights; the PostgreSQL trigger is the final authority.
   */
  public function overlaps(string $arrival, string $departure): bool
  {
    $statement = $this->database->prepare(
      'SELECT 1 FROM booking_blackouts WHERE start_date < ? AND end_date > ? LIMIT 1',
    );
    $statement->execute([$departure, $arrival]);
    return $statement->fetchColumn() !== false;
  }

  /**
   * @param string $first First unavailable night, YYYY-MM-DD.
   * @param string $last Last unavailable night, YYYY-MM-DD (inclusive).
   */
  public function add(string $first, string $last, string $reason): void
  {
    $start = self::parseDate($first);
    $end = self::parseDate($last);
    if ($end < $start) {
      throw new InvalidArgumentException('Posledný uzavretý deň nesmie byť pred prvým.');
    }
    $reason = trim($reason);
    if (mb_strlen($reason) > 160) {
      throw new InvalidArgumentException('Poznámka môže mať najviac 160 znakov.');
    }
    $statement = $this->database->prepare(
      'INSERT INTO booking_blackouts (start_date, end_date, reason) VALUES (?, ?, ?)',
    );
    $statement->execute([$start->format('Y-m-d'), $end->modify('+1 day')->format('Y-m-d'), $reason]);
  }

  public function remove(int $id): void
  {
    if ($id < 1) {
      throw new InvalidArgumentException('Neplatný identifikátor uzávierky.');
    }
    $statement = $this->database->prepare('DELETE FROM booking_blackouts WHERE id = ?');
    $statement->execute([$id]);
  }

  private static function parseDate(string $value): DateTimeImmutable
  {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if ($date === false || $date->format('Y-m-d') !== $value) {
      throw new InvalidArgumentException('Dátum musí byť platný a vo formáte RRRR-MM-DD.');
    }
    return $date;
  }
}
