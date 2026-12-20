<?php

declare(strict_types=1);

namespace App\Forms;

use Contributte\Translation\Translator;
use Nette\Application\UI\Form;

/**
 * Public reservation request form with CSRF protection.
 */
final class BookingFormFactory extends FormFactory
{
  public function __construct(private readonly Translator $translator)
  {
  }

  /**
   * @param string $locale Language of visible labels.
   * @return Form Guest reservation request form.
   */
  public function create(string $locale = 'sk', bool $onlineBooking = false): Form
  {
    $this->translator->setLocale($locale);
    $t = fn (string $key): string => (string) $this->translator->translate('messages.booking.form.' . $key);
    $form = $this->createWithProtection($t('expired'));
    $form->addHidden('arrival_date')
      ->setRequired($t('arrivalRequired'));
    $form->addHidden('departure_date')
      ->setRequired($t('departureRequired'));
    // Extras are optional. Prices are always recalculated on the server.
    $form->addCheckbox('wellness', $t('wellness'));
    $form->addCheckbox('breakfast', $t('breakfast'));
    $form->addCheckbox('romance', $t('romance'));
    $form->addInteger('frizzante', $t('frizzante'))
      ->setDefaultValue(0)
      ->addRule(Form::Range, $t('frizzanteRange'), [0, 20])
      ->setHtmlAttribute('min', 0)
      ->setHtmlAttribute('max', 20);
    $form->addInteger('canvas_bag', $t('canvasBag'))
      ->setDefaultValue(0)
      ->addRule(Form::Range, $t('canvasBagRange'), [0, 20])
      ->setHtmlAttribute('min', 0)
      ->setHtmlAttribute('max', 20);
    $form->addText('voucher_code', $t('voucherCode'))
      ->setMaxLength(8)
      ->setHtmlAttribute('autocomplete', 'off');
    $form->addText('guest_name', $t('guestName'))
      ->setRequired($t('guestNameRequired'))
      ->setMaxLength(200);
    $form->addEmail('guest_email', $t('guestEmail'))
      ->setRequired($t('guestEmailRequired'))
      ->setMaxLength(254);
    $form->addText('guest_phone', $t('guestPhone'))
      ->setMaxLength(60)
      ->setHtmlType('tel');
    $form->addTextArea('guest_note', $t('guestNote'))
      ->setMaxLength(5000);
    $form->addCheckbox('accept_terms', $t('acceptTerms'))
      ->setRequired($t('acceptTermsRequired'));
    $form->addCheckbox('privacy_acknowledged', $t('privacyAcknowledged'))
      ->setRequired($t('privacyAcknowledgedRequired'));
    $form->addSubmit('send', $onlineBooking ? (string) $this->translator->translate('messages.booking.js.onlineSend') : $t('send'))
      ->setHtmlAttribute('class', 'button');
    return $form;
  }
}
