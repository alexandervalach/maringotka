<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Infrastructure\Admin\AdminCredentials;
use App\Infrastructure\Admin\AdminLoginLimiter;
use App\Infrastructure\Admin\AdminRememberToken;
use App\Infrastructure\Admin\AdminDeepLink;
use App\Infrastructure\Database\ConnectionFactory;
use App\Components\PendingBookingsControl;
use App\Components\UpcomingArrivalsControl;
use Nette\Application\UI\Form;
use Nette\Application\UI\Presenter;
use Nette\Http\Session;

/** Single-admin authentication; no CMS write endpoints in this presenter. */
final class AdminPresenter extends Presenter
{
  private const SECTION = 'maringotka_admin_v2';

  public function __construct(
    private readonly ConnectionFactory $connectionFactory,
    private readonly Session $session,
    private readonly AdminRememberToken $rememberToken,
  ) {
    parent::__construct();
  }

  protected function startup(): void
  {
    parent::startup();
    $this->getHttpResponse()->setHeader('Cache-Control', 'no-store, private');
    $this->getHttpResponse()->setHeader('X-Robots-Tag', 'noindex, nofollow');
    $this->getHttpResponse()->setHeader('Referrer-Policy', 'no-referrer');
    $this->getHttpResponse()->setHeader('X-Content-Type-Options', 'nosniff');
    $this->session->start();
  }

  public function actionDefault(): void
  {
    if (!$this->isLoggedIn()) {
      $this->redirect('login');
    }
  }

  public function actionLogin(): void
  {
    $returnTo = AdminDeepLink::returnTo($this->getParameter('returnTo'));
    if ($this->isLoggedIn()) {
      if ($returnTo !== null) {
        $this->redirectUrl($returnTo);
      }
      $this->redirect('default');
    }
    if ($returnTo !== null && $this->getHttpRequest()->isMethod('GET')) {
      /** @var Form $form */
      $form = $this->getComponent('loginForm');
      $form->setDefaults(['returnTo' => $returnTo]);
    }
  }

  private function isLoggedIn(): bool
  {
    return $this->rememberToken->authenticated($this->getHttpRequest(), $this->getHttpResponse(), $this->session);
  }

  protected function createComponentLoginForm(): Form
  {
    $form = new Form();
    $form->addText('username', 'Používateľské meno')
        ->setRequired('Zadajte používateľské meno.')
        ->setMaxLength(64)
        ->setHtmlAttribute('autocomplete', 'username');
    $form->addPassword('password', 'Heslo')
        ->setRequired('Zadajte heslo.')
        ->setHtmlAttribute('autocomplete', 'current-password');
    $form->addHidden('returnTo');
    $form->addSubmit('submit', 'Prihlásiť sa');
    $form->addProtection('Platnosť formulára vypršala. Obnovte stránku.');

    $form->onSuccess[] = function (Form $form): void {
        $values = $form->getValues('array');
        $username = (string) $values['username'];
        $password = (string) $values['password'];
        $ipAddress = $this->getHttpRequest()->getRemoteAddress() ?? '';

        $pdo = $this->connectionFactory->create();
        $limiter = new AdminLoginLimiter($pdo);

        if ($limiter->isBlocked($ipAddress)) {
            $form->addError('Prihlásenie sa nepodarilo. Skúste to neskôr.');
            return;
        }

        $credentials = new AdminCredentials($pdo);

        if (!$credentials->verify($username, $password)) {
            $limiter->recordFailure($ipAddress);
            $form->addError('Nesprávne prihlasovacie údaje alebo dočasné obmedzenie prihlásenia.');
            return;
        }

        $limiter->clear($ipAddress);
        $this->rememberToken->issue($this->getHttpRequest(), $this->getHttpResponse());
        $this->session->regenerateId();
        $section = $this->session->getSection(self::SECTION);
        $section->set('authenticated', true);
        $section->setExpiration('30 minutes');
        $returnTo = AdminDeepLink::returnTo($values['returnTo'] ?? null);

        if ($returnTo !== null) {
          $this->redirectUrl($returnTo);
        }

        $this->redirect('default');
    };

    return $form;
  }

  protected function createComponentLogoutForm(): Form
  {
    $form = new Form();
    $form->addSubmit('submit', 'Odhlásiť sa');
    $form->addProtection('Platnosť formulára vypršala. Obnovte stránku.');
    $form->onSuccess[] = function (): void {
      $this->rememberToken->revoke($this->getHttpRequest(), $this->getHttpResponse(), $this->session);
      $this->session->regenerateId();
      $this->redirect('login');
    };

    return $form;
  }

  /**
   * Creates the pending-bookings widget for the authenticated dashboard.
   *
   * @return PendingBookingsControl
   */
  protected function createComponentPendingBookings(): PendingBookingsControl
  {
    return new PendingBookingsControl($this->connectionFactory);
  }

  /**
   * Creates the widget displaying the next confirmed guest arrivals.
   *
   * @return UpcomingArrivalsControl
   */
  protected function createComponentUpcomingArrivals(): UpcomingArrivalsControl
  {
    return new UpcomingArrivalsControl($this->connectionFactory);
  }
}
