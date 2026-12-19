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
