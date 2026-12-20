<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model\VoucherCampaignRepository;
use App\Model\GiftVoucherOrderRepository;
use App\Model\OnlineVoucherService;
use App\Router\PublicRoutes;
use App\Forms\VoucherOrderFormFactory;
use App\Infrastructure\Security\TurnstileVerifier;
use App\Infrastructure\Security\PublicRequestLimiter;
use App\Infrastructure\Database\ConnectionFactory;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use Nette\Application\UI\Form;
use Contributte\Translation\Translator;

/**
 * Public gift voucher campaigns page.
 */
final class VoucherPresenter extends BasePresenter
{
  private readonly GiftVoucherOrderRepository $orders;
  private readonly VoucherOrderFormFactory $orderForms;
  /**
   * @param Translator $translator Public translations.
   * @param VoucherCampaignRepository $campaigns Available voucher campaigns.
   */
  public function __construct(
    private readonly Translator $translator,
    private readonly VoucherCampaignRepository $campaigns,
    ConnectionFactory $connections,
    private readonly TurnstileVerifier $turnstile,
    private readonly PublicRequestLimiter $limiter,
    private readonly OnlineVoucherService $onlineVouchers,
  ) {
    parent::__construct();
    $this->orders = new GiftVoucherOrderRepository($connections);
    $this->orderForms = new VoucherOrderFormFactory($translator);
  }

  /**
   * Prepare localized page navigation and title.
   */
  protected function beforeRender(): void
  {
    parent::beforeRender();
    $this->configurePublicTemplate($this->translator, $this->getParameter('locale'), 'voucher');
    $this->template->add('title', $this->translator->translate('messages.navigation.voucher'));
    $this->template->add('onlineVoucherEnabled', $this->onlineVouchers->enabled());
    
    if ($this->getAction() === 'ordered') {
      $reference = (string) $this->getParameter('reference');
      $this->template->languageUrls = [
        'sk' => PublicRoutes::voucherOrderPath('sk', $reference),
        'en' => PublicRoutes::voucherOrderPath('en', $reference),
      ];
    }
  }

  /**
   * Display active voucher campaigns without affecting reservations or CMS.
   */
  public function renderDefault(): void
  {
    $locale = $this->getParameter('locale') === 'en' ? 'en' : 'sk';
    $this->translator->setLocale($locale);
    $campaigns = $this->campaigns->active();

    foreach ($campaigns as &$campaign) {
      $nights = (int) $campaign['nights'];
      $months = (int) $campaign['validity_months'];
      $nameEn = trim((string) ($campaign['name_en'] ?? ''));

      $campaign['display_name'] = $locale === 'en' && $nameEn !== ''
        ? $nameEn
        : (string) $campaign['name'];
      $campaign['price_display'] = VoucherCampaignRepository::euros((int) $campaign['price_cents']);
      $campaign['stay_text'] = $this->localizedCount('stay', $nights, $locale);
      $campaign['validity_text'] = $this->localizedCount('validity', $months, $locale);
    }
    unset($campaign);

    $this->template->add('voucherCampaigns', $campaigns);
  }

  /**
   * Accept orders only for campaigns that are currently publicly available.
   */
  public function actionOrder(int $id): void
  {
    $campaign = $this->campaigns->find($id);

    if ($campaign === null || !in_array($campaign['is_active'], [true, 1, '1', 't', 'true'], true)) {
      $this->error('Poukaz nie je dostupný.', 404);
    }

    $siteKey = $this->turnstile->siteKey();
    $this->template->add('turnstileEnabled', $siteKey !== '');
    $this->template->add('turnstileSiteKey', $siteKey);
    $this->template->add('selectedCampaign', $campaign);
    $this->template->add('selectedPrice', VoucherCampaignRepository::euros((int) $campaign['price_cents']));
  }

  /**
   * Display only a public reference, never the customer's contact details.
   */
  public function actionOrdered(string $reference): void
  {
    $this->getHttpResponse()->setHeader('Cache-Control', 'no-store, private');
    $this->getHttpResponse()->setHeader('X-Robots-Tag', 'noindex, nofollow');
    $this->getHttpResponse()->setHeader('Referrer-Policy', 'no-referrer');
    $confirmation = $this->orders->publicConfirmation($reference);

    if ($confirmation === null) {
      $this->error('Objednávka neexistuje.', 404);
    }

    $this->template->add('orderConfirmation', $confirmation);

    $this->template->add('refreshUrl', PublicRoutes::voucherOrderPath(
      $this->getParameter('locale') === 'en' ? 'en' : 'sk',
      $reference,
    ));
  }

  /**
   * @return Form Customer voucher request form.
   */
  protected function createComponentOrderForm(): Form
  {
    $locale = $this->getParameter('locale') === 'en' ? 'en' : 'sk';
    $form = $this->orderForms->createOrder($locale, $this->onlineVouchers->enabled());

    $form->onSuccess[] = function (Form $form) use ($locale): void {
      $submitted = $this->getHttpRequest()->getPost('cf-turnstile-response');
      $token = is_string($submitted) ? $submitted : '';
      $ip = $this->getHttpRequest()->getRemoteAddress();
      
      if ($this->turnstile->enabled() && !$this->limiter->allow('voucher_order', $ip, 5, 3600)) {
        $form->addError((string) $this->translator->translate('messages.security.tooManyRequests'));
        return;
      }

      if (!$this->turnstile->verify($token, 'voucher_order', $ip)) {
        $form->addError((string) $this->translator->translate('messages.security.verificationFailed'));
        return;
      }

      $reference = null;
      try {
        $values = [
          ...$form->getValues('array'),
          'locale' => $locale,
        ];
        $campaignId = (int) $this->getParameter('id');

        if ($this->onlineVouchers->enabled()) {
          $redirectUrl = $this->onlineVouchers->checkout($campaignId, $values);
        } else {
          $reference = $this->orders->request($campaignId, $values);
        }
      } catch (DomainException $error) {
        $errorKey = match ($error->getMessage()) {
          $this->translator->translate('voucher.errors.contactInvalid', [], 'messages', 'sk') => 'contactInvalid',
          $this->translator->translate('voucher.errors.unavailable', [], 'messages', 'sk') => 'unavailable',
          default => 'requestFailed',
        };

        $form->addError((string) $this->translator->translate('messages.voucher.errors.' . $errorKey));

        return;
      } catch (InvalidArgumentException | RuntimeException $error) {
        error_log('Voucher checkout failed: ' . $error::class);
        $form->addError((string) $this->translator->translate('messages.voucher.errors.requestFailed'));
        return;
      }

      if (isset($redirectUrl)) {
        $this->redirectUrl($redirectUrl, 303);
      }

      if ($reference !== null) {
        $this->redirect('ordered', ['reference' => $reference, 'locale' => $locale]);
      }
    };

    return $form;
  }

  /**
   * Use correct localized singular, few and plural expressions.
   *
   * @param string $kind Translation prefix for nights or validity.
   * @param int $count Number of nights or months.
   * @param string $locale Active locale.
   * @return string Localized marketing text.
   */
  private function localizedCount(string $kind, int $count, string $locale): string
  {
    $form = 'Many';

    if ($count === 1) {
      $form = 'One';
    } elseif ($locale === 'sk' && $count >= 2 && $count <= 4) {
      $form = 'Few';
    }

    $template = (string) $this->translator->translate('messages.voucher.' . $kind . $form);

    return sprintf($template, $count);
  }
}
