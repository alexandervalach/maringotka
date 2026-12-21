<?php

declare(strict_types=1);

namespace App\Forms;

use App\Model\OperatorSettingsRepository;
use Nette\Application\UI\Form;

final class OperatorSettingsFormFactory extends FormFactory
{
  public function create(): Form
  {
    $form = parent::create();

    foreach ([
      'trade_name' => 'Obchodné meno',
      'registered_address' => 'Sídlo',
      'ico' => 'IČO',
      'responsible_person' => 'Zodpovedná osoba',
      'establishment' => 'Názov prevádzky',
      'establishment_address' => 'Adresa prevádzky',
    ] as $field => $label) {
      $form->addText($field, $label)
        ->setRequired('Vyplňte pole: ' . $label . '.')
        ->setMaxLength(OperatorSettingsRepository::MAX_LENGTHS[$field]);
    }

    $form->addSubmit('save', 'Uložiť zmeny')
      ->setHtmlAttribute('class', 'button');

    return $form;
  }
}
