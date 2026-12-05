<?php

declare(strict_types=1);

use App\Components\Mail\BookingUnpaidReminderEmailTemplate;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/bin/booking-unpaid-reminder-worker.php';

putenv('APP_BASE_URL=http://localhost:8080');

$booking = [
  'id' => 42,
  'guest_name' => 'Test Guest',
  'guest_email' => 'guest@example.test',
  'arrival_date' => '2026-12-17',
  'departure_date' => '2026-12-18',
  'created_at' => '2026-12-05 13:15:00+01',
  'price_total_cents' => 15000,
];
$content = BookingUnpaidReminderEmailTemplate::content($booking);
Assert::contains('R-000042', $content['subject']);
Assert::contains('150,00 €', $content['body']);
Assert::contains('2026000042', $content['body']);
Assert::contains('17.12.2026', $content['body']);
Assert::contains('Označiť ako zaplatenú', $content['html']);
Assert::contains('Zrušiť rezerváciu', $content['html']);
Assert::contains('http://localhost:8080/admin/bookings/42#booking-payment-heading', $content['html']);
Assert::contains('http://localhost:8080/admin/bookings/42#booking-cancellation', $content['html']);
Assert::notContains('automaticky zrušená', $content['body']);

$booking['guest_name'] = '<script>alert(1)</script>';
$html = BookingUnpaidReminderEmailTemplate::content($booking)['html'];
Assert::notContains('<script>', $html);
Assert::contains('&lt;script&gt;', $html);

$booking['price_total_cents'] = 0;
Assert::exception(static fn () => BookingUnpaidReminderEmailTemplate::content($booking), RuntimeException::class);

// The calendar-day test is anchored to Europe/Bratislava, not to check-in time.
Assert::contains("(CURRENT_TIMESTAMP AT TIME ZONE 'Europe/Bratislava')::date + 2", BOOKING_UNPAID_REMINDER_WHERE);
Assert::contains("b.status = 'confirmed'", BOOKING_UNPAID_REMINDER_WHERE);
Assert::contains("p.status = 'unpaid'", BOOKING_UNPAID_REMINDER_WHERE);
Assert::contains('NOT EXISTS', BOOKING_UNPAID_REMINDER_WHERE);

$source = file_get_contents(dirname(__DIR__, 2) . '/migrations/202612050001_booking_unpaid_reminders.sql');
Assert::type('string', $source);
Assert::contains('booking_id bigint PRIMARY KEY', $source);
Assert::contains('sent_at timestamptz NOT NULL', $source);

putenv('APP_BASE_URL');
