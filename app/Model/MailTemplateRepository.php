<?php

declare(strict_types=1);

namespace App\Model;

use App\Helpers\BookingRequestEmailTemplate;
use App\Components\Mail\BookingConfirmationEmailTemplate;
use App\Components\Mail\BookingPaymentReceivedEmailTemplate;
use App\Components\Mail\BookingCancellationEmailTemplate;
use App\Infrastructure\Database\ConnectionFactory;
use Nette\Database\Explorer;

/**
 * Shared storage for editable transactional email templates.
 * Additional template types can reuse this repository.
 */
final class MailTemplateRepository
{
  private readonly Explorer $database;

  public function __construct(ConnectionFactory $connections)
  {
    $this->database = $connections->createExplorer();
  }

  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public function received(): array
  {
    $row = $this->database->query(
      'SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?',
      'received',
    )->fetch();
    return $row === null ? BookingRequestEmailTemplate::defaults() : [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }

  public function saveReceived(string $subject, string $body, bool $showLogo): void
  {
    BookingRequestEmailTemplate::validate($subject, $body);
    $this->database->query(
      'INSERT INTO booking_mail_templates (template_key, subject, body, show_logo, updated_at)'
      . ' VALUES (?, ?, ?, ?, now()) ON CONFLICT (template_key) DO UPDATE SET'
      . ' subject = EXCLUDED.subject, body = EXCLUDED.body,'
      . ' show_logo = EXCLUDED.show_logo, updated_at = now()',
      'received', $subject, $body, $showLogo,
    );
  }

  public function resetReceived(): void
  {
    $this->database->query('DELETE FROM booking_mail_templates WHERE template_key = ?', 'received');
  }

  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public function confirmed(): array
  {
    $row = $this->database->query(
      'SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?',
      'confirmed',
    )->fetch();
    return $row === null ? BookingConfirmationEmailTemplate::defaults() : [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }

  public function saveConfirmed(string $subject, string $body, bool $showLogo): void
  {
    BookingConfirmationEmailTemplate::validate($subject, $body);
    $this->database->query(
      'INSERT INTO booking_mail_templates (template_key, subject, body, show_logo, updated_at)'
      . ' VALUES (?, ?, ?, ?, now()) ON CONFLICT (template_key) DO UPDATE SET'
      . ' subject = EXCLUDED.subject, body = EXCLUDED.body,'
      . ' show_logo = EXCLUDED.show_logo, updated_at = now()',
      'confirmed', $subject, $body, $showLogo,
    );
  }

  public function resetConfirmed(): void
  {
    $this->database->query('DELETE FROM booking_mail_templates WHERE template_key = ?', 'confirmed');
  }
  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public function paid(): array
  {
    $row = $this->database->query(
      'SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?',
      'paid',
    )->fetch();
    return $row === null ? BookingPaymentReceivedEmailTemplate::defaults() : [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }

  public function savePaid(string $subject, string $body, bool $showLogo): void
  {
    BookingPaymentReceivedEmailTemplate::validate($subject, $body);
    $this->database->query(
      'INSERT INTO booking_mail_templates (template_key, subject, body, show_logo, updated_at)'
      . ' VALUES (?, ?, ?, ?, now()) ON CONFLICT (template_key) DO UPDATE SET'
      . ' subject = EXCLUDED.subject, body = EXCLUDED.body,'
      . ' show_logo = EXCLUDED.show_logo, updated_at = now()',
      'paid', $subject, $body, $showLogo,
    );
  }

  public function resetPaid(): void
  {
    $this->database->query('DELETE FROM booking_mail_templates WHERE template_key = ?', 'paid');
  }

  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public function cancelled(): array
  {
    $row = $this->database->query(
      'SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?',
      'cancelled',
    )->fetch();
    return $row === null ? BookingCancellationEmailTemplate::defaults() : [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }

  public function saveCancelled(string $subject, string $body, bool $showLogo): void
  {
    BookingCancellationEmailTemplate::validate($subject, $body);
    $this->database->query(
      'INSERT INTO booking_mail_templates (template_key, subject, body, show_logo, updated_at)'
      . ' VALUES (?, ?, ?, ?, now()) ON CONFLICT (template_key) DO UPDATE SET'
      . ' subject = EXCLUDED.subject, body = EXCLUDED.body,'
      . ' show_logo = EXCLUDED.show_logo, updated_at = now()',
      'cancelled', $subject, $body, $showLogo,
    );
  }

  public function resetCancelled(): void
  {
    $this->database->query('DELETE FROM booking_mail_templates WHERE template_key = ?', 'cancelled');
  }
}
