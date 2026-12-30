<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Forms\BookingFormFactory;
use App\Forms\VoucherOrderFormFactory;
use App\Router\PublicRoutes;
use App\Router\RouterFactory;
use Contributte\Translation\Translator;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Nette\Neon\Neon;
use Tester\Assert;

$root = dirname(__DIR__, 2);
$configurator = require $root . '/app/bootstrap.php';
$translator = $configurator->createContainer()->getByType(Translator::class);

foreach (['sk', 'en'] as $locale) {
  foreach ([(new BookingFormFactory($translator))->create($locale),
    (new VoucherOrderFormFactory($translator))->createOrder($locale)] as $form) {
    foreach (['accept_terms', 'privacy_acknowledged'] as $name) {
      Assert::true(isset($form[$name]));
      Assert::true($form[$name]->isRequired());
      Assert::type(\Nette\Forms\Controls\Checkbox::class, $form[$name]);
    }
  }
}

$router = RouterFactory::createRouter();
foreach (['terms' => ['sk' => '/obchodne-podmienky', 'en' => '/en/terms-and-conditions'],
  'privacy' => ['sk' => '/ochrana-osobnych-udajov', 'en' => '/en/privacy-policy'],
  'paymentInformation' => ['sk' => '/platobne-informacie', 'en' => '/en/payment-information']] as $action => $paths) {
  Assert::same($paths, PublicRoutes::languageUrlsFor($action));
  foreach ($paths as $locale => $path) {
    $match = $router->match(new Request(new UrlScript('http://localhost' . $path, '/index.php')));
    Assert::type('array', $match);
    Assert::same('Legal', $match['presenter']);
    Assert::same($action, $match['action']);
    Assert::same($locale, $match['locale']);
  }
}

$sk = Neon::decodeFile($root . '/lang/messages.sk.neon');
$en = Neon::decodeFile($root . '/lang/messages.en.neon');
Assert::same(array_keys($sk), array_keys($en));
