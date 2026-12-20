<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Forms\BookingFormFactory;
use App\Infrastructure\Security\TurnstileVerifier;
use App\Infrastructure\Security\PublicRequestLimiter;
use App\Localization\SupportedLocales;
use App\Model\BookingRepository;
use App\Model\BookingBlackoutRepository;
use App\Model\BookingHorizonRepository;
use App\Model\GiftVoucherRepository;
use App\Model\OnlineBookingService;
use App\Model\BookingPriceCalculator;
use App\Model\BookingUnavailableException;
use App\Model\PricingRepository;
use App\Router\PublicRoutes;
use Contributte\Translation\Translator;
use InvalidArgumentException;
use RuntimeException;
use Nette\Application\UI\Form;

/**
 * Accepts reservation requests without automatically confirming them.
 */
final class BookingPresenter extends BasePresenter
{
  private bool $requestSubmitted = false;

  /** @var array{number: string, arrival: string, departure: string, nights: int, guest_name: string, guest_email: string, services: list<string>, total: string, voucher: bool}|null */
  private ?array $submittedSummary = null;
  /**
   * @param Translator $translator Shared SK/EN translator.
   * @param BookingRepository $bookings Reservation storage.
   * @param PricingRepository $pricing Current minimum stay.
   * @param BookingFormFactory $forms Request form factory.
   */
  public function __construct(
    private readonly Translator $translator,
    private readonly BookingRepository $bookings,
    private readonly BookingBlackoutRepository $blackouts,
    private readonly BookingHorizonRepository $horizon,
    private readonly PricingRepository $pricing,
    private readonly BookingFormFactory $forms,
    private readonly GiftVoucherRepository $vouchers,
    private readonly TurnstileVerifier $turnstile,
    private readonly PublicRequestLimiter $limiter,
    private readonly OnlineBookingService $onlineBookings,
  ) {
    parent::__construct();
  }

  /**
   * @param string $locale Public language code.
   * @return void
   */
  public function actionDefault(string $locale): void
  {
    if (!SupportedLocales::isSupported($locale)) {
      $this->error('Unknown language.', 404);
    }
  }

  /**
   * Checks voucher entitlements for the interactive public booking form.
   * Availability and redemption are rechecked when the request is submitted.
   */
  public function actionCheckVoucher(string $locale): void
  {
    if (!SupportedLocales::isSupported($locale)) {
      $this->error('Unknown language.', 404);
    }

    $this->getHttpResponse()->setHeader('Cache-Control', 'no-store, private');
    $queryCode = $this->getHttpRequest()->getQuery('code');
    $code = is_string($queryCode) ? $queryCode : '';
    $voucher = $this->vouchers->previewForBooking($code);

    if ($voucher === null) {
      $this->sendJson(['valid' => false]);
    }

    $this->sendJson(['valid' => true, 'nights' => $voucher['nights'],
      'wellness' => $voucher['wellness'], 'wine' => $voucher['wine'],
      'breakfast' => $voucher['breakfast'], 'romance' => $voucher['romance'], 'expires' => $voucher['expires']]);
  }

  /**
   * @return void Provides the existing public layout context.
   */
  protected function beforeRender(): void
  {
    parent::beforeRender();
    $locale = $this->getParameter('locale');
    
    if (!is_string($locale) || !SupportedLocales::isSupported($locale)) {
      $this->error('Unknown language.', 404);
    }
    
    $this->translator->setLocale($locale);
    $this->template->setTranslator($this->translator, $locale);
    $this->template->add('locale', $locale);
    $this->template->add('paths', PublicRoutes::forLocale($locale));
    $this->template->add('languageUrls', PublicRoutes::languageUrlsFor('booking'));
    $this->template->add('title', $this->translator->translate('messages.booking.requestTitle'));
    $this->template->add('minimumNights', $this->pricing->getPrices()['minimum_nights']);
    $this->template->add('bookingPrices', $this->pricing->getPrices());
    $this->template->add('maxNights', BookingPriceCalculator::MAX_NIGHTS);
    // JavaScript receives translated display strings only; dates, prices and
    // voucher verification remain handled by the existing client/server logic.
    $messageKeys = [
      'weekdays', 'datesSummary', 'voucherSelectArrivalOne', 'voucherSelectArrivalFew',
      'voucherSelectArrivalMany', 'selectionCancelled', 'arrivalUnavailable',
      'voucherUnavailable', 'voucherSelected', 'selectDeparture', 'datesSelectedNotice',
      'invalidStay', 'occupiedTitle', 'arrivalUnavailableChanged', 'invalidSelection',
      'voucherStayOne', 'voucherStayFew', 'voucherStayMany', 'includedServicesIntro',
      'voucherDetailsOne', 'voucherDetailsFew', 'voucherDetailsMany', 'voucherInvalid',
      'voucherVerified', 'voucherCheckFailed', 'voucherChecking', 'voucherRequired',
      'voucherNotice', 'standardNotice', 'onlineNotice', 'onlineSend', 'requestSend',
    ];
    
    $messages = [];

    foreach ($messageKeys as $key) {
      $messages[$key] = (string) $this->translator->translate('messages.booking.js.' . $key);
    }

    $this->template->add('bookingMessages', json_encode($messages, JSON_THROW_ON_ERROR
      | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
    
    // Only future blocking stays are exposed; no guest information is returned.
    $today = new \DateTimeImmutable('today');
    $calendarEnd = new \DateTimeImmutable($this->horizon->effectiveCheckoutDate());
    $this->template->add('calendarToday', $today->format('Y-m-d'));
    $this->template->add('calendarUntil', $calendarEnd->format('Y-m-d'));
    
    $this->template->add('blockedIntervals', $this->bookings->blockedIntervals(
      $today->format('Y-m-d'),
      $calendarEnd->format('Y-m-d'),
    ));
    
    $this->template->add('closedIntervals', $this->blackouts->intervals(
      $today->format('Y-m-d'),
      $calendarEnd->format('Y-m-d'),
    ));

    $siteKey = $this->turnstile->siteKey();
    $this->template->add('turnstileEnabled', $siteKey !== '');
    $this->template->add('turnstileSiteKey', $siteKey);
    $this->template->add('onlineBookingEnabled', $this->onlineBookings->enabled());
    $this->template->add('requestSubmitted', $this->requestSubmitted);
    $this->template->add('submittedSummary', $this->submittedSummary);
  }

  /**
   * @return Form CSRF-protected public request form.
   */
  protected function createComponentBookingForm(): Form
  {
    $locale = $this->getParameter('locale');
    $form = $this->forms->create($locale === 'en' ? 'en' : 'sk', $this->onlineBookings->enabled());

    $form->onSuccess[] = function (Form $form): void {
      $submitted = $this->getHttpRequest()->getPost('cf-turnstile-response');
      $token = is_string($submitted) ? $submitted : '';
      $ip = $this->getHttpRequest()->getRemoteAddress();

      if ($this->turnstile->enabled() && !$this->limiter->allow('booking_submit', $ip, 5, 3600)) {
        $form->addError((string) $this->translator->translate('messages.security.tooManyRequests'));
        return;
      }

      if (!$this->turnstile->verify($token, 'booking_submit', $ip)) {
        $form->addError((string) $this->translator->translate('messages.security.verificationFailed'));
        return;
      }

      $values = $form->getValues('array');
      $arrival = (string) $values['arrival_date'];
      $departure = (string) $values['departure_date'];
      $minimum = $this->pricing->getPrices()['minimum_nights'];
      
      try {
        $voucherCode = strtoupper(trim((string) ($values['voucher_code'] ?? '')));

        if ($voucherCode === '') {
          BookingRepository::validateStay($arrival, $departure, $minimum, $this->horizon->effectiveCheckoutDate());
        } else {
          // The voucher's exact night count and validity are checked under a row lock.
          BookingRepository::validateStay($arrival, $departure, 1, $this->horizon->effectiveCheckoutDate());
        }

        if ($this->blackouts->overlaps($arrival, $departure) || $this->bookings->isOccupied($arrival, $departure)) {
          $form->addError((string) $this->translator->translate('messages.booking.errors.occupied'));
          return;
        }

        $guestDetails = [
          'arrival_date' => $arrival,
          'departure_date' => $departure,
          'guest_name' => (string) $values['guest_name'],
          'guest_email' => (string) $values['guest_email'],
          'guest_phone' => (string) $values['guest_phone'],
          'guest_note' => (string) $values['guest_note'],
        ];

        if ($voucherCode !== '') {
          $token = $this->bookings->requestWithVoucher($guestDetails, $voucherCode, (string) $this->getParameter('locale'));
        } else {
          // The browser total is display-only. Recalculate the ordinary stay server-side.
          $quote = (new BookingPriceCalculator())->calculate($arrival, $departure, $this->pricing->getPrices(), [
            'wellness' => (bool) $values['wellness'],
            'breakfast' => (bool) $values['breakfast'],
            'romance' => (bool) $values['romance'],
            'frizzante' => (int) ($values['frizzante'] ?? 0),
            'canvas_bag' => (int) ($values['canvas_bag'] ?? 0),
          ]);
          if ($this->onlineBookings->enabled()) {
            try {
              $redirectUrl = $this->onlineBookings->checkout($guestDetails, $minimum, $quote, (string) $this->getParameter('locale'));
            } catch (BookingUnavailableException | InvalidArgumentException $error) {
              throw $error;
            } catch (RuntimeException $error) {
              error_log('Online booking unavailable: ' . $error::class);
              $form->addError((string) $this->translator->translate('messages.booking.payment.unavailable'));
              return;
            }

            $this->redirectUrl($redirectUrl, 303);
          }

          $token = $this->bookings->request($guestDetails, $minimum, $quote, (string) $this->getParameter('locale'));
        }
      } catch (BookingUnavailableException $error) {
        $form->addError((string) $this->translator->translate('messages.booking.errors.occupiedMeanwhile'));
        return;
      } catch (InvalidArgumentException $error) {
        $form->addError($this->localizedBookingError($error));
        return;
      }

      // Read exactly the saved reservation and its authoritative price snapshot.
      // Never expose the cancellation token or other internal credentials.
      $record = $this->bookings->confirmationForToken($token);
      
      if ($record !== null) {
        $quote = $record['quote'];
        $serviceNames = [];

        foreach (['wellness', 'breakfast', 'romance', 'frizzante', 'canvas_bag'] as $code) {
          $serviceNames[$code] = (string) $this->translator->translate('messages.booking.services.' . $code);
        }
        
        $services = [];
        $items = $quote['items'] ?? [];

        foreach (is_array($items) ? $items : [] as $item) {
          if (!is_array($item)) {
            continue;
          }

          $code = (string) ($item['code'] ?? '');
          $count = (int) ($item['quantity'] ?? 0);

          if ($count > 0 && isset($serviceNames[$code])) {
            $services[] = $serviceNames[$code] . ($count > 1 ? ' × ' . $count : '');
          }
        }

        $voucher = isset($quote['gift_voucher_id']) && (int) $quote['gift_voucher_id'] > 0;
        
        $this->submittedSummary = [
          'number' => 'R-' . str_pad((string) $record['id'], 6, '0', STR_PAD_LEFT),
          'arrival' => (new \DateTimeImmutable($arrival))->format('d.m.Y'),
          'departure' => (new \DateTimeImmutable($departure))->format('d.m.Y'),
          'nights' => (int) ($quote['nights'] ?? 0),
          'guest_name' => trim($guestDetails['guest_name']),
          'guest_email' => trim($guestDetails['guest_email']),
          'services' => $services,
          'total' => number_format((int) ($quote['total_cents'] ?? 0) / 100, 2, ',', ' ') . ' €',
          'voucher' => $voucher,
        ];
      }

      $this->requestSubmitted = true;
    };
    return $form;
  }

  /** Translate booking validation errors using the existing SK/EN catalogs. */
  private function localizedBookingError(InvalidArgumentException $error): string
  {
    $message = $error->getMessage();
    $locale = $this->translator->getLocale();
    $key = null;
    $arguments = [];

    try {
      // Repository exceptions retain their existing Slovak messages for other callers.
      $this->translator->setLocale('sk');
      foreach ([
        'datesInvalid', 'arrivalInPast', 'outsideHorizon', 'contactInvalid',
        'voucherFormat', 'voucherUsed', 'voucherInvalid', 'voucherNightsInvalid',
        'voucherNightsMismatch', 'voucherExpired',
      ] as $candidate) {
        if ($message === (string) $this->translator->translate('messages.booking.errors.' . $candidate)) {
          $key = $candidate;
          break;
        }
      }

      if ($key === null) {
        $lengthText = (string) $this->translator->translate('messages.booking.errors.stayLength');
        $pattern = '/^' . str_replace('%d', '(\d+)', preg_quote($lengthText, '/')) . '$/D';
        if (preg_match($pattern, $message, $matches) === 1) {
          $key = 'stayLength';
          $arguments = [(int) $matches[1], (int) $matches[2]];
        }
      }
    } finally {
      $this->translator->setLocale($locale);
    }

    $translated = (string) $this->translator->translate('messages.booking.errors.' . ($key ?? 'invalidRequest'));
    return $arguments === [] ? $translated : sprintf($translated, ...$arguments);
  }

}
