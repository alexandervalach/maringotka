<?php

declare(strict_types=1);

namespace App\Forms;

use Contributte\Translation\Translator;
use Nette\Application\UI\Form;

/**
 * Public customer form for ordering one advertised voucher campaign.
 */
final class VoucherOrderFormFactory extends FormFactory
{
  public function __construct(private readonly Translator $translator)
  {
  }

  /**
   * @return Form CSRF-protected voucher request form.
   */
  public function createOrder(string $locale, bool $onlineVoucher = false): Form
  {
    $this->translator->setLocale($locale);
    $t = fn (string $key): string => (string) $this->translator->translate('messages.voucher.form.' . $key);
    $form = $this->createWithProtection($t('expired'));
    $form->addText('customer_name', $t('customerName'))
      ->setRequired($t('customerNameRequired'))
      ->setMaxLength(200);
    $form->addEmail('customer_email', $t('customerEmail'))
      ->setRequired($t('customerEmailRequired'))
      ->setMaxLength(254);
    $form->addCheckbox('accept_terms', $t('acceptTerms'))
      ->setRequired($t('acceptTermsRequired'));
    $form->addCheckbox('privacy_acknowledged', $t('privacyAcknowledged'))
      ->setRequired($t('privacyAcknowledgedRequired'));
    $form->addSubmit('send', $onlineVoucher ? $t('onlineSend') : $t('send'))
      ->setHtmlAttribute('class', 'button');

    return $form;
  }
}
