<?php

declare(strict_types=1);

use App\Infrastructure\Payment\Comgate\Credentials;
use App\Model\ComgateNotificationProcessor;
use App\Model\ComgatePaymentRepository;

if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit(1);
}

try {
  $configurator = require dirname(__DIR__) . '/app/bootstrap.php';
  $credentials = Credentials::fromEnvironment();
  $container = $configurator->createContainer();
  $payments = $container->getByType(ComgatePaymentRepository::class);
  $processor = $container->getByType(ComgateNotificationProcessor::class);
  $failed = 0;

  foreach ($payments->expiredUnidentifiedAttempts() as $id) {
    $payments->markCreationForReview($id);
  }

  foreach ($payments->dueTransactions($credentials->testMode) as $transactionId) {
    try {
      $processor->reconcileExpired($transactionId);
    } catch (Throwable $error) {
      $failed++;
      $payments->markUnresolvedForReview($transactionId);
      error_log('Comgate expiry check failed: ' . $error::class);
    } finally {
      $payments->touchUnresolvedTransaction($transactionId);
    }
  }

  exit($failed > 0 ? 1 : 0);
} catch (Throwable $error) {
  error_log('Comgate expiry worker failed: ' . $error::class);
  exit(1);
}
