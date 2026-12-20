<?php

declare(strict_types=1);

namespace App\Infrastructure\Payment\Comgate;

use GuzzleHttp\ClientInterface;
use JsonException;
use RuntimeException;
use Throwable;

final readonly class Client implements Gateway
{
  private const API_URL = 'https://payments.comgate.cz/v2.0';

  public function __construct(
    private ClientInterface $http,
    #[\SensitiveParameter] private ?Credentials $credentials = null,
  ) {
  }

  /**
   * @return array{transactionId: string, redirectUrl: string}
   */
  public function createPayment(#[\SensitiveParameter] PaymentIntent $payment): array
  {
    $data = $this->request('POST', '/payment.json', $payment->toCreatePayload($this->credentials()->testMode), 201);
    $transactionId = $data['transId'] ?? null;
    $redirectUrl = $data['redirect'] ?? null;

    if (!is_string($transactionId) || !self::validTransactionId($transactionId)
      || !is_string($redirectUrl) || !self::validRedirectUrl($redirectUrl)) {
      throw new RuntimeException('Invalid Comgate payment creation response.');
    }

    return ['transactionId' => $transactionId, 'redirectUrl' => $redirectUrl];
  }

  /**
   * @return array<string, mixed>
   */
  public function getStatus(string $transactionId): array
  {
    self::assertTransactionId($transactionId);

    return $this->request('GET', '/payment/transId/' . rawurlencode($transactionId) . '.json', null, 200);
  }

  public function cancelPending(string $transactionId): void
  {
    self::assertTransactionId($transactionId);
    $this->request('DELETE', '/payment/transId/' . rawurlencode($transactionId) . '.json', null, 200);
  }

  /**
   * @param array<string, bool|int|string>|null $payload
   * @return array<string, mixed>
   */
  private function request(string $method, string $path, #[\SensitiveParameter] ?array $payload, int $successCode): array
  {
    $credentials = $this->credentials();
    $options = [
      'headers' => [
        'Authorization' => 'Basic ' . base64_encode($credentials->merchant . ':' . $credentials->secret),
        'Accept' => 'application/json',
        'Content-Type' => 'application/json',
      ],
      'connect_timeout' => 3,
      'timeout' => 10,
      'allow_redirects' => false,
      'http_errors' => false,
      'verify' => true,
      'stream' => true,
      'read_timeout' => 3,
    ];

    if ($payload !== null) {
      $options['body'] = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    try {
      $response = $this->http->request($method, self::API_URL . $path, $options);
      $stream = $response->getBody();
      $body = '';
      $deadline = hrtime(true) + 10_000_000_000;

      while (strlen($body) <= 131_072) {
        if (hrtime(true) >= $deadline) {
          throw new RuntimeException('Comgate API response timed out.');
        }

        $chunk = $stream->read(min(8192, 131_073 - strlen($body)));
        $body .= $chunk;

        if ($stream->eof()) {
          break;
        }

        if ($chunk === '') {
          throw new RuntimeException('Incomplete Comgate API response.');
        }
      }
      
      $stream->close();
    } catch (Throwable) {
      throw new RuntimeException('Comgate API transport failed.');
    }

    if ($response->getStatusCode() !== $successCode || strlen($body) > 131_072) {
      throw new RuntimeException('Comgate API request was not accepted.');
    }

    try {
      $data = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
      throw new RuntimeException('Invalid Comgate API response.');
    }

    if (!is_array($data) || array_is_list($data) || ($data['code'] ?? null) !== 0) {
      throw new RuntimeException('Comgate API returned an unsuccessful response.');
    }

    $result = [];
    foreach ($data as $key => $value) {
      if (!is_string($key)) {
        throw new RuntimeException('Invalid Comgate API response fields.');
      }

      $result[$key] = $value;
    }

    return $result;
  }

  private function credentials(): Credentials
  {
    return $this->credentials ?? Credentials::fromEnvironment();
  }

  private static function assertTransactionId(string $transactionId): void
  {
    if (!self::validTransactionId($transactionId)) {
      throw new RuntimeException('Invalid Comgate transaction identifier.');
    }
  }

  private static function validTransactionId(string $transactionId): bool
  {
    return preg_match('/\A[A-Za-z0-9-]{5,64}\z/D', $transactionId) === 1;
  }

  private static function validRedirectUrl(string $url): bool
  {
    if (strlen($url) > 2048 || preg_match('/[\x00-\x20\x7F]/', $url) === 1 || str_contains($url, '\\')) {
      return false;
    }

    $parts = parse_url($url);
    if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https'
      || !is_string($parts['host'] ?? null) || isset($parts['user']) || isset($parts['pass'])
      || isset($parts['port']) || isset($parts['fragment'])) {
      return false;
    }

    $host = strtolower($parts['host']);

    return $host === 'payments.comgate.cz'
      || preg_match('/\Apay[1-6]\.comgate\.cz\z/D', $host) === 1;
  }
}
