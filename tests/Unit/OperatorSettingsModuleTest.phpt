<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Forms\OperatorSettingsFormFactory;
use App\Model\OperatorSettingsRepository;
use App\Model\Repository;
use App\Presenters\BasePresenter;
use App\Presenters\OperatorSettingsPresenter;
use App\Router\RouterFactory;
use Nette\Application\UI\Form;
use Nette\Http\Request;
use Nette\Http\UrlScript;
use Nette\Neon\Neon;
use Tester\Assert;

Assert::true(is_subclass_of(OperatorSettingsRepository::class, Repository::class));
Assert::true(is_subclass_of(OperatorSettingsPresenter::class, BasePresenter::class));

$form = (new OperatorSettingsFormFactory())->create();
Assert::type(Form::class, $form);
foreach (OperatorSettingsRepository::DEFAULTS as $field => $default) {
  Assert::same('', $default);
  Assert::true(isset($form[$field]));
  Assert::true($form[$field]->isRequired());
}
Assert::true(isset($form['save']));

$details = [
  'trade_name' => 'Testovací prevádzkovateľ',
  'registered_address' => 'Testovacia 1, 000 00 Testov',
  'ico' => '01234567',
  'responsible_person' => 'Testovacia osoba',
  'establishment' => 'Testovacia prevádzka',
  'establishment_address' => 'Testovacia 2, 000 00 Testov',
];

Assert::same($details, OperatorSettingsRepository::validateAndNormalize($details));
Assert::same($details, OperatorSettingsRepository::validateAndNormalize([
  ...$details,
  'trade_name' => ' Testovací prevádzkovateľ ',
  'ico' => '01 234 567',
  'unrelated' => 'not persisted',
]));
Assert::same($details, OperatorSettingsRepository::validateAndNormalize([
  ...$details,
  'ico' => "01\u{00A0}234\u{00A0}567",
]));

foreach ([
  OperatorSettingsRepository::DEFAULTS,
  ['trade_name' => 'Test'],
  [...$details, 'registered_address' => ''],
  [...$details, 'registered_address' => "\u{00A0}"],
  [...$details, 'trade_name' => str_repeat('ž', 201)],
  [...$details, 'establishment' => "Test\nPrevádzka"],
  [...$details, 'ico' => '1234567'],
  [...$details, 'ico' => '123456789'],
  [...$details, 'ico' => '01234A67'],
  [...$details, 'ico' => '012-34567'],
] as $invalid) {
  Assert::exception(
    static fn () => OperatorSettingsRepository::validateAndNormalize($invalid),
    InvalidArgumentException::class,
  );
}

$router = RouterFactory::createRouter();
$match = $router->match(new Request(new UrlScript('http://localhost/admin/operator-settings', '/index.php')));
Assert::type('array', $match);
Assert::same('OperatorSettings', $match['presenter']);
Assert::same('default', $match['action']);

$root = dirname(__DIR__, 2);
foreach (['sk', 'en'] as $locale) {
  $catalog = Neon::decodeFile($root . '/lang/messages.' . $locale . '.neon');
  Assert::type('array', $catalog);
  foreach (['tradeName', 'registeredAddress', 'ico', 'responsiblePerson', 'establishment', 'establishmentAddress'] as $field) {
    Assert::true(isset($catalog['legal.operator.' . $field . 'Label']));
    Assert::false(array_key_exists('legal.operator.' . $field, $catalog));
  }
  Assert::false(array_key_exists('legal.terms.operatorText', $catalog));
  Assert::false(array_key_exists('legal.privacy.controllerText', $catalog));
  Assert::true(isset($catalog['legal.operator.notConfigured']));
}

foreach (['terms', 'privacy'] as $page) {
  $template = (string) file_get_contents($root . '/app/Presenters/templates/Legal/' . $page . '.latte');
  Assert::contains("{include '_operator.latte', operator: ", $template);
}
$partial = (string) file_get_contents($root . '/app/Presenters/templates/Legal/_operator.latte');
foreach (OperatorSettingsRepository::DEFAULTS as $field => $_) {
  Assert::contains('{$operator[\'' . $field . '\']}', $partial);
}
