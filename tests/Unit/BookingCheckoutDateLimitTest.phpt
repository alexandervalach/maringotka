<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Model\BookingHorizonRepository;
use App\Model\BookingRepository;
use Tester\Assert;

$today = new DateTimeImmutable('today');
$arrival = $today->modify('+3 days')->format('Y-m-d');
$departure = $today->modify('+5 days')->format('Y-m-d');
$after = $today->modify('+6 days')->format('Y-m-d');

// A last bookable night includes the following morning's check-out.
$lastNight = $today->modify('+4 days')->format('Y-m-d');
$lastCheckout = BookingHorizonRepository::checkoutAfterLastNight($lastNight);
Assert::same($departure, $lastCheckout);
BookingRepository::validateStay($arrival, $departure, 1, $lastCheckout);

// An additional night beyond the limit is refused on the server.
Assert::exception(
  static fn () => BookingRepository::validateStay($arrival, $after, 1, $lastCheckout),
  InvalidArgumentException::class,
);

// Month and year rollover: June 30 permits check-out on July 1, not July 2.
Assert::same('2027-07-01', BookingHorizonRepository::checkoutAfterLastNight('2027-06-30'));
Assert::same('2028-01-01', BookingHorizonRepository::checkoutAfterLastNight('2027-12-31'));
Assert::same('2028-03-01', BookingHorizonRepository::checkoutAfterLastNight('2028-02-29'));

// Invalid date strings are refused before storage.
Assert::exception(
  static fn () => BookingHorizonRepository::validateDate('2027-02-29'),
  InvalidArgumentException::class,
);

Assert::same('2028-02-29', BookingHorizonRepository::validateDate('2028-02-29'));
