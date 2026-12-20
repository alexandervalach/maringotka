<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Payment\Comgate\Credentials;
use App\Infrastructure\Payment\Comgate\Gateway;
use App\Infrastructure\Payment\Comgate\PaymentIntent;
use App\Router\PublicRoutes;
use RuntimeException;
use Throwable;

final readonly class OnlineBookingService
{
  public function __construct(
    private BookingRepository $bookings,
    private ComgatePaymentRepository $payments,
    private Gateway $gateway,
  ) {
  }

  public function enabled(): bool
  {
    return getenv('COMGATE_BOOKING_ENABLED') === '1';
  }

  /**
   * @param array{arrival_date: string, departure_date: string, guest_name: string, guest_email: string, guest_phone: string, guest_note: string} $values
   * @param array{arrival: string, departure: string, nights: int, items: list<array{code: string, quantity: int, unit_price_cents: int, total_cents: int, unit: string}>, accommodation_cents: int, extras_cents: int, total_cents: int} $quote
   */
  public function checkout(array $values, int $minimumNights, array $quote, string $locale): string
  {
    if (!$this->enabled() || getenv('COMGATE_WEBHOOK_ENABLED') !== '1') {
      throw new RuntimeException('Online booking is not configured.');
    }

    $credentials = Credentials::fromEnvironment();
    if ((getenv('APP_ENV') ?: 'production') === 'production' && $credentials->testMode) {
      throw new RuntimeException('Test checkout is disabled in production.');
    }

    $reference = bin2hex(random_bytes(24));
    $origin = getenv('COMGATE_PUBLIC_ORIGIN');
    if (!is_string($origin) || preg_match('~\Ahttps://[a-zA-Z0-9.-]+\z~D', $origin) !== 1) {
      throw new RuntimeException('Invalid online booking public origin.');
    }

    $returnUrl = $origin . PublicRoutes::bookingPaymentPath($locale, $reference);
    $intent = new PaymentIntent(
      $reference,
      $quote['total_cents'],
      trim($values['guest_email']),
      trim($values['guest_name']),
      'Maringotka',
      $locale,
      $returnUrl,
    );
    $attemptId = $this->bookings->requestOnline($values, $minimumNights, $quote, $intent, $credentials->testMode);

    try {
      $created = $this->gateway->createPayment($intent);
      $this->payments->attachTransaction($attemptId, $created['transactionId']);

      return $created['redirectUrl'];
    } catch (Throwable $error) {
      // Creation is not idempotent on the provider. Keep the dates blocked if its outcome is uncertain.
      error_log('Comgate checkout requires review for attempt ' . $attemptId . ': ' . $error::class);
      try {
        $this->payments->markCreationForReview($attemptId);
      } catch (Throwable $reviewError) {
        error_log('Comgate checkout review could not be recorded for attempt ' . $attemptId . ': ' . $reviewError::class);
      }

      return $returnUrl;
    }
  }
}
