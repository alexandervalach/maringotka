<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Model\BookingPaymentRepository;
use App\Model\BookingInvoiceRepository;
use App\Model\PricingRepository;
use App\Infrastructure\Database\ConnectionFactory;
use App\Forms\BookingInvoiceFormFactory;
use DomainException;
use App\Model\MailTemplateRepository;
use App\Forms\MailTemplateFormFactory;
use App\Helpers\BookingRequestEmailTemplate;
use App\Components\Mail\BookingConfirmationEmailTemplate;
use App\Components\Mail\BookingPaymentReceivedEmailTemplate;
use App\Components\Mail\BookingCancellationEmailTemplate;
use App\Components\Mail\BookingStayEmailTemplate;
use Nette\Http\FileUpload;
use App\Forms\PaymentSettingsFormFactory;
use App\Helpers\PaymentEmailTemplate;
use InvalidArgumentException;
use Nette\Application\UI\Form;
use Nette\Application\Attributes\Persistent;

/**
 * Admin-only maintenance of the bank account used for manual payments.
 */
final class PaymentSettingsPresenter extends BasePresenter
{
  #[Persistent]
  public string $mailLocale = 'sk';

  private function editorLocale(): string
  {
    return $this->mailLocale === 'en' ? 'en' : 'sk';
  }

  protected function beforeRender(): void
  {
    parent::beforeRender();
    $this->template->mailLocale = $this->editorLocale();
  }

  private readonly BookingInvoiceRepository $invoices;

  private readonly BookingInvoiceFormFactory $invoiceForms;

  /**
   * @param BookingPaymentRepository $payments Payment configuration storage.
   */
  public function __construct(
    private readonly BookingPaymentRepository $payments,
    private readonly PaymentSettingsFormFactory $forms,
    private readonly MailTemplateRepository $mailTemplates,
    private readonly MailTemplateFormFactory $mailForms,
    ConnectionFactory $connections,
    PricingRepository $pricing,
  )
  {
    parent::__construct();

    $this->invoices = new BookingInvoiceRepository($connections, $pricing);
    $this->invoiceForms = new BookingInvoiceFormFactory();
  }

  /**
   * Ensures that public visitors cannot read or change payment settings.
   *
   * @return void
   */
  protected function startup(): void
  {
    parent::startup();
    $this->requireAdmin();
  }

  /**
   * Shows the currently configured recipient bank details.
   *
   * @return void
   */
  public function renderDefault(): void
  {
    $this->template->paymentSettings = $this->payments->settings();
  }

  /**
   * Saves invoice supplier identity independently of the bank account form.
   */
  protected function createComponentSupplierForm(): Form
  {
    $form = $this->invoiceForms->createSupplierSettings($this->invoices->supplierSettings());

    $form->onSuccess[] = function (Form $form): void {
      try {
        $this->invoices->saveSupplierSettings($form->getValues('array'));
      } catch (InvalidArgumentException | DomainException $error) {
        $form->addError($error->getMessage());
        return;
      }

      $this->flashMessage('Fakturačné údaje dodávateľa boli uložené.', 'success');
      $this->redirect('this');
    };

    return $form;
  }

  /**
   * Shows the payment instruction email editor with fictional preview data.
   *
   * @return void
   */
  public function renderPaymentEmail(): void
  {
    $template = $this->payments->emailTemplate() ?? PaymentEmailTemplate::defaults();
    $sample = PaymentEmailTemplate::content(
      1,
      'Fiktivny prijemca',
      'SK0000000000000000000000',
      null,
      12345,
      (new \DateTimeImmutable('today'))->format('Y') . '000001',
      $template,
    );
    // Preview uses a deliberately fake IBAN and never contacts SMTP or by square.
    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'],
      $sample['show_logo'],
      true,
      '/assets/images/logo.png',
    );
  }

  /**
   * Shows the received-request template editor with exclusively fictional preview data.
   */
  public function renderReceived(): void
  {
    $template = $this->mailTemplates->received($this->editorLocale());
    $sample = BookingRequestEmailTemplate::content([
      'booking_id' => 42,
      'guest_name' => $this->editorLocale() === 'en' ? 'Test guest' : 'Testovaci host',
      'arrival_date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
      'departure_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
    ], [
      ($this->editorLocale() === 'en' ? '- First night: 1 × 100.00 € = 100.00 €' : '- Prva noc: 1 × 100,00 € = 100,00 €'),
      ($this->editorLocale() === 'en' ? '- Extra: 1 × 15.00 € = 15.00 €' : '- Doplnok: 1 × 15,00 € = 15,00 €'),
      ($this->editorLocale() === 'en' ? 'Total: 115.00 €' : 'Spolu: 115,00 €'),
    ], 'kontakt@example.test', $template);
    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'], $sample['show_logo'], true, '/assets/images/logo.png', $this->editorLocale(),
    );
  }

  /**
   * Shows the editable confirmation email using fictional preview data.
   */
  public function renderConfirmed(): void
  {
    $sample = BookingConfirmationEmailTemplate::content([
      'booking_id' => 42,
      'guest_name' => $this->editorLocale() === 'en' ? 'Test guest' : 'Testovaci host',
      'arrival_date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
      'departure_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
    ], [
      ($this->editorLocale() === 'en' ? '- First night: 1 × 100.00 € = 100.00 €' : '- Prvá noc: 1 × 100,00 € = 100,00 €'),
      ($this->editorLocale() === 'en' ? '- Extra: 1 × 15.00 € = 15.00 €' : '- Doplnok: 1 × 15,00 € = 15,00 €'),
      ($this->editorLocale() === 'en' ? 'Total: 115.00 €' : 'Spolu: 115,00 €'),
    ], 'kontakt@example.test',
      ($this->editorLocale() === 'en'
        ? "Payment can be made after receiving bank details.\n\nBeneficiary: Test recipient\nIBAN: invalid example\nAmount: 115.00 EUR\nReference: 2026000042"
        : "Platbu možno vykonať po prijatí platobných údajov.\n\nPríjemca: Fiktivny prijemca\nIBAN: testovací údaj (neplatný)\nSuma: 115.00 EUR\nVS: 2026000042"),
      $this->mailTemplates->confirmed($this->editorLocale()),
    );

    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'], $sample['show_logo'], true, '/assets/images/logo.png', $this->editorLocale(),
    );
  }

  /**
   * Shows the fourth email template using strictly fictional preview data.
   */
  public function renderPaid(): void
  {
    $sample = BookingPaymentReceivedEmailTemplate::content([
      'booking_id' => 42,
      'guest_name' => $this->editorLocale() === 'en' ? 'Test guest' : 'Testovací hosť',
      'arrival_date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
      'departure_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
    ], (new \DateTimeImmutable('today'))->format('Y-m') . '-F000042', 12000, $this->mailTemplates->paid($this->editorLocale()), $this->editorLocale());
    
    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'], $sample['show_logo'], true, '/assets/images/logo.png', $this->editorLocale(),
    );
  }

  /**
   * Previews the cancellation email with fictional guest and booking data.
   */
  public function renderCancelled(): void
  {
    $sample = BookingCancellationEmailTemplate::content([
      'booking_id' => 42,
      'guest_name' => $this->editorLocale() === 'en' ? 'Test guest' : 'Testovací hosť',
      'arrival_date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
      'departure_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
      'decision_reason' => $this->editorLocale() === 'en' ? 'Cancelled by mutual agreement.' : 'Termín bol zrušený po dohode s hosťom.',
    ], [
      ($this->editorLocale() === 'en' ? '- First night: 1 × 100.00 € = 100.00 €' : '- Prvá noc: 1 × 100,00 € = 100,00 €'),
      ($this->editorLocale() === 'en' ? '- Extra: 1 × 15.00 € = 15.00 €' : '- Doplnok: 1 × 15,00 € = 15,00 €'),
      ($this->editorLocale() === 'en' ? 'Total: 115.00 €' : 'Spolu: 115,00 €'),
    ], 'kontakt@example.test', '+421 900 000 000', $this->mailTemplates->cancelled($this->editorLocale()), $this->editorLocale());
    
    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'], $sample['show_logo'], true, '/assets/images/logo.png', $this->editorLocale(),
    );
  }

  public function renderRescheduled(): void
  {
    $this->prepareStayTemplate('rescheduled');
  }

  public function renderArrival(): void
  {
    $this->prepareStayTemplate('arrival');
  }

  private function prepareStayTemplate(string $event): void
  {
    $this->setView('stay');
    $locale = $this->editorLocale();
    $arrival = $event === 'arrival';
    $this->template->stayEvent = $event;
    $this->template->stayTitle = $arrival ? 'Pokyny k príchodu' : 'Presunutie rezervácie';
    $this->template->placeholderNames = BookingStayEmailTemplate::placeholders($event);
    $this->template->arrivalActive = $arrival && $this->mailTemplates->hasSavedStayTemplate($event, $locale);
    $hasMap = $arrival && $this->mailTemplates->hasArrivalAttachment();
    $this->template->hasArrivalMap = $hasMap;

    $sample = BookingStayEmailTemplate::content(
      $event,
      [
        'booking_id' => 42,
        'guest_name' => $locale === 'en' ? 'Test guest' : 'Testovací hosť',
        'arrival_date' => '2027-01-15',
        'departure_date' => '2027-01-17',
        'old_arrival_date' => '2027-01-10',
        'old_departure_date' => '2027-01-12',
      ],
      'kontakt@example.test',
      '+421 900 000 000',
      $locale === 'en' ? 'Example address' : 'Fiktívna adresa',
      $this->mailTemplates->stayTemplate($event, $locale),
      $locale,
      $this->mailTemplates->checkInTime(),
      $hasMap,
    );
    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'], $sample['show_logo'], true, '/assets/images/logo.png', $locale,
    );
  }

  protected function createComponentStayTemplateForm(): Form
  {
    $event = $this->getAction();
    if (!in_array($event, ['rescheduled', 'arrival'], true)) {
      $this->error();
    }

    $locale = $this->editorLocale();
    $form = $this->mailForms->createTemplate($this->mailTemplates->stayTemplate($event, $locale));
    if ($event === 'arrival') {
      $form->addText('check_in_time', 'Čas príchodu (slovenský čas)')
        ->setHtmlType('time')
        ->setRequired('Zadajte čas príchodu.')
        ->setDefaultValue($this->mailTemplates->checkInTime());
      $form->addUpload('map_pdf', 'Mapka k príchodu (PDF, max. 5 MB)')
        ->setHtmlAttribute('accept', 'application/pdf');
      $form->addCheckbox('remove_map', 'Odstrániť uloženú mapku');
    }

    $form->onSuccess[] = function (Form $form) use ($event, $locale): void {
      $restore = $form->getComponent('restore');
      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->mailTemplates->resetStayTemplate($event, $locale);
        $this->flashMessage('Predvolená šablóna bola obnovená.', 'success');
        $this->redirect('this');
      }

      $values = $form->getValues('array');
      $map = null;
      try {
        $upload = $values['map_pdf'] ?? null;
        if ($upload instanceof FileUpload && $upload->hasFile()) {
          if (!$upload->isOk() || $upload->getSize() > 5242880 || $upload->getContentType() !== 'application/pdf') {
            throw new InvalidArgumentException('Nahrajte platný PDF súbor s veľkosťou najviac 5 MB.');
          }
          $map = $upload->getContents();
          if (!is_string($map)) {
            throw new InvalidArgumentException('PDF prílohu sa nepodarilo načítať.');
          }
        }
        $this->mailTemplates->saveStayTemplate(
          $event, (string) $values['subject'], (string) $values['body'], (bool) $values['show_logo'], $locale,
          $event === 'arrival' ? (string) $values['check_in_time'] : null,
          $map, (bool) ($values['remove_map'] ?? false),
        );
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      }

      $this->flashMessage('E-mailová šablóna bola uložená.', 'success');
      $this->redirect('this');
    };

    return $form;
  }

  /**
   * Updates or restores the editable cancellation email template.
   */
  protected function createComponentCancelledTemplateForm(): Form
  {
    $form = $this->mailForms->createTemplate($this->mailTemplates->cancelled($this->editorLocale()));
    $form->onSuccess[] = function (Form $form): void {
      $restore = $form->getComponent('restore');

      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->mailTemplates->resetCancelled($this->editorLocale());
        $this->flashMessage('Predvolená šablóna zrušenia rezervácie bola obnovená.', 'success');
        $this->redirect('this');
      }

      $values = $form->getValues('array');

      try {
        $this->mailTemplates->saveCancelled(
          (string) $values['subject'],
          (string) $values['body'],
          (bool) $values['show_logo'],
          $this->editorLocale(),
        );
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      }

      $this->flashMessage('Šablóna zrušenia rezervácie bola uložená.', 'success');
      $this->redirect('this');
    };
    return $form;
  }

  /**
   * Updates or restores the editable payment-confirmation email template.
   */
  protected function createComponentPaidTemplateForm(): Form
  {
    $form = $this->mailForms->createTemplate($this->mailTemplates->paid($this->editorLocale()));
    
    $form->onSuccess[] = function (Form $form): void {
      $restore = $form->getComponent('restore');

      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->mailTemplates->resetPaid($this->editorLocale());
        $this->flashMessage('Predvolená šablóna potvrdenia úhrady bola obnovená.', 'success');
        $this->redirect('this');
      }

      $values = $form->getValues('array');

      try {
        $this->mailTemplates->savePaid(
          (string) $values['subject'],
          (string) $values['body'],
          (bool) $values['show_logo'],
          $this->editorLocale(),
        );
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      }

      $this->flashMessage('Šablóna potvrdenia úhrady bola uložená.', 'success');
      $this->redirect('this');
    };

    return $form;
  }

  /**
   * Saves or restores the administrator's confirmation email template.
   */
  protected function createComponentConfirmedTemplateForm(): Form
  {
    $form = $this->mailForms->createTemplate($this->mailTemplates->confirmed($this->editorLocale()));
    $form->onSuccess[] = function (Form $form): void {
      $restore = $form->getComponent('restore');

      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->mailTemplates->resetConfirmed($this->editorLocale());
        $this->flashMessage('Predvolená šablóna potvrdenia bola obnovená.', 'success');
        $this->redirect('this');
      }

      $values = $form->getValues('array');
      
      try {
        $this->mailTemplates->saveConfirmed(
          (string) $values['subject'],
          (string) $values['body'],
          (bool) $values['show_logo'],
          $this->editorLocale(),
        );
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      }

      $this->flashMessage('Šablóna potvrdenia rezervácie bola uložená.', 'success');
      $this->redirect('this');
    };
    return $form;
  }

  /**
   * Admin editor; form markup is owned by app/Forms.
   */
  protected function createComponentReceivedTemplateForm(): Form
  {
    $form = $this->mailForms->createTemplate($this->mailTemplates->received($this->editorLocale()));
    $form->onSuccess[] = function (Form $form): void {
      $restore = $form->getComponent('restore');
      
      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->mailTemplates->resetReceived($this->editorLocale());
        $this->flashMessage('Predvolena sablona bola obnovena.', 'success');
        $this->redirect('this');
      }

      $values = $form->getValues('array');
      try {
        $this->mailTemplates->saveReceived(
          (string) $values['subject'],
          (string) $values['body'],
          (bool) $values['show_logo'],
          $this->editorLocale(),
        );
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      }

      $this->flashMessage('Sablona bola ulozena.', 'success');
      $this->redirect('this');
    };
    return $form;
  }

  /**
   * Admin-editable payment email text and branding.
   *
   * @return Form
   */
  protected function createComponentEmailTemplateForm(): Form
  {
    $template = $this->payments->emailTemplate() ?? PaymentEmailTemplate::defaults();
    $form = $this->forms->createEmailTemplate($template);
    $form->onSuccess[] = function (Form $form): void {
      $restore = $form->getComponent('restore');
      
      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->payments->resetEmailTemplate();
        $this->flashMessage('Predvolená e-mailová šablóna bola obnovená.', 'success');
        $this->redirect('this');
      }

      $values = $form->getValues('array');
      
      try {
        $this->payments->saveEmailTemplate(
          (string) $values['subject'],
          (string) $values['body'],
          (bool) $values['show_logo'],
        );
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      }

      $this->flashMessage('E-mailová šablóna bola uložená.', 'success');
      $this->redirect('this');
    };
    return $form;
  }

  /**
   * Builds a protected form that does not prefill imaginary account details.
   *
   * @return Form Payment-settings form.
   */
  protected function createComponentSettingsForm(): Form
  {
    $form = $this->forms->createSettings($this->payments->settings());
    $form->onSuccess[] = function (Form $form): void {
      $values = $form->getValues('array');

      try {
        $this->payments->saveSettings(
          (string) $values['iban'],
          (string) $values['account_holder'],
          (string) $values['bic'],
        );
      } catch (InvalidArgumentException $error) {
        $form->addError($error->getMessage());
        return;
      }
      
      $this->flashMessage('Platobné údaje boli uložené.', 'success');
      $this->redirect('this');
    };
    return $form;
  }
}
