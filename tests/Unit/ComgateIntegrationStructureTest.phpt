<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Router\RouterFactory;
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
