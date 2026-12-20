<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Database\ConnectionFactory;
use App\Infrastructure\Payment\Comgate\PaymentIntent;
use App\Router\PublicRoutes;
use DomainException;
use Nette\Database\Explorer;

/**
 * Stores customer voucher requests without issuing an active voucher code.
 */
final class GiftVoucherOrderRepository
{
  private readonly Explorer $database;

  public function __construct(private readonly ConnectionFactory $connections)
  {
    $this->database = $connections->createExplorer();
  }

  /**
   * Creates a pending order with a snapshot of the active campaign.
   *
   * @param array<string, mixed> $values
   * @return string Public, nonsequential order reference.
   */
  public function request(int $campaignId, array $values): string
  {
    return $this->createOrder($campaignId, $values, null, false)['reference'];
  }

  /**
   * @param array<string, mixed> $values
   * @return array{reference: string, attemptId: int, intent: PaymentIntent}
   */
  public function requestOnline(int $campaignId, array $values, string $origin, bool $test): array
  {
    $result = $this->createOrder($campaignId, $values, $origin, $test);
    if ($result['attemptId'] === null || $result['intent'] === null) {
      throw new \RuntimeException('Online voucher order was not initialized.');
    }

    return [
      'reference' => $result['reference'],
      'attemptId' => $result['attemptId'],
      'intent' => $result['intent'],
    ];
  }

  /**
   * @param array<string, mixed> $values
   * @return array{reference: string, attemptId: int|null, intent: PaymentIntent|null}
   */
  private function createOrder(int $campaignId, array $values, ?string $origin, bool $test): array
  {
    $name = trim((string) ($values['customer_name'] ?? ''));
    $email = trim((string) ($values['customer_email'] ?? ''));

    if ($name === '' || mb_strlen($name) > 200 || mb_strlen($email) > 254
      || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
      throw new DomainException('Vyplňte platné kontaktné údaje.');
    }

    $connection = $this->database->getConnection();
    $connection->beginTransaction();

    try {
      // Lock the campaign while checking availability and taking a price snapshot.
      $result = $this->database->query(
        'SELECT id FROM voucher_campaigns WHERE id = ? AND is_active = TRUE FOR SHARE',
        $campaignId,
      )->fetch();

      if (!$result) {
        throw new DomainException('Tento darčekový poukaz už nie je dostupný.');
      }

      $campaign = $this->database->table('voucher_campaigns')->get($campaignId);

      if ($campaign === null) {
        throw new DomainException('Tento darčekový poukaz už nie je dostupný.');
      }

      $document = [
        'campaign_name' => (string) $campaign['name'],
        'campaign_name_en' => (string) ($campaign['name_en'] ?? ''),
        'price_cents' => (int) $campaign['price_cents'],
        'nights' => (int) $campaign['nights'],
        'validity_months' => (int) $campaign['validity_months'],
        'includes_wellness' => self::isTrue($campaign['includes_wellness']),
        'includes_wine' => self::isTrue($campaign['includes_wine']),
        'includes_breakfast' => self::isTrue($campaign['includes_breakfast']),
        'includes_romance' => self::isTrue($campaign['includes_romance']),
      ];

      $reference = strtoupper(bin2hex(random_bytes(12)));
      $locale = ($values['locale'] ?? 'sk') === 'en' ? 'en' : 'sk';
      $intent = $origin === null ? null : new PaymentIntent(
        $reference,
        $document['price_cents'],
        $email,
        $name,
        'Maringotka',
        $locale,
        $origin . PublicRoutes::voucherOrderPath($locale, $reference),
      );
      $order = $this->database->table('gift_voucher_orders')->insert([
        'campaign_id' => $campaignId,
        'reference' => $reference,
        'customer_name' => $name,
        'customer_email' => $email,
        'locale' => $locale,
        'document' => json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        'price_cents' => $document['price_cents'],
        'status' => 'pending',
      ]);
      $attemptId = null;
      if ($intent !== null) {
        $attempt = $this->database->query(
          "INSERT INTO payment_attempts
            (voucher_order_id, merchant_reference, idempotency_key, amount_cents, is_test, expires_at)
          VALUES (?, ?, ?, ?, ?, now() + interval '30 minutes') RETURNING id",
          (int) $order['id'],
          $intent->reference,
          bin2hex(random_bytes(32)),
          $intent->amountCents,
          $test,
        )->fetch();

        if ($attempt === null) {
          throw new \RuntimeException('Cannot initialize voucher payment attempt.');
        }

        $attemptId = (int) $attempt['id'];
      } else {
        foreach (['guest', 'admin'] as $recipientType) {
          $this->database->table('gift_voucher_mail_outbox')->insert([
            'order_id' => (int) $order['id'],
            'event_type' => 'ordered',
            'recipient_type' => $recipientType,
          ]);
        }
      }

      $connection->commit();

      return ['reference' => $reference, 'attemptId' => $attemptId, 'intent' => $intent];
    } catch (\Throwable $error) {
      $connection->rollBack();

      throw $error;
    }
  }

  /**
   * Retrieve a minimal public confirmation without customer data.
   *
   * @return array{reference: string, status: string, payment_status: string|null}|null
   */
  public function publicConfirmation(string $reference): ?array
  {
    if (preg_match('/^[A-F0-9]{24}$/D', $reference) !== 1) {
      return null;
    }

    $order = $this->database->query(
      'SELECT o.reference, o.status, a.status AS payment_status FROM gift_voucher_orders o'
      . ' LEFT JOIN LATERAL (SELECT status FROM payment_attempts WHERE voucher_order_id = o.id ORDER BY id DESC LIMIT 1) a ON TRUE'
      . ' WHERE o.reference = ?',
      $reference,
    )->fetch();

    return $order === null ? null : [
      'reference' => (string) $order['reference'],
      'status' => (string) $order['status'],
      'payment_status' => $order['payment_status'] === null ? null : (string) $order['payment_status'],
    ];
  }

  /** @return array<string,mixed>|null Administrator-only order detail. */
  public function find(int $id): ?array
  {
    if ($id < 1) {
      return null;
    }
    $row = $this->database->query(
      self::orderWithPayment() . ' WHERE o.id = ?',
      $id,
    )->fetch();
    return $row === null ? null : iterator_to_array($row);
  }

  /**
   * List orders belonging to one campaign for authenticated administration.
   *
   * @return list<array<string, mixed>>
   */
  public function forCampaign(int $campaignId): array
  {
    $orders = [];

    foreach ($this->database->query(
      self::orderWithPayment() . ' WHERE o.campaign_id = ? ORDER BY o.id DESC',
      $campaignId,
    )->fetchAll() as $row) {
      $orders[] = iterator_to_array($row);
    }

    return $orders;
  }

  private static function orderWithPayment(): string
  {
    return 'SELECT o.*, a.status AS payment_status, a.provider_trans_id, a.is_test'
      . ' FROM gift_voucher_orders o LEFT JOIN LATERAL'
      . ' (SELECT status, provider_trans_id, is_test FROM payment_attempts'
      . ' WHERE voucher_order_id = o.id ORDER BY id DESC LIMIT 1) a ON TRUE';
  }

  /**
   * A numeric bank-transfer reference dedicated to voucher orders.
   */
  public static function variableSymbol(int $id): string
  {
    if ($id < 1 || $id > 999999999) {
      throw new DomainException('Číslo objednávky je mimo podporovaného rozsahu.');
    }

    return '6' . str_pad((string) $id, 9, '0', STR_PAD_LEFT);
  }

  /**
   * Mark payment exactly once and issue a voucher using the saved order snapshot.
   * The transaction protects against concurrent administrative submissions.
   */
  public function confirmPayment(int $orderId): void
  {
    $pdo = $this->connections->create();
    $pdo->beginTransaction();

    try {
      GiftVoucherOrderFulfillment::issue($pdo, $orderId, null);
      $pdo->commit();
    } catch (\Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }

      throw $error;
    }
  }

  private static function isTrue(mixed $value): bool
  {
    return in_array($value, [true, 1, '1', 't', 'true'], true);
  }
}
