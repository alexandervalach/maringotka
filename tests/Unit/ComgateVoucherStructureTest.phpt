<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Router\PublicRoutes;
use App\Router\RouterFactory;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Tester\Assert;

$reference = str_repeat('A', 24);
$router = RouterFactory::createRouter();

foreach (['sk' => '/darcekovy-poukaz/objednavka/', 'en' => '/en/gift-voucher/ordered/'] as $locale => $prefix) {
  $path = PublicRoutes::voucherOrderPath($locale, $reference);
  Assert::same($prefix . $reference, $path);
  $match = $router->match(new Request(new UrlScript('https://example.invalid' . $path, '/index.php')));
  Assert::type('array', $match);
  Assert::same('Voucher', $match['presenter']);
  Assert::same('ordered', $match['action']);
  Assert::same($locale, $match['locale']);
  Assert::same($reference, $match['reference']);
}

Assert::exception(static fn () => PublicRoutes::voucherOrderPath('sk', 'invalid'), InvalidArgumentException::class);
Assert::exception(static fn () => PublicRoutes::voucherOrderPath('de', $reference), InvalidArgumentException::class);

$root = dirname(__DIR__, 2);
$source = file_get_contents($root . '/app/Model/GiftVoucherOrderFulfillment.php');
Assert::type('string', $source);
Assert::contains("o.observed_status = 'PAID' AND o.verified_from_api = true", $source);
Assert::contains('ON CONFLICT (order_id, event_type, recipient_type) DO NOTHING', $source);
Assert::true(is_file($root . '/migrations/202612200003_comgate_voucher_checkout.sql'));
