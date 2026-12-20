<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Localization\SupportedLocales;
use App\Model\ComgatePaymentRepository;
use App\Router\PublicRoutes;
use Contributte\Translation\Translator;

final class BookingPaymentPresenter extends BasePresenter
{
  public function __construct(
    private readonly Translator $translator,
    private readonly ComgatePaymentRepository $payments,
  ) {
    parent::__construct();
  }

  public function renderDefault(string $reference, string $locale): void
  {
    $this->getHttpResponse()->setHeader('Cache-Control', 'no-store, private');
    $this->getHttpResponse()->setHeader('X-Robots-Tag', 'noindex, nofollow');
    $this->getHttpResponse()->setHeader('Referrer-Policy', 'no-referrer');

    if (!SupportedLocales::isSupported($locale) || preg_match('/\A[a-f0-9]{48}\z/D', $reference) !== 1) {
      $this->error('Unknown payment.', 404);
    }

    $status = $this->payments->bookingStatus($reference);
    if ($status === null) {
      $this->error('Unknown payment.', 404);
    }

    $state = match ($status) {
      'confirmed' => 'confirmed',
      'payment_expired', 'cancelled', 'rejected' => 'closed',
      'payment_review' => 'review',
      default => 'pending',
    };

    $this->configurePublicTemplate($this->translator, $locale, 'booking');
    $this->template->add('title', (string) $this->translator->translate('messages.booking.payment.title'));
    $this->template->languageUrls = [
      'sk' => PublicRoutes::bookingPaymentPath('sk', $reference),
      'en' => PublicRoutes::bookingPaymentPath('en', $reference),
    ];
    $this->template->add('state', $state);
    $this->template->add('refreshUrl', PublicRoutes::bookingPaymentPath($locale, $reference));
  }
}
