<?php

declare(strict_types=1);

namespace App\Presenters;

use Contributte\Translation\Translator;

/**
 * Public SK/EN terms and personal-data information.
 */
final class LegalPresenter extends BasePresenter
{
  public function __construct(private readonly Translator $translator)
  {
    parent::__construct();
  }

  protected function beforeRender(): void
  {
    parent::beforeRender();
    $page = $this->getAction() === 'privacy' ? 'privacy' : 'terms';
    $this->configurePublicTemplate($this->translator, $this->getParameter('locale'), $page);
    $this->template->add('title', $this->translator->translate('messages.legal.' . $page . '.title'));
  }
}
