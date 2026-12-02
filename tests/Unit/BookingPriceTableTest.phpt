<?php

declare(strict_types=1);

use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';
require_once dirname(__DIR__, 2) . '/bin/booking-mail-worker.php';

$quote = [
  'arrival' => '2026-12-10',
  'departure' => '2026-12-12',
  'nights' => 2,
  'items' => [
    ['code' => 'first_night', 'quantity' => 1, 'unit_price_cents' => 12000, 'total_cents' => 12000],
    ['code' => 'additional_night', 'quantity' => 1, 'unit_price_cents' => 11000, 'total_cents' => 11000],
  ],
  'total_cents' => 23000,
];
$row = [
  'booking_id' => 42,
  'event_type' => 'received',
  'recipient_type' => 'guest',
  'locale' => 'sk',
  'guest_name' => 'Test',
  'guest_email' => 'test@example.test',
  'guest_phone' => '',
  'guest_note' => '',
  'arrival_date' => '2026-12-10',
  'departure_date' => '2026-12-12',
  'price_quote' => json_encode($quote, JSON_THROW_ON_ERROR),
  'price_total_cents' => 23000,
];
$guest = bookingMailContent($row);
Assert::contains('<table', $guest['html']);
Assert::contains('<strong>230,00 €</strong>', $guest['html']);
Assert::contains('Spolu: 230,00 €', $guest['body']);
Assert::contains('Prvá noc: 1 × 120,00 € = 120,00 €', $guest['body']);

$row['locale'] = 'en';
$english = bookingMailContent($row);
Assert::contains('<table', $english['html']);
Assert::contains('Total: 230.00 €', $english['body']);

$row['recipient_type'] = 'admin';
$admin = bookingMailContent($row);
Assert::contains('<table', $admin['html']);
Assert::contains('Spolu: 230,00 €', $admin['body']);

$row['price_total_cents'] = 123;
Assert::exception(static fn () => bookingMailContent($row), RuntimeException::class);
