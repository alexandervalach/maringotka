<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Infrastructure\Payment\Comgate\Credentials;
use App\Infrastructure\Payment\Comgate\Notification;
use App\Infrastructure\Payment\Comgate\PaymentExpectation;
use Tester\Assert;

$credentials = new Credentials('123456', 'test-credential-123456', true);
$notification = [
  'merchant' => '123456',
  'secret' => 'test-credential-123456',
  'transId' => 'AB12-CD34-EF56',
  'refId' => 'reservation-10',
  'price' => '15900',
  'curr' => 'EUR',
  'test' => 'true',
  'status' => 'PAID',
];

$parsed = Notification::fromJson(json_encode($notification, JSON_THROW_ON_ERROR), $credentials);
Assert::true($parsed->matches(new PaymentExpectation('AB12-CD34-EF56', 'reservation-10', 15_900, true)));
Assert::false($parsed->matches(new PaymentExpectation('AB12-CD34-EF56', 'reservation-11', 15_900, true)));

foreach ([
  ['secret' => 'wrong-credential'],
  ['merchant' => '654321'],
  ['price' => '15901'],
  ['curr' => 'USD'],
  ['test' => 'false'],
  ['status' => 'UNKNOWN'],
  ['transId' => '../../etc'],
  ['refId' => '../invalid'],
] as $change) {
  $changed = array_replace($notification, $change);

  if ($change === ['price' => '15901']) {
    $wrongAmount = Notification::fromJson(json_encode($changed, JSON_THROW_ON_ERROR), $credentials);
    Assert::false($wrongAmount->matches(new PaymentExpectation('AB12-CD34-EF56', 'reservation-10', 15_900, true)));
    continue;
  }

  Assert::exception(
    static fn () => Notification::fromJson(json_encode($changed, JSON_THROW_ON_ERROR), $credentials),
    InvalidArgumentException::class,
  );
}

Assert::exception(static fn () => Notification::fromJson('', $credentials), InvalidArgumentException::class);
Assert::exception(static fn () => Notification::fromJson('not json', $credentials), InvalidArgumentException::class);
