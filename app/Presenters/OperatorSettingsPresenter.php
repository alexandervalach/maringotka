<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Forms\OperatorSettingsFormFactory;
use App\Model\OperatorSettingsRepository;
use InvalidArgumentException;
use Nette\Application\UI\Form;

final class OperatorSettingsPresenter extends BasePresenter
{
  public function __construct(
    private readonly OperatorSettingsRepository $operatorSettings,
    private readonly OperatorSettingsFormFactory $forms,
  ) {
    parent::__construct();
  }

  protected function startup(): void
  {
    parent::startup();
    $this->requireAdmin();
  }

  public function actionDefault(): void
  {
    if ($this->getHttpRequest()->isMethod('GET')) {
      /** @var Form $form */
      $form = $this->getComponent('operatorForm');
      $form->setDefaults($this->operatorSettings->getDetails());
    }
  }

  public function renderDefault(): void
  {
    $this->template->add('configured', $this->operatorSettings->getPublicDetails() !== null);
  }

  protected function createComponentOperatorForm(): Form
  {
    $form = $this->forms->create();
    $form->onSuccess[] = function (Form $form): void {
      $values = $form->getValues('array');
      try {
        $this->operatorSettings->save([
          'trade_name' => (string) $values['trade_name'],
          'registered_address' => (string) $values['registered_address'],
          'ico' => (string) $values['ico'],
          'responsible_person' => (string) $values['responsible_person'],
          'establishment' => (string) $values['establishment'],
          'establishment_address' => (string) $values['establishment_address'],
        ]);
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      }

      $this->flashMessage('Údaje prevádzkovateľa boli uložené.', 'success');
      $this->redirect('this');
    };

    return $form;
  }
}
