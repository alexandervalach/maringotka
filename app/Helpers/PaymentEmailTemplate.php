<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Model\BookingPaymentDetails;
use InvalidArgumentException;

/**
 * Default editable email text, placeholder expansion and safe HTML rendering.
 * No SMTP transport or database access.
 */
final class PaymentEmailTemplate
{
  private const DEFAULT_SUBJECT = 'Platobné údaje k rezervácii č. {{booking_id}}';

  /** Reads the default text from its Markdown asset, never from PHP. */
  private static function defaultBody(): string
  {
    $body = @file_get_contents(__DIR__ . '/../Components/Mail/payment-instructions.md');

    if ($body === false) {
      throw new \RuntimeException('Chýba predvolená Markdown šablóna platobných údajov.');
    }

    return rtrim($body, "\r\n");
  }

  /**
   * @return array{subject: string, body: string, show_logo: bool}
   */
  public static function defaults(): array
  {
    return [
      'subject' => self::DEFAULT_SUBJECT,
      'body' => self::defaultBody(),
      'show_logo' => true,
    ];
  }

  /**
   * @return void
   */
  public static function validateTemplate(string $subject, string $body): void
  {
    if (trim($subject) === '' || strlen($subject) > 180 || strpbrk($subject, "\r\n") !== false) {
      throw new InvalidArgumentException('Predmet musí mať najviac 180 znakov a nesmie obsahovať nový riadok.');
    }

    if (trim($body) === '' || strlen($body) > 10000) {
      throw new InvalidArgumentException('Text e-mailu musí mať najviac 10 000 znakov.');
    }

    foreach (['{{holder}}', '{{iban}}', '{{amount}}', '{{variable_symbol}}'] as $required) {
      if (!str_contains($body, $required)) {
        throw new InvalidArgumentException('V texte chýba povinná značka ' . $required . '.');
      }
    }

    foreach ([$subject, $body] as $text) {
      preg_match_all('/\{\{([^{}]*)\}\}/u', $text, $matches);
      foreach ($matches[1] as $placeholder) {
        if (!in_array($placeholder, ['booking_id', 'holder', 'iban', 'bic', 'amount', 'variable_symbol'], true)) {
          throw new InvalidArgumentException('Neznáma značka {{' . $placeholder . '}}.');
        }
      }
    }
  }

  /**
   * @param array{subject: string, body: string, show_logo: bool}|null $template
   * @return array{subject: string, body: string, html: string, show_logo: bool}
   */
  public static function content(
    int $bookingId,
    string $holder,
    string $iban,
    ?string $bic,
    int $cents,
    string $variableSymbol,
    ?array $template = null,
  ): array {
    $template ??= self::defaults();
    self::validateTemplate($template['subject'], $template['body']);

    $values = [
      '{{booking_id}}' => (string) $bookingId,
      '{{holder}}' => $holder,
      '{{iban}}' => $iban,
      '{{bic}}' => $bic ?: '—',
      '{{amount}}' => BookingPaymentDetails::amount($cents),
      '{{variable_symbol}}' => $variableSymbol,
    ];

    $subject = strtr($template['subject'], $values);

    // When no BIC is configured, omit the optional BIC line entirely.
    $bodyTemplate = $template['body'];

    if ($bic === null || $bic === '') {
      $bodyTemplate = preg_replace('/^BIC: \{\{bic\}\}\n?/m', '', $bodyTemplate) ?? $bodyTemplate;
    }

    $body = strtr($bodyTemplate, $values);

    return [
      'subject' => $subject,
      'body' => self::plainText($body),
      'html' => self::renderMarkdown($body),
      'show_logo' => $template['show_logo'],
    ];
  }

  /**
   * Plain-text fallback for the browser's mailto action.
   *
   * @param array{subject: string, body: string, show_logo: bool}|null $template
   * @return string
   */
  public static function body(
    int $bookingId,
    string $holder,
    string $iban,
    ?string $bic,
    int $cents,
    string $variableSymbol,
    ?array $template = null,
  ): string {
    return self::content($bookingId, $holder, $iban, $bic, $cents, $variableSymbol, $template)['body'];
  }

  /**
   * Plain-text alternative: Markdown tables become readable price lines.
   * Non-table templates retain their previous text formatting.
   */
  public static function plainText(string $text): string
  {
    $parts = preg_split('/(\n{2,})/', str_replace(["\r\n", "\r"], "\n", $text), -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    foreach ($parts as $index => $part) {
      $table = self::parseTable($part);
      if ($table === null) {
        continue;
      }
      $rows = [];
      foreach ($table['rows'] as $cells) {
        $label = $cells[0];
        $last = $cells[count($cells) - 1];
        if (count($cells) === 3 && $cells[1] !== '') {
          $rows[] = $label . ': ' . $cells[1] . ' = ' . $last;
        } else {
          $rows[] = $label . ': ' . $last;
        }
      }
      $parts[$index] = implode("\n", $rows);
    }
    $text = implode('', $parts);
    $text = preg_replace('/^# /m', '', $text) ?? $text;
    return str_replace(['**', '*'], '', $text);
  }

  /**
   * Renders limited, safely escaped Markdown, including email-compatible tables.
   * No arbitrary HTML, links or images are accepted.
   */
  public static function renderMarkdown(string $text): string
  {
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $blocks = preg_split('/\n{2,}/', trim($text)) ?: [];
    $html = '';

    foreach ($blocks as $block) {
      $table = self::parseTable($block);
      if ($table !== null) {
        $html .= self::renderTable($table);
      } elseif (str_starts_with($block, '# ')) {
        $html .= '<h2>' . self::renderInline(substr($block, 2)) . '</h2>';
      } else {
        $html .= '<p>' . str_replace("\n", '<br>', self::renderInline($block)) . '</p>';
      }
    }
    return $html;
  }

  private static function renderInline(string $text): string
  {
    $safe = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $safe = preg_replace('/\*\*([^*\n]+)\*\*/u', '<strong>$1</strong>', $safe) ?? $safe;
    return preg_replace('/(?<!\*)\*([^*\n]+)\*(?!\*)/u', '<em>$1</em>', $safe) ?? $safe;
  }

  /**
   * Recognizes only pipe-delimited Markdown tables with a valid separator row.
   * An invalid or partial table is rendered as escaped plain text.
   *
   * @return array{header:list<string>, rows:list<list<string>>}|null
   */
  private static function parseTable(string $block): ?array
  {
    $lines = explode("\n", trim($block));
    if (count($lines) < 3) {
      return null;
    }
    $header = self::tableCells($lines[0]);
    $separators = self::tableCells($lines[1]);
    if ($header === null || $separators === null || count($header) < 2 || count($header) > 5
      || count($header) !== count($separators)) {
      return null;
    }
    foreach ($separators as $separator) {
      if (preg_match('/^:?-{3,}:?$/', $separator) !== 1) {
        return null;
      }
    }
    $rows = [];
    foreach (array_slice($lines, 2) as $line) {
      $cells = self::tableCells($line);
      if ($cells === null || count($cells) !== count($header)) {
        return null;
      }
      $rows[] = $cells;
    }
    return ['header' => $header, 'rows' => $rows];
  }

  /** @return list<string>|null */
  private static function tableCells(string $line): ?array
  {
    $line = trim($line);
    if (!str_starts_with($line, '|') || !str_ends_with($line, '|')) {
      return null;
    }
    return array_map('trim', explode('|', substr($line, 1, -1)));
  }

  /** @param array{header:list<string>, rows:list<list<string>>} $table */
  private static function renderTable(array $table): string
  {
    $html = '<table cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;'
      . 'margin:14px 0 20px;font-size:14px;line-height:1.45;color:#263c31">';
    $html .= '<thead><tr>';
    
    foreach ($table['header'] as $index => $cell) {
      $align = $index === 0 ? 'left' : 'right';
      $html .= '<th scope="col" style="padding:9px 10px;text-align:' . $align
        . ';background:#eef1eb;border-bottom:2px solid #b7c6b7;font-weight:700">'
        . self::renderInline($cell) . '</th>';
    }

    $html .= '</tr></thead><tbody>';

    foreach ($table['rows'] as $row) {
      $html .= '<tr>';
      foreach ($row as $index => $cell) {
        $align = $index === 0 ? 'left' : 'right';
        $html .= '<td style="padding:9px 10px;text-align:' . $align
          . ';vertical-align:top;border-bottom:1px solid #e1e6dd">'
          . self::renderInline($cell) . '</td>';
      }
      $html .= '</tr>';
    }

    return $html . '</tbody></table>';
  }

  /**
   * Creates the branded email body. The same HTML is used for preview and SMTP.
   *
   * @return string
   */
  public static function htmlDocument(
    string $bodyHtml,
    bool $showLogo,
    bool $logoExists = true,
    string $logoSrc = 'logo.png',
    string $locale = 'sk',
  ): string
  {
    $logo = $showLogo && $logoExists
      ? '<img src="' . htmlspecialchars($logoSrc, ENT_QUOTES, 'UTF-8') . '" alt="Maringotka na Závadke" width="160" style="max-width:160px;height:auto;display:block;margin-top:24px">'
      : '';
    $language = $locale === 'en' ? 'en' : 'sk';

    return '<!doctype html><html lang="' . $language . '"><head><meta charset="UTF-8"></head>'
      . '<body style="margin:0;padding:24px;background:#f7f6f1;font-family:Arial,sans-serif;color:#263c31">'
      . '<div style="max-width:620px;margin:auto;padding:30px;background:#fff;border:1px solid #e7e3d8;border-radius:12px">'
      . '<div style="font-size:15px;line-height:1.7">' . $bodyHtml . '</div>' . $logo
      . '<p style="margin-top:32px;padding-top:16px;border-top:1px solid #eee;font-size:12px;color:#68766d">Maringotka na Závadke</p>'
      . '</div></body></html>';
  }
}
