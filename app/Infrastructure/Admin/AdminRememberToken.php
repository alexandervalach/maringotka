<?php

declare(strict_types=1);

namespace App\Infrastructure\Admin;

use App\Infrastructure\Database\ConnectionFactory;
use Nette\Http\IRequest;
use Nette\Http\IResponse;
use Nette\Http\Session;
use PDO;
use Throwable;

/** Long-lived per-device admin login, independent of PHP session storage. */
final class AdminRememberToken
{
  private const COOKIE = 'maringotka_admin_remember';
  private const COOKIE_PATH = '/admin';
  private const SECTION = 'maringotka_admin_v2';
  private const VALIDITY_DAYS = 90;
  private const RENEW_AFTER_SECONDS = 86400;

  public function __construct(private readonly ConnectionFactory $connections)
  {
  }

  /** Called after credentials have been verified. */
  public function issue(IRequest $request, IResponse $response): void
  {
    $pdo = $this->connections->create();
    $selector = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));

    // Old or invalidated tokens never need to survive a fresh login.
    $pdo->exec(<<<'SQL'
      DELETE FROM admin_remember_tokens
      WHERE expires_at <= now()
         OR created_at < (SELECT password_changed_at FROM admin_account WHERE singleton_id = 1)
      SQL);
    $previousCookie = $request->getCookie(self::COOKIE);
    $previous = $previousCookie === null ? null : self::parseCookie($previousCookie);
    if ($previous !== null) {
      $remove = $pdo->prepare(<<<'SQL'
        DELETE FROM admin_remember_tokens
        WHERE selector = :selector
          AND (validator_hash = :hash OR previous_validator_hash = :hash)
        SQL);
      $remove->execute([
        'selector' => $previous[0],
        'hash' => self::hashValidator($previous[1]),
      ]);
    }
    $statement = $pdo->prepare(<<<'SQL'
      INSERT INTO admin_remember_tokens (selector, validator_hash, expires_at)
      VALUES (:selector, :hash, now() + INTERVAL '90 days')
      SQL);
    $statement->execute([
      'selector' => $selector,
      'hash' => self::hashValidator($validator),
    ]);
    $this->writeCookie($request, $response, $selector . '.' . $validator);
  }

  /** Silently restores PHP session and renews the persistent token daily. */
  public function authenticated(IRequest $request, IResponse $response, Session $session): bool
  {
    $section = $session->getSection(self::SECTION);
    $cookie = $request->getCookie(self::COOKIE);
    if ($cookie === null) {
      // Allows existing short-lived sessions during deployment, without issuing
      // a persistent token until the next successful password login.
      return $section->get('authenticated') === true;
    }

    $parts = self::parseCookie($cookie);
    if ($parts === null) {
      $this->reject($response, $session);
      return false;
    }
    [$selector, $validator] = $parts;

    $pdo = $this->connections->create();
    $newCookie = null;
    $authenticated = false;
    $pdo->beginTransaction();
    try {
      $statement = $pdo->prepare(<<<'SQL'
        SELECT t.validator_hash, t.previous_validator_hash,
               t.previous_valid_until, t.rotated_at
        FROM admin_remember_tokens t
        JOIN admin_account a ON a.singleton_id = 1
        WHERE t.selector = :selector
          AND t.expires_at > now()
          AND t.created_at >= a.password_changed_at
        FOR UPDATE OF t
        SQL);
      $statement->execute(['selector' => $selector]);
      /** @var array<string, mixed>|false $record */
      $record = $statement->fetch(PDO::FETCH_ASSOC);
      if ($record !== false) {
        $hash = self::hashValidator($validator);
        $primary = hash_equals((string) $record['validator_hash'], $hash);
        $previous = $record['previous_validator_hash'] !== null
          && $record['previous_valid_until'] !== null
          && strtotime((string) $record['previous_valid_until']) > time()
          && hash_equals((string) $record['previous_validator_hash'], $hash);
        $authenticated = $primary || $previous;

        if ($primary && strtotime((string) $record['rotated_at']) <= time() - self::RENEW_AFTER_SECONDS) {
          $nextValidator = bin2hex(random_bytes(32));
          $update = $pdo->prepare(<<<'SQL'
            UPDATE admin_remember_tokens
            SET previous_validator_hash = validator_hash,
                previous_valid_until = now() + INTERVAL '60 seconds',
                validator_hash = :hash,
                rotated_at = now(),
                expires_at = now() + INTERVAL '90 days'
            WHERE selector = :selector
            SQL);
          $update->execute([
            'hash' => self::hashValidator($nextValidator),
            'selector' => $selector,
          ]);
          $newCookie = $selector . '.' . $nextValidator;
        }
      }
      $pdo->commit();
    } catch (Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $error;
    }

    if (!$authenticated) {
      $this->reject($response, $session);
      return false;
    }

    if ($section->get('authenticated') !== true) {
      $session->regenerateId();
      $section->set('authenticated', true);
      $section->setExpiration('30 minutes');
    }
    if ($newCookie !== null) {
      $this->writeCookie($request, $response, $newCookie);
    }
    return true;
  }

  /** Invalidates only this browser/device, never other logged-in devices. */
  public function revoke(IRequest $request, IResponse $response, Session $session): void
  {
    $cookie = $request->getCookie(self::COOKIE);
    $parts = $cookie === null ? null : self::parseCookie($cookie);
    if ($parts !== null) {
      [$selector, $validator] = $parts;
      $hash = self::hashValidator($validator);
      $statement = $this->connections->create()->prepare(<<<'SQL'
        DELETE FROM admin_remember_tokens
        WHERE selector = :selector
          AND (validator_hash = :hash OR previous_validator_hash = :hash)
        SQL);
      $statement->execute(['selector' => $selector, 'hash' => $hash]);
    }
    $this->reject($response, $session);
  }

  /** @return array{string, string}|null */
  private static function parseCookie(string $cookie): ?array
  {
    if (preg_match('/\A([a-f0-9]{24})\.([a-f0-9]{64})\z/D', $cookie, $matches) !== 1) {
      return null;
    }
    return [$matches[1], $matches[2]];
  }

  private static function hashValidator(string $validator): string
  {
    return hash('sha256', $validator);
  }

  private function writeCookie(IRequest $request, IResponse $response, string $value): void
  {
    $response->setCookie(
      self::COOKIE,
      $value,
      self::VALIDITY_DAYS . ' days',
      self::COOKIE_PATH,
      null,
      $this->secureCookie($request),
      true
    );
  }

  private function secureCookie(IRequest $request): bool
  {
    // Local Docker works over plain HTTP; every non-localhost cookie is HTTPS-only.
    return !in_array(strtolower($request->getUrl()->getHost()), ['localhost', '127.0.0.1'], true);
  }

  private function reject(IResponse $response, Session $session): void
  {
    $session->getSection(self::SECTION)->remove('authenticated');
    $response->deleteCookie(self::COOKIE, self::COOKIE_PATH);
  }
}
