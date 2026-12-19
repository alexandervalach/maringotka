<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Tester\Assert;

$root = dirname(__DIR__, 2);
$ledger = file_get_contents($root . '/migrations/202612190001_comgate_payment_foundation.sql');
$booking = file_get_contents($root . '/migrations/202612190002_comgate_booking_holds.sql');
Assert::type('string', $ledger);
Assert::type('string', $booking);

// Schema constraints protect exactly-one ownership and prevent live duplicate attempts.
Assert::contains('CREATE TABLE payment_attempts', $ledger);
Assert::contains('payment_attempts_one_order', $ledger);
Assert::contains('payment_attempts_booking_active_unique', $ledger);
Assert::contains('payment_attempts_voucher_active_unique', $ledger);
Assert::contains('booking_payment_holds_attempt_fk', $ledger);
Assert::contains('payment_attempt_guard', $ledger);
Assert::contains('payment_observations_paid_verified', $ledger);
Assert::notContains('CREATE EXTENSION', $ledger);

// Pending bookings hold the calendar and are never accidentally confirmed by an INSERT email.
Assert::contains("'payment_pending', 'payment_review'", $booking);
Assert::contains('booking_requests_no_active_overlap', $booking);
Assert::contains('comgate_check_new_holds_against_blackout', $booking);
Assert::contains('comgate_booking_invariants', $booking);
Assert::contains("IF NEW.status IN ('payment_pending', 'payment_review')", $booking);
Assert::contains("OLD.status IN ('payment_pending', 'payment_review') AND NEW.status = 'confirmed'", $booking);
Assert::notContains('CREATE OR REPLACE FUNCTION queue_booking_mail', $booking);
Assert::notContains('CREATE OR REPLACE FUNCTION booking_check_blackout', $booking);

// Stage 1 must not introduce network calls or touch public/admin form templates.
Assert::notContains('https://', $ledger . $booking);
Assert::notContains('SECRET', $ledger . $booking);
