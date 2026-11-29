<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Model\BookingBlackoutRepository;
use App\Presenters\BasePresenter;
use App\Presenters\BookingBlackoutPresenter;
use App\Router\RouterFactory;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Tester\Assert;

Assert::true(is_subclass_of(BookingBlackoutPresenter::class, BasePresenter::class));
Assert::true(method_exists(BookingBlackoutRepository::class, 'add'));
Assert::true(method_exists(BookingBlackoutRepository::class, 'overlaps'));
Assert::true(method_exists(BookingBlackoutRepository::class, 'intervals'));

$router = RouterFactory::createRouter();
$match = $router->match(new Request(new UrlScript('http://localhost/admin/booking-blackouts', '/index.php')));
Assert::type('array', $match);
Assert::same('BookingBlackout', $match['presenter']);
Assert::same('default', $match['action']);

$sql = file_get_contents(dirname(__DIR__, 2) . '/migrations/202611290001_booking_blackouts.sql');
Assert::type('string', $sql);
Assert::contains('CREATE TABLE booking_blackouts', $sql);
Assert::contains('booking_requests_blocked_nights_guard', $sql);
Assert::contains('booking_blackouts_existing_requests_guard', $sql);
Assert::contains('pg_advisory_xact_lock(47810, 1)', $sql);
Assert::contains('daterange(start_date, end_date', $sql);
Assert::contains("NEW.status IN ('pending', 'confirmed')", $sql);
