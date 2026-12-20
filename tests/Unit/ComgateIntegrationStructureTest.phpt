<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Router\RouterFactory;
use App\Router\PublicRoutes;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Tester\Assert;

$root = dirname(__DIR__, 2);
$router = file_get_contents($root . '/app/Router/RouterFactory.php');
$config = file_get_contents($root . '/config/common.neon');

Assert::contains("'comgate/webhook'", $router);
Assert::contains("'presenter' => 'ComgateWebhook'", $router);
Assert::contains('App\\Presenters\\ComgateWebhookPresenter', $config);
Assert::contains('App\\Model\\ComgateNotificationProcessor', $config);
Assert::contains('GuzzleHttp\\Client', $config);
Assert::false(is_file($root . '/www/comgate-notify.php'));
Assert::true(is_file($root . '/migrations/202612200001_comgate_observation_dedup.sql'));

$url = new UrlScript('http://localhost/comgate/webhook', '/index.php');
$match = RouterFactory::createRouter()->match(new Request($url));

Assert::type('array', $match);
Assert::same('ComgateWebhook', $match['presenter']);
Assert::same('default', $match['action']);

$reference = str_repeat('a', 48);
foreach (['sk', 'en'] as $locale) {
  $path = PublicRoutes::bookingPaymentPath($locale, $reference);
  $url = new UrlScript('https://example.invalid' . $path, '/index.php');
  $match = RouterFactory::createRouter()->match(new Request($url));
  Assert::type('array', $match);
  Assert::same('BookingPayment', $match['presenter']);
  Assert::same($locale, $match['locale']);
  Assert::same($reference, $match['reference']);
}
