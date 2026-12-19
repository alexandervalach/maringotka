<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment\Comgate;

use UnexpectedValueException;

/**
 * Strictly validates the merchant API status response against a local payment snapshot.
 * 
 * WARNING for developers not using their brains
 * CRITICAL: ONLY the response fetched by an authenticated server-to-server Comgate are processed
 * NEVER EVER pass webhook JSON or the customer's return URL data.
 */
final class StatusResponseGuard
{
  /**
   * @param array<string, mixed> $response Authenticated Comgate REST 2.0 status response.
   * @return 'PENDING'|'PAID'|'CANCELLED'|'AUTHORIZED'
   */
  public static function validate(array $response, PaymentExpectation $expected): string
  {
    if (($response['code'] ?? null) !== 0) {
      throw new UnexpectedValueException('Comgate status API returned a non-success result.');
    }

    if (!is_string($response['transId'] ?? null)
      || !hash_equals($expected->transactionId, $response['transId'])) {
      throw new UnexpectedValueException('Comgate transaction identifier mismatch.');
    }

    if (!is_string($response['refId'] ?? null)
      || !hash_equals($expected->reference, $response['refId'])) {
      throw new UnexpectedValueException('Comgate payment reference mismatch.');
    }

    $price = $response['price'] ?? null;
    if (!(is_int($price) || (is_string($price) && preg_match('/\A[0-9]+\z/D', $price) === 1))
      || (string) $price !== (string) $expected->amountCents) {
      throw new UnexpectedValueException('Comgate payment amount mismatch.');
    }

    if (($response['curr'] ?? null) !== 'EUR') {
      throw new UnexpectedValueException('Comgate payment currency mismatch.');
    }

    // Comgate documents test as the literal string 'true'/'false', but JSON 
    // integrations may also provide boolean true/false.
    // Both cases are tested
    $test = $response['test'] ?? null;
    if ($test !== true && $test !== false && $test !== 'true' && $test !== 'false') {
      throw new UnexpectedValueException('Unknown Comgate test mode.');
    }
    
    if (($test === true || $test === 'true') !== $expected->test) {
      throw new UnexpectedValueException('Comgate test/production mode mismatch.');
    }

    $status = $response['status'] ?? null;
    if (!is_string($status)) {
      throw new UnexpectedValueException('Missing Comgate payment status.');
    }

    $status = strtoupper($status);

    if (!in_array($status, ['PENDING', 'PAID', 'CANCELLED', 'AUTHORIZED'], true)) {
      throw new UnexpectedValueException('Unsupported Comgate payment status.');
    }

    return $status;
  }
}
