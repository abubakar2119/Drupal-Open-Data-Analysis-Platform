<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\RawResponse;

/**
 * What a piece of data says about an area, before it is matched to the list.
 *
 * A data response names an area twice: "countryiso3code" is the 3-letter code,
 * and "country.id" is the 2-letter code. The income groups have only the
 * second, with an empty first. A reference holds both as they came, so that
 * AreaDirectory can match the area without anyone filling in a code.
 */
final readonly class AreaReference {

  /**
   * Constructs a reference.
   *
   * @param string $iso3
   *   The 3-letter code, or the empty string when the data gave none.
   * @param string $iso2
   *   The 2-letter code, or the empty string when the data gave none.
   * @param string|null $name
   *   The name the data gave the area, if any. It is only used as a check.
   * @param string|null $given
   *   The text a reference was made from, when it was not a usable code. It is
   *   only used in messages.
   */
  public function __construct(
    public string $iso3,
    public string $iso2,
    public ?string $name = NULL,
    public ?string $given = NULL,
  ) {}

  /**
   * Makes a reference from one area code.
   *
   * Three characters are taken as the 3-letter code, two as the 2-letter code.
   * The code is read in capital letters, as area codes always are. Anything
   * else gives a reference with no code, which cannot be resolved and says so.
   */
  public static function fromCode(string $code): self {
    $upper = strtoupper($code);
    return match (TRUE) {
      preg_match('/^[A-Z0-9]{3}$/', $upper) === 1 => new self($upper, ''),
      preg_match('/^[A-Z0-9]{2}$/', $upper) === 1 => new self('', $upper),
      default => new self('', '', NULL, $code),
    };
  }

  /**
   * Makes a reference from one record of an observations response.
   *
   * @param array<mixed> $record
   *   The record, as the API sent it.
   */
  public static function fromObservation(array $record): self {
    $country = $record['country'] ?? NULL;
    $country = is_array($country) ? $country : [];
    $iso3 = $record['countryiso3code'] ?? NULL;
    $iso2 = $country['id'] ?? NULL;
    $name = $country['value'] ?? NULL;
    $name = is_string($name) ? trim($name) : '';

    return new self(
      is_string($iso3) ? $iso3 : '',
      is_string($iso2) ? $iso2 : '',
      $name === '' ? NULL : $name,
    );
  }

  /**
   * Returns the different areas an observations response is about.
   *
   * Each area is listed once, in the order it first appears. The response must
   * have passed validation.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\AreaReference>
   *   The references.
   */
  public static function distinctIn(RawResponse $response): array {
    $payload = $response->payload;
    if ($response->kind !== DataKind::Observations || !is_array($payload) || !is_array($payload[1] ?? NULL)) {
      return [];
    }

    $references = [];
    foreach ($payload[1] as $record) {
      if (!is_array($record)) {
        continue;
      }
      $reference = self::fromObservation($record);
      $references[$reference->iso3 . '|' . $reference->iso2] ??= $reference;
    }
    return array_values($references);
  }

  /**
   * Returns the reference as short text for a message.
   */
  public function label(): string {
    $code = $this->iso3 !== '' ? $this->iso3 : $this->iso2;
    if ($code === '') {
      return $this->given === NULL ? '(no code)' : sprintf('"%s"', preg_replace('/[^\x20-\x7E]/', '?', mb_substr($this->given, 0, 40)));
    }
    return $this->name === NULL || $this->iso3 !== '' ? $code : sprintf('%s (%s)', $code, $this->name);
  }

}
