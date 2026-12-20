<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Payment\Comgate\Credentials;
use App\Infrastructure\Payment\Comgate\Gateway;
use App\Router\PublicRoutes;
use RuntimeException;
use Throwable;

final readonly class OnlineVoucherService
{
  public function __construct(
    private GiftVoucherOrderRepository $orders,
    private ComgatePaymentRepository $payments,
    private Gateway $gateway,
  ) {
  }

  public function enabled(): bool
  {
    return getenv('COMGATE_VOUCHER_ENABLED') === '1';
  }

  /** @param array<string, mixed> $values */
  public function checkout(int $campaignId, array $values): string
  {
    if (!$this->enabled() || getenv('COMGATE_WEBHOOK_ENABLED') !== '1') {
      throw new RuntimeException('Online voucher checkout is not configured.');
    }

    $credentials = Credentials::fromEnvironment();
    if ((getenv('APP_ENV') ?: 'production') === 'production' && $credentials->testMode) {
      throw new RuntimeException('Test checkout is disabled in production.');
    }

    $origin = getenv('COMGATE_PUBLIC_ORIGIN');
    if (!is_string($origin) || preg_match('~\Ahttps://[a-zA-Z0-9.-]+\z~D', $origin) !== 1) {
      throw new RuntimeException('Invalid online voucher public origin.');
    }

    $order = $this->orders->requestOnline($campaignId, $values, $origin, $credentials->testMode);
    $intent = $order['intent'];
    $attemptId = $order['attemptId'];

    try {
      $created = $this->gateway->createPayment($intent);
      $this->payments->attachTransaction($attemptId, $created['transactionId']);

      return $created['redirectUrl'];
    } catch (Throwable $error) {
      // An interrupted create request must not be retried blindly.
      error_log('Comgate voucher checkout requires review for attempt ' . $attemptId . ': ' . $error::class);
      try {
        $this->payments->markCreationForReview($attemptId);
      } catch (Throwable $reviewError) {
        error_log('Comgate voucher review could not be recorded for attempt ' . $attemptId . ': ' . $reviewError::class);
      }

      return $origin . PublicRoutes::voucherOrderPath($intent->locale, $order['reference']);
    }
  }
}
