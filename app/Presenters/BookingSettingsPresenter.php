<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model\BookingHorizonRepository;
use InvalidArgumentException;
use Nette\Application\UI\Form;

/** Administrator settings for the public booking calendar horizon. */
final class BookingSettingsPresenter extends BasePresenter
{
  public function __construct(private readonly BookingHorizonRepository $horizon)
  {
    parent::__construct();
  }

  protected function startup(): void
  {
    parent::startup();
    $this->requireAdmin();
  }

  public function renderDefault(): void
  {
    $limit = $this->horizon->latestNightDate();
    $this->template->add('latestNightDate', $limit);
    $this->template->add('effectiveLastNightDate', $this->horizon->effectiveLastNightDate());

    if ($this->getHttpRequest()->isMethod('GET')) {
      $form = $this->getComponent('limitForm');
      assert($form instanceof Form);
      $form->setDefaults(['latest_night_date' => $limit ?? '']);
    }
  }

  protected function createComponentLimitForm(): Form
  {
    $form = new Form();
    $form->addProtection('Platnosť formulára vypršala. Obnovte stránku.');
    $form->addText('latest_night_date', 'Rezervácie povolené do (posledná noc vrátane)')
      ->setHtmlType('date');
    $form->addSubmit('save', 'Uložiť nastavenie')->setHtmlAttribute('class', 'button');

    $form->onSuccess[] = function (Form $form): void {
      $values = $form->getValues('array');
      try {
        $this->horizon->save((string) ($values['latest_night_date'] ?? ''));
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      }

      $this->flashMessage('Limit verejných rezervácií bol uložený.', 'success');
      $this->redirect('this');
    };

    return $form;
  }
}
