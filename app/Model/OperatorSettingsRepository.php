<?php

declare(strict_types=1);

namespace App\Model;

use App\Infrastructure\Database\ConnectionFactory;
use InvalidArgumentException;

/** Public operator identity shared by both legal pages and all languages. */
final class OperatorSettingsRepository extends Repository
{
  /** @var array<string, string> */
  public const DEFAULTS = [
    'trade_name' => '',
    'registered_address' => '',
    'ico' => '',
    'responsible_person' => '',
    'establishment' => '',
    'establishment_address' => '',
  ];

  /** @var array<string, string> */
  private const SETTING_KEYS = [
    'trade_name' => 'operator_trade_name',
    'registered_address' => 'operator_registered_address',
    'ico' => 'operator_ico',
    'responsible_person' => 'operator_responsible_person',
    'establishment' => 'operator_establishment',
    'establishment_address' => 'operator_establishment_address',
  ];

  /** @var array<string, int> */
  public const MAX_LENGTHS = [
    'trade_name' => 200,
    'registered_address' => 500,
    'ico' => 32,
    'responsible_person' => 200,
    'establishment' => 200,
    'establishment_address' => 500,
  ];

  public function __construct(ConnectionFactory $connections)
  {
    parent::__construct($connections->createExplorer(), 'public_settings');
  }

  /** @return array<string, string> Current values, empty until configured. */
  public function getDetails(): array
  {
    $details = self::DEFAULTS;
    $fieldsByKey = array_flip(self::SETTING_KEYS);
    foreach ($this->getTable()->where('key', array_values(self::SETTING_KEYS)) as $row) {
      $key = (string) $row['key'];
      if (isset($fieldsByKey[$key])) {
        $details[$fieldsByKey[$key]] = (string) $row['value'];
      }
    }

    return $details;
  }

  /** @return array<string, string>|null Complete public identity, or null until configured. */
  public function getPublicDetails(): ?array
  {
    try {
      return self::validateAndNormalize($this->getDetails());
    } catch (InvalidArgumentException) {
      return null;
    }
  }

  /** @param array<string, string> $details */
  public function save(array $details): void
  {
    $normalized = self::validateAndNormalize($details);
    $this->transaction(function () use ($normalized): void {
      foreach (self::SETTING_KEYS as $field => $key) {
        $this->database->query(
          'INSERT INTO public_settings (key, value) VALUES (?, ?) '
          . 'ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
          $key,
          $normalized[$field],
        );
      }
    });
  }

  /**
   * @param array<string, string> $details
   * @return array<string, string>
   * @throws InvalidArgumentException
   */
  public static function validateAndNormalize(array $details): array
  {
    $normalized = [];
    foreach (self::MAX_LENGTHS as $field => $maxLength) {
      $value = trim($details[$field] ?? '');
      if ($value === ''
        || mb_strlen($value) > $maxLength
        || preg_match('/[\x00-\x1F\x7F]/u', $value) !== 0
        || preg_match('/\A[\p{Z}\s]+\z/u', $value) === 1) {
        throw new InvalidArgumentException('Vyplňte všetky údaje prevádzkovateľa v platnom formáte.');
      }
      $normalized[$field] = $value;
    }

    $ico = preg_replace('/\p{Zs}+/u', '', $normalized['ico']);
    if ($ico === null || preg_match('/\A[0-9]{8}\z/', $ico) !== 1) {
      throw new InvalidArgumentException('IČO musí obsahovať presne 8 číslic.');
    }
    $normalized['ico'] = $ico;

    return $normalized;
  }
}
