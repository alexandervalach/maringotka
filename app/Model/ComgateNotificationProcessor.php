<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Payment\Comgate\Credentials;
use App\Infrastructure\Payment\Comgate\Gateway;
use App\Infrastructure\Payment\Comgate\Notification;
use App\Infrastructure\Payment\Comgate\StatusResponseGuard;
use InvalidArgumentException;
use RuntimeException;

final readonly class ComgateNotificationProcessor
{
  public function __construct(
    private Gateway $gateway,
    private ComgatePaymentRepository $payments,
  ) {
  }

  public function process(#[\SensitiveParameter] string $rawJson): void
  {
    $notification = Notification::fromJson($rawJson, Credentials::fromEnvironment());
    $expected = $this->payments->findExpectation($notification->transactionId);

    if ($expected === null) {
      throw new RuntimeException('Unknown payment transaction.');
    }

    if (!$notification->matches($expected)) {
      throw new InvalidArgumentException('Payment notification does not match local data.');
    }

    $response = $this->gateway->getStatus($expected->transactionId);
    $status = StatusResponseGuard::validate($response, $expected);

    $this->payments->recordVerified($expected, $response, $status);

    if (!in_array($status, ['PAID', 'CANCELLED'], true)) {
      throw new RuntimeException('Payment is not in a final state.');
    }
  }
}
