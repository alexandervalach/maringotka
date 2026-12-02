<?php

declare(strict_types=1);

use App\Components\Mail\AdminNotificationEmailTemplate;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';
putenv('APP_BASE_URL=https://maringotkanazavadke.sk');

$booking = AdminNotificationEmailTemplate::booking([
  'booking_id' => 42,
  'event_type' => 'received',
  'guest_name' => 'Hosť',
  'guest_email' => 'guest@example.test',
  'guest_note' => '<script>alert(1)</script>',
  'arrival_date' => '2026-12-10',
  'departure_date' => '2026-12-12',
], ['Spolu: 250,00 €']);
Assert::contains('Žiadosť bola prijatá', $booking['subject']);
Assert::contains('guest@example.test', $booking['body']);
Assert::contains('250,00 €', $booking['body']);
Assert::contains('https://maringotkanazavadke.sk/admin/bookings/42', $booking['body']);
Assert::contains('Zobraziť rezerváciu', $booking['html']);
Assert::notContains('<script>', $booking['html']);

$order = AdminNotificationEmailTemplate::voucher([
  'order_id' => 17,
  'event_type' => 'ordered',
  'reference' => 'ABCDEF0123456789ABCDEF01',
  'customer_name' => 'Zákazník',
  'customer_email' => 'customer@example.test',
  'locale' => 'en',
  'created_at' => '2026-12-01T20:00:00+01:00',
  'price_cents' => 17500,
  'status' => 'pending',
  'document' => json_encode(['campaign_name' => 'Pobyt', 'nights' => 2,
    'includes_wellness' => true, 'includes_wine' => false], JSON_THROW_ON_ERROR),
]);
Assert::contains('Nová objednávka darčekového poukazu', $order['subject']);
Assert::contains('175,00 €', $order['body']);
Assert::contains('https://maringotkanazavadke.sk/admin/voucher-orders/17', $order['body']);
Assert::contains('Zobraziť objednávku', $order['html']);

putenv('APP_BASE_URL');
