<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Components\Voucher\VoucherPdf;
use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Payment\Comgate\Client;
use App\Infrastructure\Payment\Comgate\Credentials;
use App\Infrastructure\Payment\Comgate\PaymentExpectation;
use App\Model\ComgateNotificationProcessor;
use App\Model\ComgatePaymentRepository;
use App\Model\GiftVoucherOrderFulfillment;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;
use Tester\Environment;

if (getenv('COMGATE_STAGE4_DB_TEST') !== '1') {
  Environment::skip('Set COMGATE_STAGE4_DB_TEST=1 to run PostgreSQL integration checks.');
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

/** @return array{orderId: int, reference: string, attemptId: int|null} */
function voucherFixture(PDO $pdo, int $campaignId, bool $online, int $snapshotPrice = 15900): array
{
  $reference = strtoupper(bin2hex(random_bytes(12)));
  $snapshot = [
    'campaign_name' => 'Pôvodný pobyt',
    'campaign_name_en' => 'Original stay',
    'price_cents' => $snapshotPrice,
    'nights' => 2,
    'validity_months' => 6,
    'includes_wellness' => true,
    'includes_wine' => false,
    'includes_breakfast' => false,
    'includes_romance' => false,
  ];
  $statement = $pdo->prepare(
    "INSERT INTO gift_voucher_orders (campaign_id, reference, customer_name, customer_email, locale, document, price_cents)
    VALUES (?, ?, 'Test Guest', 'test@example.invalid', 'en', CAST(? AS jsonb), 15900) RETURNING id"
  );
  $statement->execute([$campaignId, $reference, json_encode($snapshot, JSON_THROW_ON_ERROR)]);
  $orderId = (int) $statement->fetchColumn();
  $attemptId = null;

  if ($online) {
    $statement = $pdo->prepare(
      "INSERT INTO payment_attempts (voucher_order_id, merchant_reference, idempotency_key, amount_cents, is_test, expires_at)
      VALUES (?, ?, ?, 15900, true, now() + interval '30 minutes') RETURNING id"
    );
    $statement->execute([$orderId, $reference, bin2hex(random_bytes(32))]);
    $attemptId = (int) $statement->fetchColumn();
  }

  return ['orderId' => $orderId, 'reference' => $reference, 'attemptId' => $attemptId];
}

/** @return array<string, mixed> */
function voucherStatusResponse(string $reference, string $transaction, string $status): array
{
  return [
    'code' => 0,
    'transId' => $transaction,
    'refId' => $reference,
    'price' => '15900',
    'curr' => 'EUR',
    'test' => 'true',
    'status' => $status,
  ];
}

/** @return array<string, mixed> */
function voucherOrderState(PDO $pdo, int $id): array
{
  $statement = $pdo->prepare('SELECT status, voucher_id, paid_at FROM gift_voucher_orders WHERE id = ?');
  $statement->execute([$id]);
  $row = $statement->fetch(PDO::FETCH_ASSOC);
  Assert::type('array', $row);
  return $row;
}

/** @return list<string> */
function voucherMailEvents(PDO $pdo, int $id): array
{
  $statement = $pdo->prepare(
    "SELECT event_type || ':' || recipient_type FROM gift_voucher_mail_outbox WHERE order_id = ? ORDER BY event_type, recipient_type"
  );
  $statement->execute([$id]);
  return array_values(array_map(static fn (mixed $value): string => (string) $value, $statement->fetchAll(PDO::FETCH_COLUMN)));
}

try {
  $campaign = $pdo->prepare(
    "INSERT INTO voucher_campaigns (name, price_cents, nights, validity_months, is_active)
    VALUES ('Test campaign', 15900, 2, 6, true) RETURNING id"
  );
  $campaign->execute();
  $campaignId = (int) $campaign->fetchColumn();
  $repository = new ComgatePaymentRepository($factory, $pdo);
  $order = voucherFixture($pdo, $campaignId, true);
  $orderId = $order['orderId'];
  $attemptId = (int) $order['attemptId'];
  $transaction = 'STAGE4-' . $attemptId . '-TEST';

  $repository->attachTransaction($attemptId, $transaction);
  $expected = $repository->findExpectation($transaction);
  Assert::type(PaymentExpectation::class, $expected);
  Assert::same($order['reference'], $expected->reference);
  Assert::same('pending', voucherOrderState($pdo, $orderId)['status']);
  Assert::null(voucherOrderState($pdo, $orderId)['voucher_id']);
  Assert::same([], voucherMailEvents($pdo, $orderId));
  Assert::exception(static fn () => GiftVoucherOrderFulfillment::issue($pdo, $orderId, null), DomainException::class);

  // Later campaign edits must not change the voucher already ordered.
  $pdo->prepare("UPDATE voucher_campaigns SET name = 'Changed campaign', price_cents = 19900, nights = 3 WHERE id = ?")
    ->execute([$campaignId]);

  $verified = voucherStatusResponse($order['reference'], $transaction, 'PAID');
  $wrongAmount = array_replace($verified, ['price' => '15901']);
  $pending = array_replace($verified, ['status' => 'PENDING']);
  $handler = new MockHandler([
    new Response(200, [], json_encode($wrongAmount, JSON_THROW_ON_ERROR)),
    new Response(200, [], json_encode($pending, JSON_THROW_ON_ERROR)),
    new Response(200, [], json_encode($verified, JSON_THROW_ON_ERROR)),
    new Response(200, [], json_encode($verified, JSON_THROW_ON_ERROR)),
  ]);
  $client = new Client(new HttpClient(['handler' => HandlerStack::create($handler)]), $credentials);
  $processor = new ComgateNotificationProcessor($client, $repository);
  $notification = array_replace($verified, [
    'merchant' => $credentials->merchant,
    'secret' => $credentials->secret,
  ]);
  $rawJson = json_encode($notification, JSON_THROW_ON_ERROR);

  Assert::exception(
    static fn () => $processor->process(json_encode(array_replace($notification, ['secret' => 'invalid']), JSON_THROW_ON_ERROR)),
    InvalidArgumentException::class,
  );
  Assert::same(4, count($handler));
  Assert::exception(static fn () => $processor->process($rawJson), UnexpectedValueException::class);
  Assert::exception(static fn () => $processor->process($rawJson), RuntimeException::class);
  Assert::null(voucherOrderState($pdo, $orderId)['voucher_id']);
  Assert::same([], voucherMailEvents($pdo, $orderId));

  $processor->process($rawJson);
  $paid = voucherOrderState($pdo, $orderId);
  Assert::same('paid', $paid['status']);
  Assert::true($paid['paid_at'] !== null);
  $voucherId = (int) $paid['voucher_id'];
  Assert::true($voucherId > 0);
  $processor->process($rawJson);
  Assert::same(0, count($handler));
  Assert::same($voucherId, (int) voucherOrderState($pdo, $orderId)['voucher_id']);
  Assert::same(['paid:admin', 'paid:guest'], voucherMailEvents($pdo, $orderId));

  $count = $pdo->prepare("SELECT count(*) FROM payment_observations WHERE payment_attempt_id = ? AND observed_status = 'PAID'");
  $count->execute([$attemptId]);
  Assert::same(1, (int) $count->fetchColumn());

  $voucher = $pdo->prepare('SELECT document, short_code, status FROM gift_vouchers WHERE id = ?');
  $voucher->execute([$voucherId]);
  $record = $voucher->fetch(PDO::FETCH_ASSOC);
  Assert::type('array', $record);
  Assert::same('active', $record['status']);
  Assert::true(preg_match('/^[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{8}$/D', (string) $record['short_code']) === 1);
  $document = json_decode((string) $record['document'], true, 512, JSON_THROW_ON_ERROR);
  Assert::type('array', $document);
  Assert::same('Pôvodný pobyt', $document['name']);
  Assert::same(15900, $document['price_cents']);
  Assert::same(2, $document['nights']);
  Assert::true($document['includes_wellness']);
  $document['short_code'] = $record['short_code'];
  Assert::contains((string) $record['short_code'], (new VoucherPdf())->html($document));

  // Cancellation cannot create a voucher; pending/review remains unissued.
  $closed = voucherFixture($pdo, $campaignId, true);
  $closedTransaction = 'STAGE4-' . $closed['attemptId'] . '-TEST';
  $repository->attachTransaction((int) $closed['attemptId'], $closedTransaction);
  $closedExpected = $repository->findExpectation($closedTransaction);
  Assert::type(PaymentExpectation::class, $closedExpected);
  $repository->recordVerified($closedExpected, voucherStatusResponse($closed['reference'], $closedTransaction, 'AUTHORIZED'), 'AUTHORIZED', 'reconcile');
  Assert::null(voucherOrderState($pdo, $closed['orderId'])['voucher_id']);
  $repository->recordVerified($closedExpected, voucherStatusResponse($closed['reference'], $closedTransaction, 'CANCELLED'), 'CANCELLED', 'reconcile');
  Assert::same('cancelled', voucherOrderState($pdo, $closed['orderId'])['status']);
  Assert::null(voucherOrderState($pdo, $closed['orderId'])['voucher_id']);
  Assert::same([], voucherMailEvents($pdo, $closed['orderId']));

  // Test transactions must never issue an active production voucher.
  $testOrder = voucherFixture($pdo, $campaignId, true);
  $testTransaction = 'STAGE4-' . $testOrder['attemptId'] . '-TEST';
  $repository->attachTransaction((int) $testOrder['attemptId'], $testTransaction);
  $testExpected = $repository->findExpectation($testTransaction);
  Assert::type(PaymentExpectation::class, $testExpected);
  putenv('APP_ENV=production');
  Assert::exception(
    static fn () => $repository->recordVerified($testExpected, voucherStatusResponse($testOrder['reference'], $testTransaction, 'PAID'), 'PAID'),
    RuntimeException::class,
  );
  putenv('APP_ENV=testing');
  Assert::null(voucherOrderState($pdo, $testOrder['orderId'])['voucher_id']);
  Assert::same([], voucherMailEvents($pdo, $testOrder['orderId']));

  // Failure while issuing the voucher rolls back verification and the payment state.
  $invalid = voucherFixture($pdo, $campaignId, true, 15800);
  $invalidTransaction = 'STAGE4-' . $invalid['attemptId'] . '-TEST';
  $repository->attachTransaction((int) $invalid['attemptId'], $invalidTransaction);
  $invalidExpected = $repository->findExpectation($invalidTransaction);
  Assert::type(PaymentExpectation::class, $invalidExpected);
  Assert::exception(
    static fn () => $repository->recordVerified($invalidExpected, voucherStatusResponse($invalid['reference'], $invalidTransaction, 'PAID'), 'PAID'),
    DomainException::class,
  );
  Assert::same('pending', voucherOrderState($pdo, $invalid['orderId'])['status']);
  Assert::null(voucherOrderState($pdo, $invalid['orderId'])['voucher_id']);
  $count->execute([(int) $invalid['attemptId']]);
  Assert::same(0, (int) $count->fetchColumn());
  Assert::same([], voucherMailEvents($pdo, $invalid['orderId']));

  // The legacy administrator-confirmed workflow still produces one voucher and both paid events.
  $manual = voucherFixture($pdo, $campaignId, false);
  GiftVoucherOrderFulfillment::issue($pdo, $manual['orderId'], null);
  $manualId = (int) voucherOrderState($pdo, $manual['orderId'])['voucher_id'];
  GiftVoucherOrderFulfillment::issue($pdo, $manual['orderId'], null);
  Assert::true($manualId > 0);
  Assert::same($manualId, (int) voucherOrderState($pdo, $manual['orderId'])['voucher_id']);
  Assert::same(['paid:admin', 'paid:guest'], voucherMailEvents($pdo, $manual['orderId']));

  $pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');
} finally {
  foreach ($originalEnvironment as $key => $value) {
    putenv($value === false ? $key : $key . '=' . $value);
  }

  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
}
