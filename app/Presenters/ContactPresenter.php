<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Forms\ContactFormFactory;
use App\Infrastructure\Security\TurnstileVerifier;
use App\Infrastructure\Security\PublicRequestLimiter;
use App\Localization\SupportedLocales;
use App\Model\ContactRepository;
use Contributte\Translation\Translator;
use Nette\Application\UI\Form;

/** 
 * Public contact page and authenticated editing in one feature presenter. 
 */
final class ContactPresenter extends BasePresenter
{
  /**
   * @param Translator $translator Public SK/EN translations.
   * @param ContactRepository $contacts Contact settings storage.
   * @param ContactFormFactory $forms Contact-specific form factory.
   */
  public function __construct(
    private readonly Translator $translator,
    private readonly ContactRepository $contacts,
    private readonly ContactFormFactory $forms,
    private readonly TurnstileVerifier $turnstile,
    private readonly PublicRequestLimiter $limiter,
  ) {
    parent::__construct();
  }

  protected function startup(): void
  {
    parent::startup();
    if ($this->getAction() === 'edit') {
      $this->requireAdmin();
    }
  }

  /** 
   * @param string $locale Language of the public contact page. 
   */
  public function actionDefault(string $locale): void
  {
    if (!SupportedLocales::isSupported($locale)) {
      $this->error('Unknown language.', 404);
    }
  }

  /** Never expose protected contacts through initial HTML or GET requests. */
  public function handleReveal(): void
  {
    if ($this->getAction() !== 'default' || !$this->getHttpRequest()->isMethod('POST')) {
      $this->error('Method not allowed.', 405);
    }

    $this->getHttpResponse()->setHeader('Cache-Control', 'private, no-store');
    $this->getHttpResponse()->setHeader('X-Robots-Tag', 'noindex, nofollow');
    $ip = $this->getHttpRequest()->getRemoteAddress();

    if (!$this->limiter->allow('contact_reveal', $ip, 12, 900)) {
      $this->getHttpResponse()->setCode(429);
      $this->sendJson(['error' => 'too_many_requests']);
    }

    $input = $this->getHttpRequest()->getPost('cf-turnstile-response');
    $token = is_string($input) ? $input : '';

    if (!$this->turnstile->verify($token, 'contact_reveal', $ip)) {
      $this->getHttpResponse()->setCode(403);
      $this->sendJson(['error' => 'verification_failed']);
    }

    $details = $this->contacts->getDetails();

    $this->sendJson([
      'phone' => $details['phone'],
      'email' => $details['email'],
    ]);
  }

  /** 
   * @return void Prepare the contact editor with current values, not an empty form. 
   */
  public function actionEdit(): void
  {
    if ($this->getHttpRequest()->isMethod('GET')) {
      /** @var Form $form */
      $form = $this->getComponent('contactForm');
      $form->setDefaults($this->contacts->getDetails());
    }
  }

  /** 
   * @return void Public template context, matching existing layout requirements. 
   */
  protected function beforeRender(): void
  {
    parent::beforeRender();
    if ($this->getAction() !== 'default') {
      return;
    }
    $this->configurePublicTemplate($this->translator, $this->getParameter('locale'), 'contact');
    $this->template->add('title', $this->translator->translate('messages.navigation.contact'));
  }

  /** 
   * @return void Provide public contact details and a sanitized telephone URI.
   */
  public function renderDefault(): void
  {
    $details = $this->contacts->getDetails();
    $siteKey = $this->turnstile->siteKey();
    $protected = $siteKey !== '';

    if ($protected) {
      // Keep public links, but omit phone/email from initial HTML entirely.
      $details['phone'] = '';
      $details['email'] = '';
    }
    
    $this->template->add('contact', $details);
    $this->template->add('contactProtected', $protected);
    $this->template->add('turnstileSiteKey', $siteKey);
    $this->template->add('telephoneNumber', preg_replace('/[^+0-9]/', '', $details['phone']) ?? '');
  }

  /** 
   * @return Form Contact settings with save handler. 
   */
  protected function createComponentContactForm(): Form
  {
    $form = $this->forms->create();
    $form->onSuccess[] = function (Form $form): void {
      $values = $form->getValues('array');
      $this->contacts->save([
        'phone' => (string) $values['phone'],
        'email' => (string) $values['email'],
        'instagram_url' => (string) $values['instagram_url'],
        'booking_url' => (string) $values['booking_url'],
        'maps_url' => (string) $values['maps_url'],
        'youtube_url' => (string) $values['youtube_url'],
      ]);
      $this->flashMessage('Kontaktné údaje boli uložené.', 'success');
      $this->redirect('this');
    };

    return $form;
  }
}
