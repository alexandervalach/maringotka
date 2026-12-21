<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Components\Mail\BookingStayEmailTemplate;
use Tester\Assert;

$booking = [
  'booking_id' => 42,
  'guest_name' => '<script>test</script>',
  'arrival_date' => '2027-04-04',
  'departure_date' => '2027-04-06',
  'old_arrival_date' => '2027-03-20',
  'old_departure_date' => '2027-03-22',
];

foreach (['sk', 'en'] as $locale) {
  $result = BookingStayEmailTemplate::content(
    'rescheduled', $booking, 'contact@example.test', '', '', null, $locale,
  );
  Assert::contains('R-000042', $result['subject']);
  foreach (['20.03.2027', '22.03.2027', '04.04.2027', '06.04.2027'] as $date) {
    Assert::contains($date, $result['body']);
  }
  Assert::contains('&lt;script&gt;', $result['html']);
  Assert::notContains('<script>', $result['html']);
  Assert::notContains('{{', $result['body']);

  $arrival = BookingStayEmailTemplate::content(
    'arrival', $booking, 'contact@example.test', '+421 900 000 000', '', null, $locale, '14:00', true,
  );
  Assert::contains('04.04.2027', $arrival['body']);
  Assert::contains('06.04.2027', $arrival['body']);
  Assert::contains('14:00', $arrival['body']);
  Assert::contains('11:00', $arrival['body']);
  $mapText = $locale === 'en' ? 'attached map' : 'Mapku s vysvetlivkami';
  Assert::contains($mapText, $arrival['body']);
  Assert::notContains('{{', $arrival['body']);

  $withoutMap = BookingStayEmailTemplate::content(
    'arrival', $booking, 'contact@example.test', '', '', null, $locale,
  );
  Assert::notContains($mapText, $withoutMap['body']);
}

Assert::same('14:00', BookingStayEmailTemplate::DEFAULT_CHECK_IN_TIME);
Assert::exception(static function (): void {
  BookingStayEmailTemplate::validateCheckInTime('24:00');
}, InvalidArgumentException::class);
Assert::exception(static function (): void {
  BookingStayEmailTemplate::validate('rescheduled', 'Test', '{{booking_id}} {{arrival}} {{departure}}');
}, InvalidArgumentException::class);
Assert::exception(static function (): void {
  BookingStayEmailTemplate::validate('arrival', 'Test', '{{booking_id}} {{arrival}} {{departure}} {{old_arrival}}');
}, InvalidArgumentException::class);
