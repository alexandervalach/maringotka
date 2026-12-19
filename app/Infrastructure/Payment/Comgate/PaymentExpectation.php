<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment\Comgate;

use InvalidArgumentException;

/** 
 * Local immutable snapshot
 * Payment attempt is loaded from the database and never from the webhook, as it is considered untrusted
 * */
final readonly class PaymentExpectation
{
  public function __construct(
    public string $transactionId,
    public string $reference,
    public int $amountCents,
    public bool $test,
  ) {
    if (preg_match('/\A[A-Za-z0-9-]{5,64}\z/D', $transactionId) !== 1) {
      throw new InvalidArgumentException('Invalid Comgate transaction identifier.');
    }
    if (preg_match('/\A[A-Za-z0-9._-]{1,48}\z/D', $reference) !== 1) {
      throw new InvalidArgumentException('Invalid payment reference.');
    }
    if ($amountCents < 10 || $amountCents > 4_000_000) {
      throw new InvalidArgumentException('Invalid expected payment amount.');
    }
  }
}
