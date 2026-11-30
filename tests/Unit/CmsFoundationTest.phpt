<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use App\Forms\FormFactory;
use App\Model\Repository;
use App\Presenters\BasePresenter;
use Nette\Application\UI\Form;
use Nette\Database\Explorer;
use Tester\Assert;
use App\Infrastructure\Admin\AdminRememberToken;

$form = (new FormFactory())->create();
Assert::type(Form::class, $form);

$repository = new ReflectionClass(Repository::class);
Assert::true($repository->isAbstract());
Assert::same(Explorer::class, (string) $repository->getConstructor()?->getParameters()[0]->getType());
Assert::true($repository->hasMethod('findAll'));
Assert::true($repository->hasMethod('findBy'));
Assert::true($repository->hasMethod('findById'));

$base = new ReflectionClass(BasePresenter::class);

Assert::true($base->hasMethod('requireAdmin'));
Assert::true($base->hasMethod('injectAdminRememberToken'));

$method = $base->getMethod('injectAdminRememberToken');

Assert::same(
  AdminRememberToken::class,
  (string) $method->getParameters()[0]->getType(),
);