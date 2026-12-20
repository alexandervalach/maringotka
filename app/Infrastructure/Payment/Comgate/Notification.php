<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment\Comgate;

use InvalidArgumentException;
use JsonException;

final readonly class Notification
{
  private function __construct(
    public string $transactionId,
    public string $reference,
    public int $amountCents,
    public bool $testMode,
    public string $status,
  ) {
  }

  public static function fromJson(#[\SensitiveParameter] string $body, #[\SensitiveParameter] Credentials $credentials): self
  {
    if ($body === '' || strlen($body) > 16_384) {
      throw new InvalidArgumentException('Invalid notification size.');
    }

    try {
      $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
      throw new InvalidArgumentException('Invalid notification format.');
    }

    if (!is_array($data) || array_is_list($data)
      || !is_string($data['merchant'] ?? null)
      || !is_string($data['secret'] ?? null)
      || !hash_equals($credentials->merchant, $data['merchant'])
      || !hash_equals($credentials->secret, $data['secret'])) {
      throw new InvalidArgumentException('Invalid notification authentication.');
    }

    $transactionId = $data['transId'] ?? null;
    $reference = $data['refId'] ?? null;
    $amount = $data['price'] ?? null;
    $test = $data['test'] ?? null;
    $status = $data['status'] ?? null;

    if (!is_string($transactionId) || preg_match('/\A[A-Za-z0-9-]{5,64}\z/D', $transactionId) !== 1
      || !is_string($reference) || preg_match('/\A[A-Za-z0-9._-]{1,48}\z/D', $reference) !== 1
      || !(is_int($amount) || (is_string($amount) && preg_match('/\A[0-9]+\z/D', $amount) === 1))
      || (string) $amount !== (string) (int) $amount
      || (int) $amount < 10 || (int) $amount > 4_000_000
      || ($data['curr'] ?? null) !== 'EUR'
      || !in_array($test, [true, false, 'true', 'false'], true)
      || !is_string($status) || !in_array($status, ['PAID', 'CANCELLED', 'AUTHORIZED'], true)) {
      throw new InvalidArgumentException('Invalid notification parameters.');
    }

    $testMode = $test === true || $test === 'true';
    if ($testMode !== $credentials->testMode) {
      throw new InvalidArgumentException('Notification environment mismatch.');
    }

    return new self($transactionId, $reference, (int) $amount, $testMode, $status);
  }

  public function matches(PaymentExpectation $expected): bool
  {
    return hash_equals($expected->transactionId, $this->transactionId)
      && hash_equals($expected->reference, $this->reference)
      && $expected->amountCents === $this->amountCents
      && $expected->test === $this->testMode;
  }
}
