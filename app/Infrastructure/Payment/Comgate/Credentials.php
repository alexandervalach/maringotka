<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment\Comgate;

use InvalidArgumentException;
use RuntimeException;

final readonly class Credentials
{
  public function __construct(
    public string $merchant,
    #[\SensitiveParameter] public string $secret,
    public bool $testMode,
  ) {
    if (preg_match('/\A[A-Za-z0-9._-]{1,64}\z/D', $merchant) !== 1) {
      throw new InvalidArgumentException('Invalid Comgate merchant identifier.');
    }

    if ($secret === '' || strlen($secret) > 512 || preg_match('/[\x00-\x1F\x7F]/', $secret) === 1) {
      throw new InvalidArgumentException('Invalid Comgate credential.');
    }
  }

  public static function fromEnvironment(): self
  {
    $merchant = getenv('COMGATE_MERCHANT');
    $secret = getenv('COMGATE_SECRET');
    $test = getenv('COMGATE_TEST_MODE');

    if (!is_string($merchant) || !is_string($secret) || !in_array($test, ['0', '1'], true)) {
      throw new RuntimeException('Comgate configuration is incomplete.');
    }

    try {
      return new self($merchant, $secret, $test === '1');
    } catch (InvalidArgumentException) {
      throw new RuntimeException('Comgate configuration is invalid.');
    }
  }
}
