<?php

declare(strict_types=1);

use App\Infrastructure\Admin\AdminDeepLink;
use Tester\Assert;

require dirname(__DIR__) . '/bootstrap.php';

Assert::same('/admin/bookings/42', AdminDeepLink::returnTo('/admin/bookings/42'));
Assert::same('/admin/voucher-orders/123', AdminDeepLink::returnTo('/admin/voucher-orders/123'));
foreach (['https://evil.test/admin/bookings/42', '//evil.test/admin/bookings/42', '/admin',
  '/admin/bookings', '/admin/bookings/0', '/admin/bookings/7?next=https://evil.test',
  '/admin/bookings/7/../../logout', '/admin/voucher-orders/1%2Flogout', '', null] as $path) {
  Assert::null(AdminDeepLink::returnTo($path));
}

putenv('APP_BASE_URL=http://localhost:8080');
Assert::same('http://localhost:8080/admin/bookings/42', AdminDeepLink::booking(42));
Assert::same('http://localhost:8080/admin/voucher-orders/123', AdminDeepLink::voucherOrder(123));
putenv('APP_BASE_URL=https://example.com');
Assert::same('https://example.com/admin/bookings/42', AdminDeepLink::booking(42));
putenv('APP_BASE_URL=https://example.com/unsafe');
Assert::exception(static fn () => AdminDeepLink::booking(42), RuntimeException::class);
putenv('APP_BASE_URL=http://evil.test');
Assert::exception(static fn () => AdminDeepLink::booking(42), RuntimeException::class);
putenv('APP_BASE_URL');
