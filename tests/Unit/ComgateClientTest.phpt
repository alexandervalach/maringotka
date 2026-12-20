<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Infrastructure\Payment\Comgate\Client;
use App\Infrastructure\Payment\Comgate\Credentials;
use App\Infrastructure\Payment\Comgate\PaymentExpectation;
use App\Infrastructure\Payment\Comgate\PaymentIntent;
use App\Infrastructure\Payment\Comgate\StatusResponseGuard;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Tester\Assert;

$history = [];
$mock = new MockHandler([
  new Response(201, [], json_encode([
    'code' => 0,
    'transId' => 'AB12-CD34-EF56',
    'redirect' => 'https://pay1.comgate.cz/client/instructions/index?id=AB12-CD34-EF56',
  ], JSON_THROW_ON_ERROR)),
  new Response(200, [], json_encode([
    'code' => 0,
    'transId' => 'AB12-CD34-EF56',
    'refId' => 'reservation-10',
    'price' => '15900',
    'curr' => 'EUR',
    'test' => 'true',
    'status' => 'PAID',
  ], JSON_THROW_ON_ERROR)),
  new Response(200, [], '{"code":0,"message":"OK"}'),
  new Response(201, [], '{"code":0,"transId":"AB12-CD34-EF56","redirect":"https://evil.example/"}'),
  new Response(500, [], '{"code":1500}'),
  new Response(200, [], '{"code":1400}'),
  new Response(200, [], '<html>Not JSON</html>'),
  new Response(200, [], str_repeat('x', 131_073)),
  new Response(302, ['Location' => 'https://example.invalid/']),
]);

$handler = HandlerStack::create($mock);
$handler->push(Middleware::history($history));

$credentials = new Credentials('123456', 'test-credential-123456', true);
$client = new Client(new HttpClient(['handler' => $handler]), $credentials);
$payment = new PaymentIntent('reservation-10', 15_900, 'person@example.invalid', 'Test Person', 'Accommodation');

$created = $client->createPayment($payment);
Assert::same('AB12-CD34-EF56', $created['transactionId']);
Assert::same('POST', $history[0]['request']->getMethod());
Assert::false($history[0]['options']['allow_redirects']);
Assert::true($history[0]['options']['verify']);
Assert::same('https://payments.comgate.cz/v2.0/payment.json', (string) $history[0]['request']->getUri());
Assert::same('Basic ' . base64_encode('123456:test-credential-123456'), $history[0]['request']->getHeaderLine('Authorization'));
Assert::same(15_900, json_decode((string) $history[0]['request']->getBody(), true)['price']);

$status = $client->getStatus('AB12-CD34-EF56');
Assert::same('PAID', StatusResponseGuard::validate($status, new PaymentExpectation(
  'AB12-CD34-EF56', 'reservation-10', 15_900, true,
)));
Assert::same('GET', $history[1]['request']->getMethod());
Assert::same(
  'https://payments.comgate.cz/v2.0/payment/transId/AB12-CD34-EF56.json',
  (string) $history[1]['request']->getUri(),
);

$client->cancelPending('AB12-CD34-EF56');
Assert::same('DELETE', $history[2]['request']->getMethod());

Assert::exception(static fn () => $client->createPayment($payment), RuntimeException::class);
Assert::exception(static fn () => $client->getStatus('AB12-CD34-EF56'), RuntimeException::class);
for ($i = 0; $i < 4; $i++) {
  Assert::exception(static fn () => $client->getStatus('AB12-CD34-EF56'), RuntimeException::class);
}

Assert::same(9, count($history));
Assert::exception(static fn () => $client->getStatus('../unsafe'), RuntimeException::class);
Assert::same(9, count($history));
