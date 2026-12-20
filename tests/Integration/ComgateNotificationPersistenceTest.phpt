<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Payment\Comgate\Client;
use App\Infrastructure\Payment\Comgate\Credentials;
use App\Infrastructure\Payment\Comgate\PaymentExpectation;
use App\Model\ComgateNotificationProcessor;
use App\Model\ComgatePaymentRepository;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;
use Tester\Environment;

if (getenv('COMGATE_STAGE2_DB_TEST') !== '1') {
  Environment::skip('Set COMGATE_STAGE2_DB_TEST=1 to run PostgreSQL integration checks.');
}

$factory = new ConnectionFactory();
$pdo = $factory->create();
$pdo->beginTransaction();

$credentials = new Credentials('123456', 'test-credential-123456', true);

$environment = [
  'COMGATE_MERCHANT' => $credentials->merchant,
  'COMGATE_SECRET' => $credentials->secret,
  'COMGATE_TEST_MODE' => '1',
  'APP_ENV' => 'testing',
];

$originalEnvironment = [];

foreach ($environment as $key => $value) {
  $originalEnvironment[$key] = getenv($key);
  putenv($key . '=' . $value);
}

/** @return array{int, int, string, string} */
function comgateBookingFixture(PDO $pdo, string $arrival, string $departure): array
{
  $booking = $pdo->prepare(
    "INSERT INTO booking_requests (
      arrival_date, departure_date, guest_name, guest_email,
      status, cancellation_token_hash, price_quote, price_total_cents
    ) VALUES (
      :arrival, :departure, 'Test Comgate', 'test@example.invalid',
      'payment_pending', :token, '{}'::jsonb, 15900
    ) RETURNING id"
  );
  $booking->execute(['token' => bin2hex(random_bytes(32)), 'arrival' => $arrival, 'departure' => $departure]);
  $bookingId = (int) $booking->fetchColumn();
  $reference = bin2hex(random_bytes(24));

  $attempt = $pdo->prepare(
    "INSERT INTO payment_attempts (
      booking_id, merchant_reference, idempotency_key, amount_cents, is_test, expires_at
    ) VALUES (
      :booking, :reference, :idempotency, 15900, true, now() + interval '30 minutes'
    ) RETURNING id"
  );

  $attempt->execute([
    'booking' => $bookingId,
    'reference' => $reference,
    'idempotency' => bin2hex(random_bytes(32)),
  ]);

  $attemptId = (int) $attempt->fetchColumn();
  $transactionId = 'STAGE3-' . $attemptId . '-TEST';

  $pdo->prepare(
    "UPDATE payment_attempts SET status = 'pending', provider_trans_id = :transaction_id
    WHERE id = :id"
  )->execute(['transaction_id' => $transactionId, 'id' => $attemptId]);

  $pdo->prepare(
    "INSERT INTO booking_payment_holds (booking_id, payment_attempt_id, expires_at)
    SELECT booking_id, id, expires_at FROM payment_attempts WHERE id = :attempt"
  )->execute(['attempt' => $attemptId]);

  return [$bookingId, $attemptId, $reference, $transactionId];
}

try {
  [$bookingId, $attemptId, $reference, $transactionId] = comgateBookingFixture($pdo, '2999-07-01', '2999-07-03');
  $repository = new ComgatePaymentRepository($factory, $pdo);
  $expected = $repository->findExpectation($transactionId);
  Assert::type(PaymentExpectation::class, $expected);
  Assert::same($reference, $expected->reference);
  Assert::true($expected->test);

  $verified = [
    'code' => 0,
    'transId' => $transactionId,
    'refId' => $reference,
    'price' => '15900',
    'curr' => 'EUR',
    'test' => 'true',
    'status' => 'PAID',
  ];

  $wrongAmount = array_replace($verified, ['price' => '15901']);
  $handler = new MockHandler([
    new Response(200, [], json_encode($wrongAmount, JSON_THROW_ON_ERROR)),
    new Response(200, [], json_encode($verified, JSON_THROW_ON_ERROR)),
    new Response(200, [], json_encode($verified, JSON_THROW_ON_ERROR)),
  ]);
  $client = new Client(new HttpClient(['handler' => HandlerStack::create($handler)]), $credentials);
  $processor = new ComgateNotificationProcessor($client, $repository);

  $notification = array_replace($verified, [
    'merchant' => $credentials->merchant,
    'secret' => $credentials->secret,
    'status' => 'CANCELLED',
  ]);
  $rawJson = json_encode($notification, JSON_THROW_ON_ERROR);

  Assert::exception(
    static fn () => $processor->process(json_encode(
      array_replace($notification, ['secret' => 'invalid']),
      JSON_THROW_ON_ERROR,
    )),
    InvalidArgumentException::class,
  );
  Assert::same(3, count($handler));

  Assert::exception(static fn () => $processor->process($rawJson), UnexpectedValueException::class);
  Assert::same(2, count($handler));

  $processor->process($rawJson);
  $processor->process($rawJson);
  Assert::same(0, count($handler));

  $statement = $pdo->prepare(
    "SELECT count(*) FROM payment_observations
    WHERE payment_attempt_id = :id AND source = 'webhook' AND verified_from_api
      AND observed_status = 'PAID'"
  );
  $statement->execute(['id' => $attemptId]);
  Assert::same(1, (int) $statement->fetchColumn());

  $statement = $pdo->prepare('SELECT count(*) FROM payment_observations WHERE payment_attempt_id = :id');
  $statement->execute(['id' => $attemptId]);
  Assert::same(1, (int) $statement->fetchColumn());

  $status = $pdo->prepare('SELECT status FROM booking_requests WHERE id = :id');
  $status->execute(['id' => $bookingId]);
  Assert::same('confirmed', $status->fetchColumn());

  $status = $pdo->prepare('SELECT status FROM payment_attempts WHERE id = :id');
  $status->execute(['id' => $attemptId]);
  Assert::same('paid', $status->fetchColumn());

  $hold = $pdo->prepare('SELECT status FROM booking_payment_holds WHERE payment_attempt_id = ?');
  $hold->execute([$attemptId]);
  Assert::same('consumed', $hold->fetchColumn());

  $ledger = $pdo->prepare('SELECT status FROM booking_payments WHERE booking_id = ?');
  $ledger->execute([$bookingId]);
  Assert::same('paid', $ledger->fetchColumn());

  $mail = $pdo->prepare("SELECT event_type || ':' || recipient_type FROM booking_mail_outbox WHERE booking_id = ? ORDER BY event_type, recipient_type");
  $mail->execute([$bookingId]);
  Assert::same(['confirmed:admin', 'confirmed:guest', 'paid:guest'], $mail->fetchAll(PDO::FETCH_COLUMN));

  [$closedBooking, $closedAttempt, $closedReference, $closedTransaction] = comgateBookingFixture($pdo, '2999-07-04', '2999-07-06');
  $closedExpected = $repository->findExpectation($closedTransaction);
  Assert::type(PaymentExpectation::class, $closedExpected);
  $pending = array_replace($verified, [
    'transId' => $closedTransaction,
    'refId' => $closedReference,
    'status' => 'PENDING',
  ]);

  $repository->recordVerified($closedExpected, $pending, 'PENDING', 'reconcile');
  $hold->execute([$closedAttempt]);
  Assert::same('active', $hold->fetchColumn());

  $cancelled = array_replace($pending, ['status' => 'CANCELLED']);
  $repository->recordVerified($closedExpected, $cancelled, 'CANCELLED', 'reconcile');
  $hold->execute([$closedAttempt]);
  Assert::same('released', $hold->fetchColumn());
  $status = $pdo->prepare('SELECT status FROM booking_requests WHERE id = ?');
  $status->execute([$closedBooking]);
  Assert::same('payment_expired', $status->fetchColumn());
  $ledger->execute([$closedBooking]);
  Assert::false($ledger->fetchColumn());
  $mail->execute([$closedBooking]);
  Assert::same([], $mail->fetchAll(PDO::FETCH_COLUMN));

  $pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');
} finally {
  foreach ($originalEnvironment as $key => $value) {
    putenv($value === false ? $key : $key . '=' . $value);
  }

  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
}
