<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Infrastructure\Database\ConnectionFactory;
use PDO;

/** Atomic, bounded rate limits across all PHP workers and WebSupport sessions. */
final class PublicRequestLimiter
{
  private readonly PDO $pdo;

  public function __construct(ConnectionFactory $connections)
  {
    $this->pdo = $connections->create();
  }

  /**
   * A limit applies independently to the specified scope and each client IP.
   * Stores a keyed hash, never a raw client IP address.
   */
  public function allow(string $scope, ?string $ip, int $limit, int $windowSeconds): bool
  {
    if ($scope === '' || strlen($scope) > 48 || $limit < 1 || $windowSeconds < 60) {
      return false;
    }
    $secret = (string) (getenv('TURNSTILE_SECRET_KEY') ?: '');
    if ($secret === '' || $ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
      return false;
    }
    $clientHash = hash_hmac('sha256', $scope . chr(0) . $ip, $secret);
    $bucket = intdiv(time(), $windowSeconds) * $windowSeconds;
    $statement = $this->pdo->prepare(
      'INSERT INTO public_request_limits (scope, client_hash, bucket, attempts) '
      . 'VALUES (?, ?, ?, 1) ON CONFLICT (scope, client_hash, bucket) '
      . 'DO UPDATE SET attempts = public_request_limits.attempts + 1 '
      . 'WHERE public_request_limits.attempts < ? RETURNING attempts'
    );
    $statement->execute([$scope, $clientHash, $bucket, $limit]);
    $allowed = $statement->fetchColumn() !== false;
    // Opportunistic retention, without requiring another CRON job.
    if (random_int(1, 128) === 1) {
      $cleanup = $this->pdo->prepare('DELETE FROM public_request_limits WHERE bucket < ?');
      $cleanup->execute([time() - 172800]);
    }
    return $allowed;
  }
}
