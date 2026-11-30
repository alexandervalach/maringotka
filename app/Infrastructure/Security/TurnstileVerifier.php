<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use RuntimeException;

/** Turnstile Siteverify; fails closed for every public endpoint in production. */
final class TurnstileVerifier
{
  private const SITEVERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
  private const TEST_SECRETS = [
    '1x0000000000000000000000000000000AA',
    '2x0000000000000000000000000000000AA',
    '3x0000000000000000000000000000000AA',
  ];

  public function enabled(): bool
  {
    return getenv('TURNSTILE_ENABLED') === '1';
  }

  public function siteKey(): string
  {
    if (!$this->enabled()) {
      if ($this->production()) {
        throw new RuntimeException('Turnstile must be enabled in production.');
      }
      return '';
    }

    $siteKey = trim((string) (getenv('TURNSTILE_SITE_KEY') ?: ''));
    $secret = trim((string) (getenv('TURNSTILE_SECRET_KEY') ?: ''));
    if ($siteKey === '' || $secret === '') {
      throw new RuntimeException('Turnstile keys are missing.');
    }
    if ($this->production() && (
      str_starts_with($siteKey, '1x000000')
      || str_starts_with($siteKey, '2x000000')
      || str_starts_with($siteKey, '3x000000')
      || in_array($secret, self::TEST_SECRETS, true)
    )) {
      throw new RuntimeException('Turnstile testing credentials cannot be used in production.');
    }
    if ($this->production() && $this->allowedHosts() === []) {
      throw new RuntimeException('TURNSTILE_ALLOWED_HOSTS must be set in production.');
    }
    return $siteKey;
  }

  /**
   * @param string $token Untrusted token from client POST, single-use and short-lived.
   * @param string $action Widget action (contact_reveal, booking_submit, voucher_order).
   * @param string|null $ip Request's transport peer IP; never a spoofable header.
   */
  public function verify(string $token, string $action, ?string $ip): bool
  {
    if (!$this->enabled()) {
      return !$this->production(); // Development opt-out, never production bypass.
    }
    $this->siteKey(); // Ensure production is not misconfigured.

    if ($token === '' || strlen($token) > 2048) {
      return false;
    }
    $secret = (string) getenv('TURNSTILE_SECRET_KEY');
    $params = [
      'secret' => $secret,
      'response' => $token,
    ];
    if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
      $params['remoteip'] = $ip;
    }
    $context = stream_context_create([
      'http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
        'content' => http_build_query($params),
        'timeout' => 4,
        'ignore_errors' => true,
      ],
      'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $response = @file_get_contents(self::SITEVERIFY, false, $context);
    if ($response === false || strlen($response) > 8192) {
      return false;
    }
    $data = json_decode($response, true);
    if (!is_array($data)) {
      return false;
    }
    $testing = !$this->production() && in_array($secret, self::TEST_SECRETS, true);
    return self::responseIsValid($data, $action, $this->allowedHosts(), $testing);
  }

  /**
   * @param array<string, mixed> $data Decoded Cloudflare response.
   * @param list<string> $allowedHosts Hostname allowlist, independent of request Host header.
   */
  public static function responseIsValid(array $data, string $action, array $allowedHosts, bool $testing = false): bool
  {
    if (($data['success'] ?? null) !== true) {
      return false;
    }
    if ($testing) {
      // Official dummy secret returns example.com without action/cdata.
      return ($data['hostname'] ?? null) === 'example.com';
    }
    return is_string($data['hostname'] ?? null)
      && in_array($data['hostname'], $allowedHosts, true)
      && ($data['action'] ?? null) === $action;
  }

  /** @return list<string> */
  private function allowedHosts(): array
  {
    $raw = (string) (getenv('TURNSTILE_ALLOWED_HOSTS') ?: '');
    return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $host): bool => $host !== ''));
  }

  private function production(): bool
  {
    return (getenv('APP_ENV') ?: 'production') === 'production';
  }
}
