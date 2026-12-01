<?php

declare(strict_types=1);

namespace App\Model;

use App\Helpers\BookingRequestEmailTemplate;
use App\Components\Mail\BookingConfirmationEmailTemplate;
use App\Components\Mail\BookingPaymentReceivedEmailTemplate;
use App\Components\Mail\BookingCancellationEmailTemplate;
use App\Components\Mail\BookingMailEnglishDefaults;
use App\Infrastructure\Database\ConnectionFactory;
use Nette\Database\Explorer;

/**
 * Shared storage for editable transactional email templates.
 * Additional template types can reuse this repository.
 */
final class MailTemplateRepository
{
  private readonly Explorer $database;

  /** Preserves existing Slovak keys and separates editable English templates. */
  private static function key(string $event, string $locale): string
  {
    if (!in_array($locale, ['sk', 'en'], true)) {
      throw new \InvalidArgumentException('Unsupported email template locale.');
    }
    return $event . ($locale === 'en' ? '_en' : '');
  }

  public function __construct(ConnectionFactory $connections)
  {
    $this->database = $connections->createExplorer();
  }

  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public function received(string $locale = 'sk'): array
  {
    $row = $this->database->query(
      'SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?',
      self::key('received', $locale),
    )->fetch();

    return $row === null ? ($locale === 'en' ? BookingMailEnglishDefaults::forEvent('received') : BookingRequestEmailTemplate::defaults()) : [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }

  public function saveReceived(string $subject, string $body, bool $showLogo, string $locale = 'sk'): void
  {
    BookingRequestEmailTemplate::validate($subject, $body);
    $this->database->query(
      'INSERT INTO booking_mail_templates (template_key, subject, body, show_logo, updated_at)'
      . ' VALUES (?, ?, ?, ?, now()) ON CONFLICT (template_key) DO UPDATE SET'
      . ' subject = EXCLUDED.subject, body = EXCLUDED.body,'
      . ' show_logo = EXCLUDED.show_logo, updated_at = now()',
      self::key('received', $locale), $subject, $body, $showLogo,
    );
  }

  public function resetReceived(string $locale = 'sk'): void
  {
    $this->database->query('DELETE FROM booking_mail_templates WHERE template_key = ?', self::key('received', $locale));
  }

  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public function confirmed(string $locale = 'sk'): array
  {
    $row = $this->database->query(
      'SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?',
      self::key('confirmed', $locale),
    )->fetch();

    return $row === null ? ($locale === 'en' ? BookingMailEnglishDefaults::forEvent('confirmed') : BookingConfirmationEmailTemplate::defaults()) : [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }

  public function saveConfirmed(string $subject, string $body, bool $showLogo, string $locale = 'sk'): void
  {
    BookingConfirmationEmailTemplate::validate($subject, $body);
    $this->database->query(
      'INSERT INTO booking_mail_templates (template_key, subject, body, show_logo, updated_at)'
      . ' VALUES (?, ?, ?, ?, now()) ON CONFLICT (template_key) DO UPDATE SET'
      . ' subject = EXCLUDED.subject, body = EXCLUDED.body,'
      . ' show_logo = EXCLUDED.show_logo, updated_at = now()',
      self::key('confirmed', $locale), $subject, $body, $showLogo,
    );
  }

  public function resetConfirmed(string $locale = 'sk'): void
  {
    $this->database->query('DELETE FROM booking_mail_templates WHERE template_key = ?', self::key('confirmed', $locale));
  }
  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public function paid(string $locale = 'sk'): array
  {
    $row = $this->database->query(
      'SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?',
      self::key('paid', $locale),
    )->fetch();

    return $row === null ? ($locale === 'en' ? BookingMailEnglishDefaults::forEvent('paid') : BookingPaymentReceivedEmailTemplate::defaults()) : [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }

  public function savePaid(string $subject, string $body, bool $showLogo, string $locale = 'sk'): void
  {
    BookingPaymentReceivedEmailTemplate::validate($subject, $body);
    $this->database->query(
      'INSERT INTO booking_mail_templates (template_key, subject, body, show_logo, updated_at)'
      . ' VALUES (?, ?, ?, ?, now()) ON CONFLICT (template_key) DO UPDATE SET'
      . ' subject = EXCLUDED.subject, body = EXCLUDED.body,'
      . ' show_logo = EXCLUDED.show_logo, updated_at = now()',
      self::key('paid', $locale), $subject, $body, $showLogo,
    );
  }

  public function resetPaid(string $locale = 'sk'): void
  {
    $this->database->query('DELETE FROM booking_mail_templates WHERE template_key = ?', self::key('paid', $locale));
  }

  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public function cancelled(string $locale = 'sk'): array
  {
    $row = $this->database->query(
      'SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?',
      self::key('cancelled', $locale),
    )->fetch();
    
    return $row === null ? ($locale === 'en' ? BookingMailEnglishDefaults::forEvent('cancelled') : BookingCancellationEmailTemplate::defaults()) : [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }

  public function saveCancelled(string $subject, string $body, bool $showLogo, string $locale = 'sk'): void
  {
    BookingCancellationEmailTemplate::validate($subject, $body);
    $this->database->query(
      'INSERT INTO booking_mail_templates (template_key, subject, body, show_logo, updated_at)'
      . ' VALUES (?, ?, ?, ?, now()) ON CONFLICT (template_key) DO UPDATE SET'
      . ' subject = EXCLUDED.subject, body = EXCLUDED.body,'
      . ' show_logo = EXCLUDED.show_logo, updated_at = now()',
      self::key('cancelled', $locale), $subject, $body, $showLogo,
    );
  }

  public function resetCancelled(string $locale = 'sk'): void
  {
    $this->database->query('DELETE FROM booking_mail_templates WHERE template_key = ?', self::key('cancelled', $locale));
  }
}
