<?php

declare(strict_types=1);

namespace App\Model;

use App\Helpers\BookingRequestEmailTemplate;
use App\Components\Mail\BookingConfirmationEmailTemplate;
use App\Components\Mail\BookingPaymentReceivedEmailTemplate;
use App\Components\Mail\BookingCancellationEmailTemplate;
use App\Components\Mail\BookingMailEnglishDefaults;
use App\Components\Mail\BookingStayEmailTemplate;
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

  /** @return array{subject: string, body: string, show_logo: bool} */
  public function stayTemplate(string $event, string $locale): array
  {
    $defaults = BookingStayEmailTemplate::defaults($event, $locale);
    $row = $this->database->query(
      'SELECT subject, body, show_logo FROM booking_mail_templates WHERE template_key = ?',
      self::key($event, $locale),
    )->fetch();

    return $row === null ? $defaults : [
      'subject' => (string) $row['subject'],
      'body' => (string) $row['body'],
      'show_logo' => (bool) $row['show_logo'],
    ];
  }

  public function saveStayTemplate(string $event, string $subject, string $body, bool $showLogo, string $locale, ?string $checkInTime = null, ?string $mapPdf = null, bool $removeMap = false): void
  {
    BookingStayEmailTemplate::validate($event, $subject, $body);
    if ($checkInTime !== null) {
      BookingStayEmailTemplate::validateCheckInTime($checkInTime);
    }

    if ($mapPdf !== null && (strlen($mapPdf) > 5242880 || !str_starts_with($mapPdf, '%PDF-'))) {
      throw new \InvalidArgumentException('Príloha musí byť PDF do 5 MB.');
    }
    $this->database->beginTransaction();
    try {
      $this->database->query(
        'INSERT INTO booking_mail_templates (template_key, subject, body, show_logo, updated_at)'
        . ' VALUES (?, ?, ?, ?, now()) ON CONFLICT (template_key) DO UPDATE SET'
        . ' subject = EXCLUDED.subject, body = EXCLUDED.body,'
        . ' show_logo = EXCLUDED.show_logo, updated_at = now()',
        self::key($event, $locale), $subject, $body, $showLogo,
      );
      if ($event === 'arrival' && $checkInTime !== null) {
        $this->database->query(
          "INSERT INTO public_settings (key, value) VALUES ('booking_check_in_time', ?)"
          . ' ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
          $checkInTime,
        );
      }
      if ($event === 'arrival') {
        if ($mapPdf !== null) {
          $this->database->query(
            "INSERT INTO booking_arrival_attachment (id, document) VALUES (1, decode(?, 'base64'))"
            . ' ON CONFLICT (id) DO UPDATE SET document = EXCLUDED.document',
            base64_encode($mapPdf),
          );
        } elseif ($removeMap) {
          $this->database->query('DELETE FROM booking_arrival_attachment WHERE id = 1');
        }
      }
      $this->database->commit();
    } catch (\Throwable $error) {
      $this->database->rollBack();
      throw $error;
    }
  }

  public function resetStayTemplate(string $event, string $locale): void
  {
    BookingStayEmailTemplate::placeholders($event);
    $this->database->query('DELETE FROM booking_mail_templates WHERE template_key = ?', self::key($event, $locale));
  }

  public function checkInTime(): string
  {
    $row = $this->database->query("SELECT value FROM public_settings WHERE key = 'booking_check_in_time'")->fetch();
    return $row === null ? BookingStayEmailTemplate::DEFAULT_CHECK_IN_TIME : (string) $row['value'];
  }

  public function hasArrivalAttachment(): bool
  {
    return $this->database->query('SELECT id FROM booking_arrival_attachment WHERE id = 1')->fetch() !== null;
  }

  public function hasSavedStayTemplate(string $event, string $locale): bool
  {
    BookingStayEmailTemplate::placeholders($event);
    return $this->database->query(
      'SELECT template_key FROM booking_mail_templates WHERE template_key = ?',
      self::key($event, $locale),
    )->fetch() !== null;
  }
}
