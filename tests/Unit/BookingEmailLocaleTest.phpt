<?php

declare(strict_types=1);

use App\Components\Mail\BookingMailEnglishDefaults;
use App\Components\Mail\BookingCancellationEmailTemplate;
use App\Components\Mail\BookingConfirmationEmailTemplate;
use App\Components\Mail\BookingPaymentReceivedEmailTemplate;
use App\Helpers\BookingRequestEmailTemplate;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/bin/booking-mail-worker.php';

foreach (['received', 'confirmed', 'paid', 'cancelled'] as $event) {
  $template = BookingMailEnglishDefaults::forEvent($event);
  Assert::true(str_contains($template['subject'], '{{booking_id}}'));
  Assert::true(str_contains($template['body'], '{{booking_id}}'));
  Assert::true(str_contains($template['body'], '{{arrival}}'));
  Assert::true(str_contains($template['body'], '{{departure}}'));
  $validator = match ($event) {
    'received' => BookingRequestEmailTemplate::class,
    'confirmed' => BookingConfirmationEmailTemplate::class,
    'paid' => BookingPaymentReceivedEmailTemplate::class,
    'cancelled' => BookingCancellationEmailTemplate::class,
  };
  $validator::validate($template['subject'], $template['body']);
}

$quote = [
  'arrival' => '2026-12-10',
  'departure' => '2026-12-11',
  'nights' => 1,
  'items' => [[
    'code' => 'first_night',
    'quantity' => 1,
    'unit_price_cents' => 11500,
    'total_cents' => 11500,
    'unit' => 'night',
  ]],
  'accommodation_cents' => 11500,
  'extras_cents' => 0,
  'total_cents' => 11500,
];
$row = [
  'booking_id' => 42,
  'event_type' => 'received',
  'recipient_type' => 'guest',
  'locale' => 'en',
  'guest_name' => 'Test Guest',
  'guest_email' => 'guest@example.test',
  'guest_phone' => '',
  'guest_note' => '',
  'arrival_date' => '2026-12-10',
  'departure_date' => '2026-12-11',
  'price_quote' => json_encode($quote, JSON_THROW_ON_ERROR),
  'price_total_cents' => 11500,
];
$rendered = bookingMailContent($row, 'info@example.test', '', BookingMailEnglishDefaults::forEvent('received'));
Assert::contains('We received your request', $rendered['subject']);
Assert::contains('First night', $rendered['body']);
Assert::contains('Total: 115.00 €', $rendered['body']);
Assert::contains('10.12.2026', $rendered['body']);
Assert::notContains('Žiadosť', $rendered['body']);

$row['recipient_type'] = 'admin';
$adminMail = bookingMailContent($row);
Assert::contains('Žiadosť bola prijatá', $adminMail['subject']);
Assert::contains('Kontakt: guest@example.test', $adminMail['body']);
