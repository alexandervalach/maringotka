<?php

declare(strict_types=1);

use App\Components\Mail\BookingCancellationEmailTemplate;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/bin/booking-mail-worker.php';

$booking = [
  'booking_id' => 42,
  'guest_name' => '<script>alert(1)</script>',
  'guest_email' => 'guest@example.test',
  'guest_phone' => null,
  'guest_note' => '',
  'arrival_date' => '2099-06-01',
  'departure_date' => '2099-06-03',
  'decision_reason' => 'Termín bol zrušený.',
  'event_type' => 'cancelled',
  'recipient_type' => 'guest',
  'price_quote' => null,
  'price_total_cents' => null,
];
$preview = BookingCancellationEmailTemplate::content($booking, ['Spolu: 115,00 €'], 'kontakt@example.test', '+421 900 000 000');
Assert::contains('R-000042', $preview['subject']);
Assert::contains('Termín bol zrušený.', $preview['body']);
Assert::contains('Plánovaný príchod:', $preview['body']);
Assert::contains('kontakt@example.test', $preview['body']);
Assert::contains('+421 900 000 000', $preview['body']);
Assert::notContains('<script>', $preview['html']);
Assert::contains('&lt;script&gt;', $preview['html']);

$custom = BookingCancellationEmailTemplate::defaults();
$custom['body'] = str_replace('Ďakujeme za pochopenie.', 'Ďakujeme za správu.', $custom['body']);
Assert::contains('Ďakujeme za správu.', BookingCancellationEmailTemplate::content($booking, [], '', '', $custom)['body']);
Assert::notContains('Telefón prevádzkovateľa:', BookingCancellationEmailTemplate::content($booking, [], '', '')['body']);
Assert::exception(static function (): void {
  BookingCancellationEmailTemplate::validate('Predmet', '{{booking_id}} {{arrival}} {{departure}} {{quote}}');
}, InvalidArgumentException::class);
Assert::exception(static function (): void {
  BookingCancellationEmailTemplate::validate("Predmet\r\nBcc: bad@example.test", '{{booking_id}} {{arrival}} {{departure}} {{reason}} {{quote}}');
}, InvalidArgumentException::class);
Assert::exception(static function (): void {
  BookingCancellationEmailTemplate::validate('Predmet', '{{booking_id}} {{arrival}} {{departure}} {{reason}} {{quote}} {{unknown}}');
}, InvalidArgumentException::class);

$message = bookingMailContent($booking, 'kontakt@example.test', '+421 900 000 000');
Assert::contains('bola zrušená.', $message['body']);
Assert::contains('Termín bol zrušený.', $message['body']);
Assert::contains('kontakt@example.test', $message['body']);
Assert::contains('+421 900 000 000', $message['body']);
Assert::notContains('Žiadosť ešte neznamená', $message['body']);
Assert::true(isset($message['html']));
$booking['recipient_type'] = 'admin';
$adminMessage = bookingMailContent($booking, 'kontakt@example.test');
Assert::notContains('**', $adminMessage['body']);
Assert::contains('Hosť:', $adminMessage['body']);
Assert::true(isset($adminMessage['html']));
Assert::contains('Zobraziť rezerváciu', $adminMessage['html']);
Assert::contains('/admin/bookings/42', $adminMessage['html']);
Assert::true($adminMessage['show_logo']);
