<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment\Comgate;

use InvalidArgumentException;

/**
 * Immutable, server-calculated input for a Comgate REST API payment.
 */
final readonly class PaymentIntent
{
  public function __construct(
    public string $reference,
    public int $amountCents,
    public string $payerEmail,
    public string $payerName,
    public string $label,
    public string $locale = 'sk',
    public ?string $returnUrl = null,
  ) {
    if (preg_match('/\A[A-Za-z0-9._-]{1,48}\z/D', $reference) !== 1) {
      throw new InvalidArgumentException('Invalid payment reference.');
    }

    // Comgate REST 2.0 supports EUR payments from €0.10 to €40,000.
    if ($amountCents < 10 || $amountCents > 4_000_000) {
      throw new InvalidArgumentException('Payment amount is out of Comgate EUR range.');
    }

    if (filter_var($payerEmail, FILTER_VALIDATE_EMAIL) === false || strlen($payerEmail) > 254) {
      throw new InvalidArgumentException('Invalid payer e-mail.');
    }

    if (trim($payerName) === '' || strlen($payerName) > 200 || preg_match('/[\x00-\x1F\x7F]/', $payerName) === 1) {
      throw new InvalidArgumentException('Invalid payer name.');
    }

    if ($label === '' || strlen($label) > 16 || preg_match('/[\x00-\x1F\x7F]/', $label) === 1) {
      throw new InvalidArgumentException('Invalid Comgate payment label.');
    }

    if (!in_array($locale, ['sk', 'en'], true)) {
      throw new InvalidArgumentException('Unsupported Comgate locale.');
    }

    if ($returnUrl !== null && (strlen($returnUrl) > 2048
      || !filter_var($returnUrl, FILTER_VALIDATE_URL)
      || parse_url($returnUrl, PHP_URL_SCHEME) !== 'https'
      || parse_url($returnUrl, PHP_URL_USER) !== null
      || parse_url($returnUrl, PHP_URL_PASS) !== null
      || parse_url($returnUrl, PHP_URL_FRAGMENT) !== null)) {
      throw new InvalidArgumentException('Invalid payment return URL.');
    }
  }

  /**
   * @return array<string, bool|int|string> Comgate REST payment creation fields.
   */
  public function toCreatePayload(bool $test): array
  {
    $payload = [
      'test' => $test,
      'country' => 'SK',
      'price' => $this->amountCents,
      'curr' => 'EUR',
      'label' => $this->label,
      'refId' => $this->reference,
      // Do not use ALL here: delayed bank transfers are incompatible with a short booking hold.
      'method' => 'CARD_ALL',
      'email' => $this->payerEmail,
      'fullName' => $this->payerName,
      'category' => 'OTHER', // Comgate category for services and gift vouchers.
      'lang' => $this->locale,
      'expirationTime' => '30m',
      'dynamicExpiration' => false,
      'chargeUnregulatedCardFees' => false,
      'enableApplePayGooglePay' => true,
    ];

    if ($this->returnUrl !== null) {
      $payload['url_paid'] = $this->returnUrl;
      $payload['url_cancelled'] = $this->returnUrl;
      $payload['url_pending'] = $this->returnUrl;
    }

    return $payload;
  }
}
