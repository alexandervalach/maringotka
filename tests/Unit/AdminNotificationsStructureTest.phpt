<?php

declare(strict_types=1);

use App\Router\RouterFactory;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

$router = RouterFactory::createRouter();
foreach (['/admin/voucher-orders/17' => 'VoucherOrder', '/admin/bookings/42' => 'BookingManagement'] as $path => $presenter) {
  $matched = $router->match(new Request(new UrlScript('http://localhost' . $path, '/index.php')));
  Assert::type('array', $matched);
  Assert::same($presenter, $matched['presenter']);
}

$root = dirname(__DIR__, 2);
$migration = file_get_contents($root . '/migrations/202612010001_voucher_admin_notifications.sql');
Assert::contains('recipient_type', $migration);
Assert::contains('UNIQUE (order_id, event_type, recipient_type)', $migration);
$worker = file_get_contents($root . '/bin/voucher-mail-worker.php');
Assert::contains("$" . "event['recipient_type'] === 'admin'", $worker);
Assert::contains("$" . "event['locale'] === 'en'", $worker);
Assert::contains("$" . "mailer->send($" . "message)", $worker);
$login = file_get_contents($root . '/app/Presenters/templates/Admin/login.latte');
Assert::contains('{input returnTo}', $login);
