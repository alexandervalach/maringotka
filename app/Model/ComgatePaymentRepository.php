<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Payment\Comgate\PaymentExpectation;
use App\Infrastructure\Payment\Comgate\StatusResponseGuard;
use PDO;
use RuntimeException;
use Throwable;

final readonly class ComgatePaymentRepository
{
  public function __construct(
    private ConnectionFactory $connections,
    private ?PDO $pdo = null,
  ) {
  }

  public function findExpectation(string $transactionId): ?PaymentExpectation
  {
    $statement = $this->connection()->prepare(
      "SELECT provider_trans_id, merchant_reference, amount_cents, CASE WHEN is_test THEN 1 ELSE 0 END AS test_flag
      FROM payment_attempts
      WHERE provider = 'comgate' AND provider_trans_id = :transaction_id"
    );
    $statement->execute(['transaction_id' => $transactionId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? self::expectation($row) : null;
  }

  public function attachTransaction(int $attemptId, string $transactionId): void
  {
    $statement = $this->connection()->prepare(
      "UPDATE payment_attempts SET provider_trans_id = ?, status = 'pending'
      WHERE id = ? AND status = 'created' AND provider_trans_id IS NULL"
    );
    $statement->execute([$transactionId, $attemptId]);

    if ($statement->rowCount() !== 1) {
      throw new RuntimeException('Cannot associate Comgate transaction with the local attempt.');
    }
  }

  public function markCreationForReview(int $attemptId): void
  {
    $this->transaction(function (PDO $pdo) use ($attemptId): void {
      $statement = $pdo->prepare(
        "SELECT id, booking_id FROM payment_attempts
        WHERE id = ? AND status = 'created' FOR UPDATE"
      );
      $statement->execute([$attemptId]);
      $row = $statement->fetch(PDO::FETCH_ASSOC);

      if (!is_array($row)) {
        return;
      }

      $this->markReview($pdo, (int) $row['id'], $row['booking_id'] === null ? null : (int) $row['booking_id']);
    });
  }

  public function bookingStatus(string $reference): ?string
  {
    $statement = $this->connection()->prepare(
      'SELECT b.status FROM payment_attempts a JOIN booking_requests b ON b.id = a.booking_id'
      . ' WHERE a.merchant_reference = ?'
    );
    $statement->execute([$reference]);
    $status = $statement->fetchColumn();

    return is_string($status) ? $status : null;
  }

  /** @return list<int> */
  public function expiredUnidentifiedAttempts(): array
  {
    $statement = $this->connection()->prepare(
      "SELECT id FROM payment_attempts WHERE status = 'created'
      AND provider_trans_id IS NULL AND expires_at <= now() ORDER BY id LIMIT 25"
    );
    $statement->execute();
    return array_values(array_map(static fn (mixed $id): int => (int) $id, $statement->fetchAll(PDO::FETCH_COLUMN)));
  }

  /** @return list<string> */
  public function dueTransactions(bool $test): array
  {
    $statement = $this->connection()->prepare(
      "SELECT provider_trans_id FROM payment_attempts WHERE status IN ('pending', 'review') AND is_test = ? AND provider_trans_id IS NOT NULL
      AND expires_at <= now() ORDER BY updated_at, id LIMIT 25"
    );
    $statement->execute([$test ? 'true' : 'false']);
    return array_values(array_map(static fn (mixed $id): string => (string) $id, $statement->fetchAll(PDO::FETCH_COLUMN)));
  }

  public function markUnresolvedForReview(string $transactionId): void
  {
    $this->transaction(function (PDO $pdo) use ($transactionId): void {
      $statement = $pdo->prepare(
        "SELECT id, booking_id FROM payment_attempts WHERE provider = 'comgate'
        AND provider_trans_id = ? AND status = 'pending'
        AND expires_at <= now() FOR UPDATE"
      );
      $statement->execute([$transactionId]);
      $row = $statement->fetch(PDO::FETCH_ASSOC);

      if (is_array($row)) {
        $this->markReview($pdo, (int) $row['id'], $row['booking_id'] === null ? null : (int) $row['booking_id']);
      }
    });
  }

  public function touchUnresolvedTransaction(string $transactionId): void
  {
    $statement = $this->connection()->prepare(
      "UPDATE payment_attempts SET updated_at = clock_timestamp()
      WHERE provider_trans_id = ? AND status IN ('pending', 'review')"
    );
    $statement->execute([$transactionId]);
  }

  /**
   * @param array<string, mixed> $response
   * @param 'webhook'|'reconcile' $source
   */
  public function recordVerified(PaymentExpectation $expected, #[\SensitiveParameter] array $response, string $status, string $source = 'webhook'): bool
  {
    $result = $this->transaction(function (PDO $pdo) use ($expected, $response, $status, $source): array {
      $statement = $pdo->prepare(
        "SELECT id, booking_id, voucher_order_id, status, provider_trans_id, merchant_reference, amount_cents,
          CASE WHEN is_test THEN 1 ELSE 0 END AS test_flag,
          CASE WHEN expires_at <= now() THEN 1 ELSE 0 END AS expired
        FROM payment_attempts WHERE provider = 'comgate' AND provider_trans_id = :transaction_id
        FOR UPDATE"
      );
      $statement->execute(['transaction_id' => $expected->transactionId]);
      $row = $statement->fetch(PDO::FETCH_ASSOC);

      if (!is_array($row) || self::expectation($row) != $expected
        || StatusResponseGuard::validate($response, $expected) !== $status) {
        throw new RuntimeException('Payment verification changed.');
      }

      $insert = $pdo->prepare(
        "INSERT INTO payment_observations
          (payment_attempt_id, observed_status, source, verified_from_api)
        VALUES (:attempt_id, :status, :source, true)
        ON CONFLICT (payment_attempt_id, observed_status, source)
        WHERE verified_from_api = true DO NOTHING"
      );
      $insert->execute(['attempt_id' => (int) $row['id'], 'status' => $status, 'source' => $source]);
      $inserted = $insert->rowCount() === 1;

      $resolved = $row['booking_id'] !== null
        ? $this->applyBookingStatus($pdo, $row, $status, $expected->test)
        : $this->applyVoucherStatus($pdo, $row, $status, $expected->test);

      return ['inserted' => $inserted, 'resolved' => $resolved];
    });

    if (!$result['resolved']) {
      throw new RuntimeException('Verified payment requires manual review.');
    }

    return $result['inserted'];
  }

  /** @param array<string, mixed> $attempt */
  private function applyBookingStatus(PDO $pdo, array $attempt, string $status, bool $test): bool
  {
    $id = (int) $attempt['id'];
    $bookingId = (int) $attempt['booking_id'];
    $current = (string) $attempt['status'];

    if (in_array($current, ['paid', 'refund_pending', 'refunded'], true)) {
      return $status !== 'CANCELLED';
    }

    if (in_array($current, ['cancelled', 'expired', 'failed'], true)) {
      return $status !== 'PAID';
    }

    $statement = $pdo->prepare(
      'SELECT b.status AS booking_status, h.status AS hold_status'
      . ' FROM booking_requests b JOIN booking_payment_holds h ON h.booking_id = b.id'
      . ' WHERE b.id = ? AND h.payment_attempt_id = ? FOR UPDATE OF b, h'
    );
    $statement->execute([$bookingId, $id]);
    $booking = $statement->fetch(PDO::FETCH_ASSOC);

    if (!is_array($booking)
      || !in_array($booking['booking_status'], ['payment_pending', 'payment_review'], true)
      || !in_array($booking['hold_status'], ['active', 'review'], true)
      || !in_array($current, ['pending', 'review'], true)) {
      return false;
    }

    if ($test && (getenv('APP_ENV') ?: 'production') === 'production') {
      $this->markReview($pdo, $id, $bookingId);
      return false;
    }

    if ($status === 'PENDING' || $status === 'AUTHORIZED') {
      if ($status === 'AUTHORIZED' || (int) $attempt['expired'] === 1) {
        $this->markReview($pdo, $id, $bookingId);
      }
      return true;
    }

    if ($status === 'CANCELLED') {
      $pdo->prepare("UPDATE payment_attempts SET status = 'cancelled' WHERE id = ?")->execute([$id]);
      $pdo->prepare(
        "UPDATE booking_payment_holds SET status = 'released', resolved_at = now() WHERE payment_attempt_id = ?"
      )->execute([$id]);
      $pdo->prepare(
        "UPDATE booking_requests SET status = 'payment_expired', decided_at = now(), updated_at = now() WHERE id = ?"
      )->execute([$bookingId]);
      return true;
    }

    if ($status !== 'PAID') {
      return false;
    }

    $pdo->prepare("UPDATE payment_attempts SET status = 'paid', paid_at = now() WHERE id = ?")->execute([$id]);
    $pdo->prepare(
      "UPDATE booking_payment_holds SET status = 'consumed', resolved_at = now() WHERE payment_attempt_id = ?"
    )->execute([$id]);
    $pdo->prepare(
      "UPDATE booking_requests SET status = 'confirmed', decided_at = now(), updated_at = now() WHERE id = ?"
    )->execute([$bookingId]);
    $pdo->prepare(
      "INSERT INTO booking_payments (booking_id, status, paid_at) VALUES (?, 'paid', now())
      ON CONFLICT (booking_id) DO UPDATE SET status = 'paid', paid_at = EXCLUDED.paid_at, updated_at = now()
      WHERE booking_payments.status <> 'paid'"
    )->execute([$bookingId]);

    return true;
  }

  /** @param array<string, mixed> $attempt */
  private function applyVoucherStatus(PDO $pdo, array $attempt, string $status, bool $test): bool
  {
    $id = (int) $attempt['id'];
    $orderId = (int) $attempt['voucher_order_id'];
    $current = (string) $attempt['status'];

    // The attempt lock is acquired before the order lock, as in the booking flow.
    $statement = $pdo->prepare(
      'SELECT status, voucher_id FROM gift_voucher_orders WHERE id = ? FOR UPDATE'
    );
    $statement->execute([$orderId]);
    $order = $statement->fetch(PDO::FETCH_ASSOC);

    if (!is_array($order)) {
      return false;
    }

    if (in_array($current, ['paid', 'refund_pending', 'refunded'], true)) {
      return $status !== 'CANCELLED' && $order['status'] === 'paid' && $order['voucher_id'] !== null;
    }

    if (in_array($current, ['cancelled', 'expired', 'failed'], true)) {
      return $status !== 'PAID';
    }

    if ($order['status'] !== 'pending' || $order['voucher_id'] !== null
      || !in_array($current, ['pending', 'review'], true)) {
      return false;
    }

    if ($test && (getenv('APP_ENV') ?: 'production') === 'production') {
      $this->markReview($pdo, $id, null);
      return false;
    }

    if ($status === 'PENDING' || $status === 'AUTHORIZED') {
      if ($status === 'AUTHORIZED' || (int) $attempt['expired'] === 1) {
        $this->markReview($pdo, $id, null);
      }
      return true;
    }

    if ($status === 'CANCELLED') {
      $pdo->prepare("UPDATE payment_attempts SET status = 'cancelled' WHERE id = ?")->execute([$id]);
      $pdo->prepare("UPDATE gift_voucher_orders SET status = 'cancelled' WHERE id = ?")->execute([$orderId]);
      return true;
    }

    if ($status !== 'PAID') {
      return false;
    }

    $pdo->prepare("UPDATE payment_attempts SET status = 'paid', paid_at = now() WHERE id = ?")->execute([$id]);
    GiftVoucherOrderFulfillment::issue($pdo, $orderId, $id);

    return true;
  }

  private function markReview(PDO $pdo, int $attemptId, ?int $bookingId): void
  {
    $pdo->prepare("UPDATE payment_attempts SET status = 'review' WHERE id = ?")->execute([$attemptId]);
    if ($bookingId === null) {
      return;
    }

    $pdo->prepare(
      "UPDATE booking_payment_holds SET status = 'review' WHERE payment_attempt_id = ? AND status = 'active'"
    )->execute([$attemptId]);
    $pdo->prepare(
      "UPDATE booking_requests SET status = 'payment_review', updated_at = now() WHERE id = ? AND status = 'payment_pending'"
    )->execute([$bookingId]);
  }

  /**
   * @template T
   * @param callable(PDO): T $operation
   * @return T
   */
  private function transaction(callable $operation): mixed
  {
    $pdo = $this->connection();
    $nested = $pdo->inTransaction();
    if ($nested) {
      $pdo->exec('SAVEPOINT comgate_transaction');
    } else {
      $pdo->beginTransaction();
    }

    try {
      $result = $operation($pdo);
      if ($nested) {
        $pdo->exec('RELEASE SAVEPOINT comgate_transaction');
      } else {
        $pdo->commit();
      }
      return $result;
    } catch (Throwable $exception) {
      if ($pdo->inTransaction()) {
        if ($nested) {
          $pdo->exec('ROLLBACK TO SAVEPOINT comgate_transaction');
          $pdo->exec('RELEASE SAVEPOINT comgate_transaction');
        } else {
          $pdo->rollBack();
        }
      }
      throw $exception;
    }
  }

  private function connection(): PDO
  {
    return $this->pdo ?? $this->connections->create();
  }

  /** @param array<string, mixed> $row */
  private static function expectation(array $row): PaymentExpectation
  {
    return new PaymentExpectation(
      (string) $row['provider_trans_id'],
      (string) $row['merchant_reference'],
      (int) $row['amount_cents'],
      (int) $row['test_flag'] === 1,
    );
  }
}
