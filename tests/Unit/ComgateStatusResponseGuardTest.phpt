<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Infrastructure\Payment\Comgate\PaymentExpectation;
use App\Infrastructure\Payment\Comgate\StatusResponseGuard;
use Tester\Assert;

$expected = new PaymentExpectation('AB12-CD34-EF56', 'booking-42-attempt-1', 25000, true);
$response = [
  'code' => 0,
  'transId' => 'AB12-CD34-EF56',
  'refId' => 'booking-42-attempt-1',
  'price' => '25000',
  'curr' => 'EUR',
  'test' => 'true',
  'status' => 'PAID',
];

Assert::same('PAID', StatusResponseGuard::validate($response, $expected));

foreach (['PENDING', 'CANCELLED', 'AUTHORIZED'] as $status) {
  Assert::same($status, StatusResponseGuard::validate(array_replace($response, ['status' => $status]), $expected));
}

foreach (
  [
    ['price' => '24999'], ['price' => 250.00], ['curr' => 'CZK'],
    ['refId' => 'another-payment'], ['transId' => 'AAAA-BBBB-CCCC'],
    ['test' => 'false'], ['code' => 1400], ['status' => 'UNKNOWN'],
  ] as $invalid
) {
  Assert::exception(
    static fn () => StatusResponseGuard::validate(array_replace($response, $invalid), $expected),
    UnexpectedValueException::class,
  );
}
