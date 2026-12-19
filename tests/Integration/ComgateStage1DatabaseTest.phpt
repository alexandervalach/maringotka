<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Infrastructure\Database\ConnectionFactory;
use Tester\Assert;
use Tester\Environment;

// Explicit opt-in. Test writes only inside ONE transaction that is always rolled back.
if (getenv('COMGATE_STAGE1_DB_TEST') !== '1') {
    Environment::skip('Set COMGATE_STAGE1_DB_TEST=1 to run the rollback-only PostgreSQL test.');
}

$pdo = (new ConnectionFactory())->create();
$pdo->beginTransaction();

/** Assert an operation fails with the specified PostgreSQL SQLSTATE. */
function expectSqlstate(PDO $pdo, string $sql, string $sqlstate): void
{
    $pdo->exec('SAVEPOINT stage1_expected_error');
    try {
        $pdo->exec($sql);
        Assert::fail('Expected SQLSTATE ' . $sqlstate);
    } catch (PDOException $e) {
        Assert::same($sqlstate, (string) $e->getCode());
    } finally {
        $pdo->exec('ROLLBACK TO SAVEPOINT stage1_expected_error');
        $pdo->exec('RELEASE SAVEPOINT stage1_expected_error');
    }
}

try {
    // The test dates are deliberately far outside operational booking periods.
    $create = $pdo->prepare(
        'INSERT INTO booking_requests (
          arrival_date, departure_date, guest_name, guest_email,
          status, cancellation_token_hash, price_quote, price_total_cents
        ) VALUES (
          :arrival, :departure, :name, :email,
          :status, :token, CAST(:quote AS jsonb), 10000
        ) RETURNING id'
    );

    $create->execute([
        'arrival' => '2999-06-01', 'departure' => '2999-06-03',
        'name' => 'Stage 1 test', 'email' => 'stage1@example.invalid',
        'status' => 'payment_pending', 'token' => bin2hex(random_bytes(32)),
        'quote' => '{}',
    ]);

    $bookingId = (int) $create->fetchColumn();

    $mailCount = (int) $pdo->query(
        'SELECT COUNT(*) FROM booking_mail_outbox WHERE booking_id = ' . $bookingId
    )->fetchColumn();
    Assert::same(0, $mailCount); // No 'received' email before online payment.

    $attempt = $pdo->prepare(
        "INSERT INTO payment_attempts (
          booking_id, merchant_reference, idempotency_key,
          amount_cents, is_test, expires_at
        ) VALUES (:booking, :reference, :key, 10000, true, now() + interval '30 minutes')
        RETURNING id"
    );

    $attempt->execute([
        'booking' => $bookingId,
        'reference' => bin2hex(random_bytes(12)),
        'key' => bin2hex(random_bytes(32)),
    ]);

    $attemptId = (int) $attempt->fetchColumn();

    $hold = $pdo->prepare(
        "INSERT INTO booking_payment_holds (booking_id, payment_attempt_id, expires_at)
         VALUES (:booking, :attempt, now() + interval '30 minutes')"
    );
    $hold->execute(['booking' => $bookingId, 'attempt' => $attemptId]);

    // Database exclusion constraint prevents double-bookings during checkout.
    expectSqlstate(
        $pdo,
        "INSERT INTO booking_requests (
           arrival_date, departure_date, guest_name, guest_email,
           status, cancellation_token_hash
         ) VALUES (
           '2999-06-02', '2999-06-04', 'Overlap', 'overlap@example.invalid',
           'pending', '" . bin2hex(random_bytes(32)) . "'
         )",
        '23P01'
    );

    // Immutable snapshot protects against charging a cheaper amount than quoted.
    expectSqlstate(
        $pdo,
        'UPDATE booking_requests SET price_total_cents=9999 WHERE id=' . $bookingId,
        '23514'
    );

    // Administrators cannot close nights already held by a payment attempt.
    expectSqlstate(
        $pdo,
        "INSERT INTO booking_blackouts (start_date, end_date, reason)
         VALUES ('2999-06-02', '2999-06-04', 'Stage 1 overlap test')",
        '23P01'
    );

    // Unverified attempts must not produce confirmed reservations.
    // SET CONSTRAINTS checks the deferred cross-table invariant at this savepoint.
    expectSqlstate(
        $pdo,
        "UPDATE booking_requests SET status='confirmed' WHERE id=" . $bookingId
        . "; SET CONSTRAINTS comgate_booking_invariants_on_booking IMMEDIATE",
        '23514'
    );

    // Simulate the *already verified* payment inside one atomic transaction.
    // No HTTP, no SMTP, no Comgate request is made by this test.
    $pdo->prepare(
        "UPDATE payment_attempts SET status='pending', provider_trans_id='TEST-" . $attemptId . "'
         WHERE id=:attempt"
    )->execute(['attempt' => $attemptId]);

    $pdo->prepare(
        "UPDATE payment_attempts SET status='paid', paid_at=now() WHERE id=:attempt"
    )->execute(['attempt' => $attemptId]);

    $pdo->prepare(
        "INSERT INTO booking_payments (booking_id, status, paid_at)
         VALUES (:booking, 'paid', now())"
    )->execute(['booking' => $bookingId]);

    $pdo->prepare(
        "UPDATE booking_payment_holds SET status='consumed', resolved_at=now()
         WHERE booking_id=:booking"
    )->execute(['booking' => $bookingId]);
    
    $pdo->prepare(
        "UPDATE booking_requests SET status='confirmed' WHERE id=:booking"
    )->execute(['booking' => $bookingId]);

    // Deferred checks are evaluated explicitly without committing.
    $pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');
    Assert::same(
        1,
        (int) $pdo->query(
            "SELECT COUNT(*) FROM booking_mail_outbox
             WHERE booking_id=" . $bookingId . " AND event_type='confirmed' AND recipient_type='guest'"
        )->fetchColumn()
    );
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}
