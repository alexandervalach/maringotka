<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model\OperatorSettingsRepository;
use Contributte\Translation\Translator;

/**
 * Public SK/EN terms and personal-data information.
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
    $page = $this->getAction() === 'privacy' ? 'privacy' : 'terms';
    $this->configurePublicTemplate($this->translator, $this->getParameter('locale'), $page);
    $this->template->add('operator', $this->operatorSettings->getPublicDetails());
    $this->template->add('title', $this->translator->translate('messages.legal.' . $page . '.title'));
  }
}
