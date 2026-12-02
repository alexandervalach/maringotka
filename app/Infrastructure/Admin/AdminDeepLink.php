<?php

declare(strict_types=1);

namespace App\Infrastructure\Admin;

use RuntimeException;

/** Internal, non-editable links to individual admin records. */
final class AdminDeepLink
{
  /** Only record details can be a post-login destination. Never accept external URLs. */
  public static function returnTo(mixed $path): ?string
  {
    if (!is_string($path) || strlen($path) > 100) {
      return null;
    }

    return preg_match('~\A/admin/(?:bookings|voucher-orders)/[1-9][0-9]{0,17}\z~D', $path) === 1
      ? $path
      : null;
  }

  public static function booking(int $id): string
  {
    return self::absolute('/admin/bookings/' . self::positiveId($id));
  }

  public static function voucherOrder(int $id): string
  {
    return self::absolute('/admin/voucher-orders/' . self::positiveId($id));
  }

  private static function positiveId(int $id): int
  {
    if ($id < 1) {
      throw new RuntimeException('Invalid administrator record ID.');
    }
    return $id;
  }

  private static function absolute(string $path): string
  {
    $configured = getenv('APP_BASE_URL');
    $origin = is_string($configured) && trim($configured) !== ''
      ? rtrim(trim($configured), '/')
      : ((getenv('APP_ENV') ?: 'production') === 'production'
        ? 'https://maringotkanazavadke.sk'
        : 'http://localhost:8080');

    $parts = parse_url($origin);
    if (!is_array($parts)
      || !isset($parts['scheme'], $parts['host'])
      || !in_array($parts['scheme'], ['http', 'https'], true)
      || isset($parts['user']) || isset($parts['pass'])
      || isset($parts['query']) || isset($parts['fragment'])
      || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
      throw new RuntimeException('APP_BASE_URL must be an HTTP(S) origin without a path.');
    }

    if ($parts['scheme'] !== 'https'
      && !in_array(strtolower($parts['host']), ['localhost', '127.0.0.1'], true)) {
      throw new RuntimeException('External admin email links require HTTPS.');
    }

    return $origin . $path;
  }
}
