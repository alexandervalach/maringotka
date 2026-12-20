<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Forms\BookingFormFactory;
use App\Forms\VoucherOrderFormFactory;
use Contributte\Translation\Translator;
use Nette\Neon\Neon;
use Tester\Assert;

$root = dirname(__DIR__, 2);
$configurator = require $root . '/app/bootstrap.php';
$translator = $configurator->createContainer()->getByType(Translator::class);

// The same form factories use Contributte's locale-aware catalog for both locales.
foreach (['sk' => 'Meno a priezvisko', 'en' => 'Full name'] as $locale => $name) {
  $booking = (new BookingFormFactory($translator))->create($locale);
  Assert::contains($name, (string) $booking['guest_name']->getLabel());
  Assert::contains($locale === 'en' ? 'Send request' : 'Odoslať žiadosť',
    (string) $booking['send']->getControl());
  $online = (new BookingFormFactory($translator))->create($locale, true);
  Assert::contains($locale === 'en' ? 'Book and pay' : 'Rezervovať a zaplatiť', (string) $online['send']->getControl());
  $voucher = (new VoucherOrderFormFactory($translator))->createOrder($locale);
  Assert::contains($name, (string) $voucher['customer_name']->getLabel());
  $onlineVoucher = (new VoucherOrderFormFactory($translator))->createOrder($locale, true);
  Assert::contains($locale === 'en' ? 'Order and pay' : 'Objednať a zaplatiť', (string) $onlineVoucher['send']->getControl());
  Assert::same($locale, $translator->getLocale());
}

$sk = Neon::decodeFile($root . '/lang/messages.sk.neon');
$en = Neon::decodeFile($root . '/lang/messages.en.neon');
Assert::same(array_keys($sk), array_keys($en));

// PHP and the JS translation payload reference keys present in both catalogs.
foreach (['app/Presenters/BookingPresenter.php', 'app/Presenters/VoucherPresenter.php',
  'app/Forms/BookingFormFactory.php', 'app/Forms/VoucherOrderFormFactory.php'] as $file) {
  $source = file_get_contents($root . '/' . $file);
  Assert::type('string', $source);
  preg_match_all("/messages\.([a-zA-Z.]+)'/", $source, $matches);
  foreach ($matches[1] as $key) {
    // Dynamic suffixes are checked below.
    if (str_ends_with($key, '.')) {
      continue;
    }
    Assert::true(isset($sk[$key]), "$file: missing SK key $key");
    Assert::true(isset($en[$key]), "$file: missing EN key $key");
  }
}

$booking = file_get_contents($root . '/app/Presenters/BookingPresenter.php');
Assert::type('string', $booking);
preg_match('/\$messageKeys = \[(.*?)\];/s', $booking, $match);
preg_match_all("/'([a-zA-Z]+)'/", $match[1] ?? '', $keys);
foreach ($keys[1] as $key) {
  Assert::true(isset($sk['booking.js.' . $key]), "Missing SK JS message: $key");
  Assert::true(isset($en['booking.js.' . $key]), "Missing EN JS message: $key");
}

foreach (['booking-calendar.js', 'booking-voucher.js', 'booking-quote.js'] as $js) {
  $source = file_get_contents($root . '/www/assets/js/' . $js);
  Assert::type('string', $source);
  Assert::contains('dataset.messages', $source);
}
