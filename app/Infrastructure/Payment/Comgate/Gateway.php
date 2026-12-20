<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment\Comgate;

interface Gateway
{
  /** @return array{transactionId: string, redirectUrl: string} */
  public function createPayment(PaymentIntent $payment): array;

  /** @return array<string, mixed> */
  public function getStatus(string $transactionId): array;

  public function cancelPending(string $transactionId): void;
}
