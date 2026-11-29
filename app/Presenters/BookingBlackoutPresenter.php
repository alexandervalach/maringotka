<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model\BookingBlackoutRepository;
use InvalidArgumentException;
use Nette\Application\UI\Form;
use PDOException;

/**
 * Administrator-only creation and removal of unavailable accommodation nights.
 */
final class BookingBlackoutPresenter extends BasePresenter
{
  public function __construct(private readonly BookingBlackoutRepository $blackouts)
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
    $this->template->add('blackouts', $this->blackouts->all());
  }

  protected function createComponentCloseForm(): Form
  {
    $form = new Form();
    $form->addProtection('Platnosť formulára vypršala. Obnovte stránku.');
    $form->addText('first', 'Od (prvá uzavretá noc)')
      ->setHtmlType('date')->setRequired('Vyberte prvý uzavretý deň.');
    $form->addText('last', 'Do (posledná uzavretá noc vrátane)')
      ->setHtmlType('date')->setRequired('Vyberte posledný uzavretý deň.');
    $form->addText('reason', 'Interná poznámka (nepovinné)')
      ->setMaxLength(160);
    $form->addSubmit('save', 'Uzavrieť termín')->setHtmlAttribute('class', 'button');

    $form->onSuccess[] = function (Form $form): void {
      $values = $form->getValues('array');
      try {
        $this->blackouts->add(
          (string) $values['first'],
          (string) $values['last'],
          (string) ($values['reason'] ?? ''),
        );
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      } catch (PDOException $error) {
        if ($error->getCode() === '23P01') {
          $form->addError('Termín je už uzavretý alebo obsahuje čakajúcu či potvrdenú rezerváciu.');
          return;
        }
        throw $error;
      }
      $this->flashMessage('Termín bol uzavretý pre nové rezervácie.', 'success');
      $this->redirect('this');
    };
    return $form;
  }

  protected function createComponentOpenForm(): Form
  {
    $items = [];
    foreach ($this->blackouts->all() as $row) {
      $items[$row['id']] = $row['start'] . ' – ' . $row['last']
        . ($row['reason'] !== '' ? ' (' . $row['reason'] . ')' : '');
    }
    $form = new Form();
    $form->addProtection('Platnosť formulára vypršala. Obnovte stránku.');
    $form->addSelect('id', 'Zrušiť uzávierku', $items)
      ->setPrompt('Vyberte uzávierku')->setRequired('Vyberte uzávierku.');
    $form->addSubmit('remove', 'Znovu sprístupniť dni')->setHtmlAttribute('class', 'button');
    $form->onSuccess[] = function (Form $form): void {
      $values = $form->getValues('array');
      $this->blackouts->remove((int) $values['id']);
      $this->flashMessage('Uzávierka bola odstránená.', 'success');
      $this->redirect('this');
    };
    return $form;
  }
}
