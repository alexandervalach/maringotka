<?php

declare(strict_types=1);

namespace App\Model;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;

/**
 * Issues the existing voucher document and queues email in the caller's transaction.
 */
final class GiftVoucherOrderFulfillment
{
  /**
   * A null attempt ID denotes a manually paid bank-transfer order.
   * For Comgate, the caller must first persist the verified PAID observation and state.
   */
  public static function issue(PDO $pdo, int $orderId, ?int $paymentAttemptId): void
  {
    if (!$pdo->inTransaction()) {
      throw new DomainException('Voucher issuance requires a transaction.');
    }

    $statement = $pdo->prepare(
      'SELECT id, campaign_id, status, document, price_cents, voucher_id FROM gift_voucher_orders WHERE id = ? FOR UPDATE'
    );
    $statement->execute([$orderId]);
    $order = $statement->fetch(PDO::FETCH_ASSOC);

    if (!is_array($order)) {
      throw new DomainException('Objednávka neexistuje.');
    }

    if ($paymentAttemptId === null) {
      // Manual confirmation must never bypass the provider, even for an expired attempt.
      $check = $pdo->prepare('SELECT 1 FROM payment_attempts WHERE voucher_order_id = ? LIMIT 1');
      $check->execute([$orderId]);

      if ($check->fetchColumn() !== false) {
        throw new DomainException('Online platbu za poukaz musí overiť Comgate.');
      }
    } else {
      $check = $pdo->prepare(
        "SELECT 1 FROM payment_attempts a WHERE a.id = ? AND a.voucher_order_id = ?
        AND a.status = 'paid' AND a.amount_cents = ?
        AND EXISTS (SELECT 1 FROM payment_observations o WHERE o.payment_attempt_id = a.id
          AND o.observed_status = 'PAID' AND o.verified_from_api = true)"
      );
      $check->execute([$paymentAttemptId, $orderId, (int) $order['price_cents']]);

      if ($check->fetchColumn() === false) {
        throw new DomainException('Úhrada poukazu nebola overená.');
      }
    }

    if ($order['status'] === 'paid' && $order['voucher_id'] !== null) {
      return;
    }

    if ($order['status'] !== 'pending' || $order['voucher_id'] !== null) {
      throw new DomainException('Túto objednávku nie je možné označiť ako zaplatenú.');
    }

    $snapshot = $order['document'];
    $snapshot = is_string($snapshot) ? json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR) : $snapshot;

    if (!is_array($snapshot)) {
      throw new DomainException('Objednávka má neplatné údaje.');
    }

    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Bratislava'));
    $months = (int) ($snapshot['validity_months'] ?? 0);
    $nights = (int) ($snapshot['nights'] ?? 0);

    if ($months < 1 || $months > 36 || $nights < 1 || $nights > 30
      || (int) ($snapshot['price_cents'] ?? 0) !== (int) $order['price_cents']) {
      throw new DomainException('Neplatné údaje poukazu.');
    }

    $expiry = $now->add(new DateInterval('P' . $months . 'M'));
    $snapshot['name'] = (string) ($snapshot['campaign_name'] ?? '');
    $snapshot['name_en'] = (string) ($snapshot['campaign_name_en'] ?? '');
    $snapshot['issued_date'] = $now->format('Y-m-d');
    $snapshot['expires_date'] = $expiry->format('Y-m-d');
    $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    $voucherId = null;
    $insert = $pdo->prepare(
      "INSERT INTO gift_vouchers (campaign_id, code, short_code, document, expires_at, status)
      VALUES (?, ?, ?, CAST(? AS jsonb), ?, 'active') ON CONFLICT DO NOTHING RETURNING id"
    );

    for ($attempt = 0; $attempt < 12; $attempt++) {
      $code = implode('-', str_split(strtoupper(bin2hex(random_bytes(16))), 8));
      $alias = '';

      for ($i = 0; $i < 8; $i++) {
        $alias .= $alphabet[random_int(0, strlen($alphabet) - 1)];
      }

      $snapshot['code'] = $code;
      $insert->execute([
        (int) $order['campaign_id'],
        $code,
        $alias,
        json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        $expiry->format('Y-m-d'),
      ]);
      $id = $insert->fetchColumn();
      $insert->closeCursor();

      if ($id !== false) {
        $voucherId = (int) $id;
        break;
      }
    }

    if ($voucherId === null) {
      throw new DomainException('Nepodarilo sa vytvoriť jedinečný kód poukazu.');
    }

    $pdo->prepare(
      "UPDATE gift_voucher_orders SET status = 'paid', paid_at = now(), voucher_id = ? WHERE id = ?"
    )->execute([$voucherId, $orderId]);
    $pdo->prepare(
      "INSERT INTO gift_voucher_mail_outbox (order_id, event_type, recipient_type)
      VALUES (?, 'paid', 'guest'), (?, 'paid', 'admin')
      ON CONFLICT (order_id, event_type, recipient_type) DO NOTHING"
    )->execute([$orderId, $orderId]);
  }
}
