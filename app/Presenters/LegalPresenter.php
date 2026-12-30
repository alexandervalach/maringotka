<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model\OperatorSettingsRepository;
use Contributte\Translation\Translator;

/**
 * Public SK/EN terms, personal data and payment information.
 */
final class LegalPresenter extends BasePresenter
{
  public function __construct(
    private readonly Translator $translator,
    private readonly OperatorSettingsRepository $operatorSettings,
  ) {
    parent::__construct();
  }

  protected function beforeRender(): void
  {
    parent::beforeRender();
    $page = match ($this->getAction()) {
      'privacy' => 'privacy',
      'paymentInformation' => 'paymentInformation',
      default => 'terms',
    };
    $this->configurePublicTemplate($this->translator, $this->getParameter('locale'), $page);
    if ($page === 'paymentInformation') {
      $this->template->add('onlinePaymentEnabled',
        getenv('COMGATE_WEBHOOK_ENABLED') === '1'
        && (getenv('COMGATE_BOOKING_ENABLED') === '1' || getenv('COMGATE_VOUCHER_ENABLED') === '1'));
    } else {
      $this->template->add('operator', $this->operatorSettings->getPublicDetails());
    }
    $this->template->add('title', $this->translator->translate('messages.legal.' . $page . '.title'));
  }
}
