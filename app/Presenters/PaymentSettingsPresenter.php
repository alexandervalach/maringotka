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
use App\Forms\PaymentSettingsFormFactory;
use App\Helpers\PaymentEmailTemplate;
use InvalidArgumentException;
use Nette\Application\UI\Form;

/**
 * Admin-only maintenance of the bank account used for manual payments.
 */
final class PaymentSettingsPresenter extends BasePresenter
{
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
      '2099000001',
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
    $template = $this->mailTemplates->received();
    $sample = BookingRequestEmailTemplate::content([
      'booking_id' => 42,
      'guest_name' => 'Testovaci host',
      'arrival_date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
      'departure_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
    ], [
      '- Prva noc: 1 × 100,00 € = 100,00 €',
      '- Doplnok: 1 × 15,00 € = 15,00 €',
      'Spolu: 115,00 €',
    ], 'kontakt@example.test', $template);
    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'], $sample['show_logo'], true, '/assets/images/logo.png',
    );
  }

  /**
   * Shows the editable confirmation email using fictional preview data.
   */
  public function renderConfirmed(): void
  {
    $sample = BookingConfirmationEmailTemplate::content([
      'booking_id' => 42,
      'guest_name' => 'Testovaci host',
      'arrival_date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
      'departure_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
    ], [
      '- Prvá noc: 1 × 100,00 € = 100,00 €',
      '- Doplnok: 1 × 15,00 € = 15,00 €',
      'Spolu: 115,00 €',
    ], 'kontakt@example.test',
      "Platbu možno vykonať po prijatí platobných údajov.\n\nPríjemca: Fiktivny prijemca\nIBAN: testovací údaj (neplatný)\nSuma: 115.00 EUR\nVS: 2099000042",
      $this->mailTemplates->confirmed(),
    );
    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'], $sample['show_logo'], true, '/assets/images/logo.png',
    );
  }

  /**
   * Shows the fourth email template using strictly fictional preview data.
   */
  public function renderPaid(): void
  {
    $sample = BookingPaymentReceivedEmailTemplate::content([
      'booking_id' => 42,
      'guest_name' => 'Testovací hosť',
      'arrival_date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
      'departure_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
    ], '2099-06-F000042', 12000, $this->mailTemplates->paid());
    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'], $sample['show_logo'], true, '/assets/images/logo.png',
    );
  }

  /**
   * Previews the cancellation email with fictional guest and booking data.
   */
  public function renderCancelled(): void
  {
    $sample = BookingCancellationEmailTemplate::content([
      'booking_id' => 42,
      'guest_name' => 'Testovací hosť',
      'arrival_date' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
      'departure_date' => (new \DateTimeImmutable('tomorrow'))->format('Y-m-d'),
      'decision_reason' => 'Termín bol zrušený po dohode s hosťom.',
    ], [
      '- Prvá noc: 1 × 100,00 € = 100,00 €',
      '- Doplnok: 1 × 15,00 € = 15,00 €',
      'Spolu: 115,00 €',
    ], 'kontakt@example.test', '+421 900 000 000', $this->mailTemplates->cancelled());
    $this->template->emailPreviewSubject = $sample['subject'];
    $this->template->emailPreviewHtml = PaymentEmailTemplate::htmlDocument(
      $sample['html'], $sample['show_logo'], true, '/assets/images/logo.png',
    );
  }

  /**
   * Updates or restores the editable cancellation email template.
   */
  protected function createComponentCancelledTemplateForm(): Form
  {
    $form = $this->mailForms->createTemplate($this->mailTemplates->cancelled());
    $form->onSuccess[] = function (Form $form): void {
      $restore = $form->getComponent('restore');
      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->mailTemplates->resetCancelled();
        $this->flashMessage('Predvolená šablóna zrušenia rezervácie bola obnovená.', 'success');
        $this->redirect('this');
      }
      $values = $form->getValues('array');
      try {
        $this->mailTemplates->saveCancelled(
          (string) $values['subject'],
          (string) $values['body'],
          (bool) $values['show_logo'],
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
    $form = $this->mailForms->createTemplate($this->mailTemplates->paid());
    $form->onSuccess[] = function (Form $form): void {
      $restore = $form->getComponent('restore');
      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->mailTemplates->resetPaid();
        $this->flashMessage('Predvolená šablóna potvrdenia úhrady bola obnovená.', 'success');
        $this->redirect('this');
      }
      $values = $form->getValues('array');
      try {
        $this->mailTemplates->savePaid(
          (string) $values['subject'],
          (string) $values['body'],
          (bool) $values['show_logo'],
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
    $form = $this->mailForms->createTemplate($this->mailTemplates->confirmed());
    $form->onSuccess[] = function (Form $form): void {
      $restore = $form->getComponent('restore');
      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->mailTemplates->resetConfirmed();
        $this->flashMessage('Predvolená šablóna potvrdenia bola obnovená.', 'success');
        $this->redirect('this');
      }
      $values = $form->getValues('array');
      try {
        $this->mailTemplates->saveConfirmed(
          (string) $values['subject'],
          (string) $values['body'],
          (bool) $values['show_logo'],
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
    $form = $this->mailForms->createTemplate($this->mailTemplates->received());
    $form->onSuccess[] = function (Form $form): void {
      $restore = $form->getComponent('restore');
      if ($restore instanceof \Nette\Forms\Controls\SubmitButton && $restore->isSubmittedBy()) {
        $this->mailTemplates->resetReceived();
        $this->flashMessage('Predvolena sablona bola obnovena.', 'success');
        $this->redirect('this');
      }
      $values = $form->getValues('array');
      try {
        $this->mailTemplates->saveReceived(
          (string) $values['subject'],
          (string) $values['body'],
          (bool) $values['show_logo'],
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
