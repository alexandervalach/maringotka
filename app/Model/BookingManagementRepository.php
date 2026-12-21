<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Database\ConnectionFactory;
use DomainException;
use InvalidArgumentException;
use Nette\Database\DriverException;

/**
 * Lists booking requests and performs administrator decisions atomically.
 */
final class BookingManagementRepository extends Repository
{
  /**
   * @param ConnectionFactory $connections Project database connection.
   */
  public function __construct(ConnectionFactory $connections)
  {
    parent::__construct($connections->createExplorer(), 'booking_requests');
  }

  /**
   * Returns at most 25 rows using ID-based keyset pagination.
   * Filter values are always bound as query parameters.
   *
   * @param string $status Exact status, or empty string for all.
   * @param string $search Guest name, email, or exact numeric booking ID.
   * @param int|null $before Show rows older than this ID.
   * @param int|null $after Show rows newer than this ID.
   * @return array{requests: list<array<string, mixed>>, older: int|null, newer: int|null}
   */
  public function page(string $status, string $search, ?int $before, ?int $after): array
  {
    $allowed = ['', 'pending', 'confirmed', 'rejected', 'cancelled', 'payment_pending', 'payment_review', 'payment_expired'];

    if (!in_array($status, $allowed, true)) {
      throw new InvalidArgumentException('Neznámy stav rezervácie.');
    }
    
    if ($before !== null && $after !== null) {
      throw new InvalidArgumentException('Neplatné stránkovanie.');
    }
    
    if (($before !== null && $before < 1) || ($after !== null && $after < 1)) {
      throw new InvalidArgumentException('Neplatný kurzor.');
    }

    $search = trim($search);
    if (mb_strlen($search) > 100) {
      throw new InvalidArgumentException('Vyhľadávanie môže mať najviac 100 znakov.');
    }

    $where = [];
    $values = [];
    
    if ($status !== '') {
      $where[] = 'status = ?';
      $values[] = $status;
    }

    if ($search !== '') {
      // Treat % and _ as literal characters in a user-supplied search.
      $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
      if (ctype_digit($search) && strlen($search) < 19) {
        $where[] = '(id = ? OR guest_name ILIKE ? OR guest_email ILIKE ?)';
        $values[] = (int) $search;
      } else {
        $where[] = '(guest_name ILIKE ? OR guest_email ILIKE ?)';
      }
      $values[] = '%' . $escaped . '%';
      $values[] = '%' . $escaped . '%';
    }

    $baseWhere = $where;
    $baseValues = $values;

    if ($before !== null) {
      $where[] = 'id < ?';
      $values[] = $before;
    } elseif ($after !== null) {
      $where[] = 'id > ?';
      $values[] = $after;
    }

    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
    $order = $after === null ? 'DESC' : 'ASC';
    // One additional row is fetched to allow detection of the end of a page.
    $rows = $this->database->query(
      'SELECT id, created_at, arrival_date, departure_date, status, guest_name, guest_email, guest_phone, guest_note, decided_at, decision_reason, price_quote, price_total_cents'
      . ' FROM booking_requests' . $whereSql . ' ORDER BY id ' . $order . ' LIMIT 26',
      ...$values,
    )->fetchAll();

    if (count($rows) > 25) {
      array_pop($rows);
    }

    if ($after !== null) {
      $rows = array_reverse($rows);
    }
    
    if ($rows === []) {
      return ['requests' => [], 'older' => null, 'newer' => null];
    }

    $requests = [];
    foreach ($rows as $row) {
      $requests[] = iterator_to_array($row);
    }

    $firstId = (int) $requests[0]['id'];
    $lastId = (int) $requests[count($requests) - 1]['id'];
    $baseSql = $baseWhere === [] ? '' : ' WHERE ' . implode(' AND ', $baseWhere) . ' AND ';
    $prefix = $baseWhere === [] ? ' WHERE ' : $baseSql;

    $hasNewer = $this->database->query(
      'SELECT id FROM booking_requests' . $prefix . 'id > ? ORDER BY id ASC LIMIT 1',
      ...[...$baseValues, $firstId],
    )->fetch() !== null;

    $hasOlder = $this->database->query(
      'SELECT id FROM booking_requests' . $prefix . 'id < ? ORDER BY id DESC LIMIT 1',
      ...[...$baseValues, $lastId],
    )->fetch() !== null;

    return [
      'requests' => $requests,
      'older' => $hasOlder ? $lastId : null,
      'newer' => $hasNewer ? $firstId : null,
    ];
  }

  /**
   * @param int $id Request ID.
   * @return array<string, mixed>|null Request details.
   */
  public function requestById(int $id): ?array
  {
    $row = $this->getTable()->get($id);
    return $row?->toArray();
  }

  /**
   * Returns an ordered audit of status transitions and other recorded events.
   * Historical migration entries retain their original recorded timestamps.
   *
   * @param int $bookingId Booking identifier.
   * @return list<array<string, mixed>> Audit entries, newest first.
   */
  public function history(int $bookingId): array
  {
    if ($bookingId < 1) {
      throw new InvalidArgumentException('Neplatné číslo rezervácie.');
    }

    $rows = $this->database->query(
      <<<'SQL'
      SELECT occurred_at, event_type, previous_status, current_status, detail
      FROM (
        SELECT id, changed_at AS occurred_at, 'status'::text AS event_type,
              previous_status, current_status, decision_reason AS detail, 0 AS source_order
        FROM booking_status_history WHERE booking_id = ?
        UNION ALL
        SELECT id, occurred_at, event_type, NULL::varchar AS previous_status,
              NULL::varchar AS current_status, detail, 1 AS source_order
        FROM booking_audit_events WHERE booking_id = ?
      ) AS entries
      ORDER BY occurred_at DESC, source_order DESC, id DESC
      SQL,
      $bookingId,
      $bookingId,
    )->fetchAll();

    $history = [];

    foreach ($rows as $row) {
      $history[] = iterator_to_array($row);
    }

    return $history;
  }

  /**
   * Records a completed QR-generation action without storing QR or bank data.
   *
   * @param int $bookingId Booking identifier.
   * @return void
   */
  public function recordQrGenerated(int $bookingId): void
  {
    if ($bookingId < 1) {
      throw new InvalidArgumentException('Neplatné číslo rezervácie.');
    }

    $this->database->query(
      "INSERT INTO booking_audit_events (booking_id, event_type, detail) VALUES (?, 'qr_generated', ?)",
      $bookingId,
      'PAY by square QR vygenerovaný administrátorom',
    );
  }

  /**
   * Moves a confirmed booking without changing its original commercial snapshot.
   * PostgreSQL validates the deadline, original dates, horizon and availability
   * and records the audit event in the same transaction.
   */
  public function reschedule(int $id, string $expectedArrival, string $expectedDeparture, string $newArrival, string $reason): void
  {
    $expectedArrival = BookingHorizonRepository::validateDate($expectedArrival);
    $expectedDeparture = BookingHorizonRepository::validateDate($expectedDeparture);
    $newArrival = BookingHorizonRepository::validateDate($newArrival);
    $reason = trim($reason);

    if ($id < 1 || $reason === '' || mb_strlen($reason) > 300) {
      throw new InvalidArgumentException('Zadajte dôvod presunu (najviac 300 znakov).');
    }

    try {
      $this->database->query(
        'SELECT reschedule_confirmed_booking(?, CAST(? AS date), CAST(? AS date), CAST(? AS date), ?)',
        $id,
        $expectedArrival,
        $expectedDeparture,
        $newArrival,
        $reason,
      );
    } catch (DriverException $error) {
      $message = match ((string) $error->getCode()) {
        'P5101' => 'Neplatné údaje presunu.',
        'P5102' => 'Presunúť možno iba potvrdenú rezerváciu.',
        'P5103' => 'Termín bol medzičasom zmenený. Obnovte stránku.',
        'P5104' => 'Lehota na presun termínu (48 hodín) uplynula.',
        'P5105' => 'Vyberte iný budúci dátum príchodu.',
        'P5106' => 'Nový termín prekračuje povolený termín rezervácií.',
        'P5107' => 'Nový príchod nezodpovedá platnosti darčekového poukazu.',
        'P5108' => 'Pri vrátenej alebo práve vracanej platbe nie je presun možný.',
        '22007', '22008' => 'Zadajte platný dátum príchodu.',
        '23P01' => 'Nový termín nie je voľný alebo obsahuje dni mimo prevádzky.',
        '40P01', '40001' => 'Termín sa práve mení. Obnovte stránku a skúste znova.',
        default => null,
      };
      if ($message === null) {
        throw $error;
      }
      throw new DomainException($message, 0, $error);
    }
  }

  /**
   * Applies an administrator decision under a row lock.
   * Pending requests may be confirmed, rejected or cancelled.
   * Confirmed requests may only be cancelled; terminal states cannot change.
   *
   * @param int $id Booking identifier.
   * @param string $decision Target status.
   * @param string $reason Explanation required for rejection or cancellation.
   * @return void
   */
  public function decide(int $id, string $decision, string $reason): void
  {
    if ($id < 1 || !in_array($decision, ['confirmed', 'rejected', 'cancelled'], true)) {
      throw new InvalidArgumentException('Neplatné rozhodnutie o rezervácii.');
    }

    $reason = trim($reason);
    
    if (in_array($decision, ['rejected', 'cancelled'], true) && $reason === '') {
      throw new InvalidArgumentException('Pri zamietnutí alebo zrušení zadajte dôvod.');
    }

    if (mb_strlen($reason) > 2000) {
      throw new InvalidArgumentException('Dôvod môže mať najviac 2000 znakov.');
    }

    $this->database->beginTransaction();
    try {
      $row = $this->database->query(
        'SELECT id, status FROM booking_requests WHERE id = ? FOR UPDATE',
        $id,
      )->fetch();

      if ($row === null) {
        throw new DomainException('Rezervácia neexistuje.');
      }

      $currentStatus = (string) $row['status'];
      $allowed = match ($currentStatus) {
        'pending' => ['confirmed', 'rejected', 'cancelled'],
        'confirmed' => ['cancelled'],
        default => [],
      };
      
      if (!in_array($decision, $allowed, true)) {
        throw new DomainException('Rezerváciu v tomto stave nemožno takto zmeniť.');
      }

      $this->database->query(
        'UPDATE booking_requests SET status = ?, decision_reason = ?, decided_at = NOW(), updated_at = NOW() WHERE id = ?',
        $decision,
        in_array($decision, ['rejected', 'cancelled'], true) ? $reason : null,
        $id,
      );

      if ($decision === 'confirmed') {
        $this->database->query(
          <<<'SQL'
          INSERT INTO booking_payments (booking_id, status, paid_at, updated_at)
          SELECT ?, 'paid', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
          WHERE EXISTS (
            SELECT 1
            FROM gift_vouchers
            WHERE redeemed_booking_id = ?
              AND status = 'redeemed'
          )
          ON CONFLICT (booking_id) DO UPDATE
          SET status = 'paid',
              paid_at = CURRENT_TIMESTAMP,
              updated_at = CURRENT_TIMESTAMP
          WHERE booking_payments.status <> 'paid'
          SQL,
          $id,
          $id,
        );
      }

      $this->database->commit();
    } catch (\Throwable $error) {
      $this->database->rollBack();
      throw $error;
    }
  }
}
