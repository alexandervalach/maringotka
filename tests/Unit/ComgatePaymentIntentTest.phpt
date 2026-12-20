<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Infrastructure\Payment\Comgate\PaymentIntent;
use Tester\Assert;

$intent = new PaymentIntent('booking-42-attempt-1', 25000, 'customer@example.com', 'Test Customer', 'Stay booking');
$payload = $intent->toCreatePayload(true);

Assert::same('CARD_ALL', $payload['method']);
Assert::same(25000, $payload['price']);
Assert::same('EUR', $payload['curr']);
Assert::same('30m', $payload['expirationTime']);
Assert::same(false, $payload['dynamicExpiration']);
Assert::same(true, $payload['test']);
Assert::same('OTHER', $payload['category']);
Assert::same('booking-42-attempt-1', $payload['refId']);

Assert::exception(static fn () => new PaymentIntent('x', 0, 'customer@example.com', 'Test Customer', 'Stay booking'), InvalidArgumentException::class);
Assert::exception(static fn () => new PaymentIntent('x', 25000, 'wrong-address', 'Test Customer', 'Stay booking'), InvalidArgumentException::class);
Assert::exception(static fn () => new PaymentIntent('x', 25000, 'customer@example.com', 'Test Customer', 'A label longer than sixteen chars'), InvalidArgumentException::class);
Assert::exception(static fn () => new PaymentIntent('x', 25000, 'customer@example.com', 'Test Customer', 'Stay booking', 'xx'), InvalidArgumentException::class);

$returnUrl = 'https://example.invalid/rezervacia/platba/' . str_repeat('a', 48);
$booking = new PaymentIntent(str_repeat('a', 48), 15900, 'customer@example.com', 'Test Customer', 'Maringotka', 'sk', $returnUrl);
$checkout = $booking->toCreatePayload(true);
foreach (['url_paid', 'url_cancelled', 'url_pending'] as $field) {
  Assert::same($returnUrl, $checkout[$field]);
}
Assert::exception(static fn () => new PaymentIntent('x', 15900, 'customer@example.com', 'Test Customer', 'Maringotka', 'sk', 'http://example.invalid'), InvalidArgumentException::class);
