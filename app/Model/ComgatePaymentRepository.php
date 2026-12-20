<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Payment\Comgate\PaymentExpectation;
use App\Infrastructure\Payment\Comgate\StatusResponseGuard;
use PDO;
use RuntimeException;

final readonly class ComgatePaymentRepository
{
  public function __construct(
    private ConnectionFactory $connections,
    private ?PDO $pdo = null,
  ) {
  }

  public function findExpectation(string $transactionId): ?PaymentExpectation
  {
    $pdo = $this->connection();
    $statement = $pdo->prepare(
      "SELECT provider_trans_id, merchant_reference, amount_cents, CASE WHEN is_test THEN 1 ELSE 0 END AS test_flag
      FROM payment_attempts
      WHERE provider = 'comgate' AND provider_trans_id = :transaction_id"
    );
    $statement->execute(['transaction_id' => $transactionId]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? self::expectation($row) : null;
  }

  /**
   * @param array<string, mixed> $response
   */
  public function recordVerified(PaymentExpectation $expected, #[\SensitiveParameter] array $response, string $status): bool
  {
    $pdo = $this->connection();
    $nested = $pdo->inTransaction();
    if ($nested) {
      $pdo->exec('SAVEPOINT comgate_verified_observation');
    } else {
      $pdo->beginTransaction();
    }

    try {
      $statement = $pdo->prepare(
        "SELECT id, provider_trans_id, merchant_reference, amount_cents, CASE WHEN is_test THEN 1 ELSE 0 END AS test_flag
        FROM payment_attempts
        WHERE provider = 'comgate' AND provider_trans_id = :transaction_id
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
        VALUES (:attempt_id, :status, 'webhook', true)
        ON CONFLICT (payment_attempt_id, observed_status, source)
        WHERE verified_from_api = true DO NOTHING"
      );
      $insert->execute(['attempt_id' => (int) $row['id'], 'status' => $status]);
      $inserted = $insert->rowCount() === 1;

      if ($nested) {
        $pdo->exec('RELEASE SAVEPOINT comgate_verified_observation');
      } else {
        $pdo->commit();
      }

      return $inserted;
    } catch (\Throwable $exception) {
      if ($pdo->inTransaction()) {
        if ($nested) {
          $pdo->exec('ROLLBACK TO SAVEPOINT comgate_verified_observation');
          $pdo->exec('RELEASE SAVEPOINT comgate_verified_observation');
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
