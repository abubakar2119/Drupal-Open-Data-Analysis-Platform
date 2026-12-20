<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\WorldBank;

use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\Pagination;
use Drupal\oda_core\Model\Provenance;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_worldbank\Lookup\AreaDirectory;
use Drupal\oda_worldbank\Lookup\AreaMetadata;
use Drupal\oda_worldbank\Lookup\AreaReference;
use Drupal\oda_worldbank\Lookup\Classification;
use Drupal\oda_worldbank\Lookup\IndicatorMetadata;

/**
 * Turns a checked World Bank response into the platform's own shape.
 *
 * It trusts that the response passed Validator, so it does not check again. It
 * also does not store anything: it only returns data.
 *
 * What it does, and does not do:
 * - A value is passed on exactly as the API sent it. It is never rounded,
 *   scaled or converted, and "no data" (null) is never turned into zero.
 * - A period is kept as the text the API sent.
 * - A detail the API did not send is left empty (NULL). Nothing is invented.
 * - Surrounding spaces are removed from names, because the API sometimes sends
 *   them (for example "Latin America & Caribbean "). Nothing else is changed.
 * - The source credit travels with the result in its provenance.
 *
 * Besides the platform's rows, it can return the richer metadata of areas and
 * indicators (areaMetadata() and indicatorMetadata()), which keeps the 2-letter
 * code, the region, the income level and the source ID that the rows leave out.
 */
final class Normalizer {

  /**
   * The provider ID. It is stored in the "provider" field of every indicator.
   */
  public const PROVIDER_ID = 'worldbank';

  /**
   * The credit line the World Bank asks to be shown with its data.
   */
  public const ATTRIBUTION = 'The World Bank';

  /**
   * The terms of use, as far as they are known without looking at a dataset.
   */
  public const LICENSE = 'CC BY 4.0 (the default for World Bank datasets; the licence of a specific dataset can differ)';

  /**
   * The region code that marks an area as a group of countries.
   */
  public const AGGREGATE_REGION = 'NA';

  /**
   * Normalizes a response.
   *
   * @param \Drupal\oda_core\Model\RawResponse $response
   *   A response that passed validation.
   * @param \Drupal\oda_worldbank\Lookup\AreaDirectory|null $directory
   *   The areas list, to find the area of an observation that has no 3-letter
   *   code. Without it, such observations are left out and counted. With it,
   *   they are kept when the list names their area, and only the ones it cannot
   *   name are left out.
   *
   * @return \Drupal\oda_core\Model\NormalizedResult
   *   The data in the platform's shape.
   */
  public function normalize(RawResponse $response, ?AreaDirectory $directory = NULL): NormalizedResult {
    $payload = $response->payload;
    // A RawResponse from Client or the provider always passed validation. This
    // guards against one that was built by hand from something else.
    if (!is_array($payload) || !isset($payload[0]) || !is_array($payload[0])) {
      throw new \LogicException('Only a response that passed validation can be normalized.');
    }

    /** @var array<string, mixed> $header */
    $header = $payload[0];
    /** @var list<array<string, mixed>> $records */
    $records = is_array($payload[1] ?? NULL) ? $payload[1] : [];

    $warnings = [];
    foreach ($response->validation->getWarnings() as $warning) {
      $warnings[] = (string) $warning;
    }
    if ($response->validation->countWarnings() > count($response->validation->getWarnings())) {
      $warnings[] = sprintf('%d more warnings were found but are not listed.', $response->validation->countWarnings() - count($response->validation->getWarnings()));
    }

    $areas = [];
    $indicators = [];
    $observations = [];

    switch ($response->kind) {
      case DataKind::Observations:
        $observations = $this->observations($records, $response->fetchedAt, $directory, $warnings);
        break;

      case DataKind::Areas:
        $areas = $this->areas($records);
        break;

      case DataKind::Indicators:
        $indicators = $this->indicators($records);
        break;
    }

    return new NormalizedResult(
      $response->kind,
      new Provenance(
        self::PROVIDER_ID,
        self::ATTRIBUTION,
        self::LICENSE,
        $this->optionalText($header['sourceid'] ?? NULL),
        $this->optionalText($header['lastupdated'] ?? NULL),
        $response->url,
        $response->fetchedAt,
      ),
      new Pagination(
        $this->whole($header['page']),
        $this->whole($header['pages']),
        $this->whole($header['per_page']),
        $this->whole($header['total']),
      ),
      $areas,
      $indicators,
      $observations,
      $warnings,
    );
  }

  /**
   * Normalizes observation records.
   *
   * @param list<array<string, mixed>> $records
   *   The records.
   * @param int $fetched
   *   When the response was received.
   * @param \Drupal\oda_worldbank\Lookup\AreaDirectory|null $directory
   *   The areas list, or NULL when there is none.
   * @param list<string> $warnings
   *   Receives a warning for observations that had to be left out, and for what
   *   was odd about the areas that were found.
   *
   * @return list<array{indicator: string, area: string, period: string, value: int|float|null, obs_status: string, fetched: int}>
   *   The observations.
   */
  private function observations(array $records, int $fetched, ?AreaDirectory $directory, array &$warnings): array {
    $rows = [];
    // Areas whose observations had to be left out, with how many.
    $left_out = [];
    // Why they could not be named, when there was a list to ask.
    $reasons = [];
    // What was odd about the areas that were found, each said once.
    $notes = [];

    foreach ($records as $record) {
      $area = $this->text($record['countryiso3code']);
      if ($area === '') {
        // No 3-letter code: the income groups. The 2-letter code is a
        // different code space from oda_core's area codes, so it must not be
        // used in its place. Only the areas list can say which area it is.
        $country = $this->map($record['country']);
        $reference = AreaReference::fromObservation($record);
        $resolution = $directory?->resolve($reference);

        if ($resolution?->area === NULL) {
          // Not found, or no list to look in: the observation is left out, and
          // counted.
          $key = sprintf('%s (%s)', $this->text($country['id'] ?? NULL), trim($this->text($country['value'] ?? NULL)));
          $left_out[$key] = ($left_out[$key] ?? 0) + 1;
          if ($resolution !== NULL) {
            $reasons[$key] = $resolution->message;
          }
          continue;
        }

        $area = $resolution->area->code;
        foreach ($resolution->warnings as $note) {
          $notes[$note] = TRUE;
        }
      }

      $indicator = $this->map($record['indicator']);
      $rows[] = [
        'indicator' => $this->text($indicator['id'] ?? NULL),
        'area' => $area,
        'period' => $this->text($record['date']),
        'value' => $this->number($record['value']),
        'obs_status' => trim($this->text($record['obs_status'] ?? NULL)),
        'fetched' => $fetched,
      ];
    }

    if ($left_out !== []) {
      $parts = [];
      foreach ($left_out as $key => $count) {
        $parts[] = sprintf('%s x%d', $key, $count) . (isset($reasons[$key]) ? ': ' . $reasons[$key] : '');
      }
      $warnings[] = $directory === NULL
        ? sprintf(
          '%d observations were left out because the response gives no 3-letter code for their area: %s. Areas like these can be matched through an areas request.',
          array_sum($left_out),
          implode(', ', $parts),
        )
        : sprintf(
          '%d observations were left out because the response gives no 3-letter code for their area and the areas list does not name it: %s.',
          array_sum($left_out),
          implode('; ', $parts),
        );
    }
    foreach (array_keys($notes) as $note) {
      $warnings[] = $note;
    }

    return $rows;
  }

  /**
   * Normalizes area records.
   *
   * @param list<array<string, mixed>> $records
   *   The records.
   *
   * @return list<array{code: string, name: string, type: string|null}>
   *   The areas.
   */
  private function areas(array $records): array {
    return array_map(
      static fn (AreaMetadata $area): array => ['code' => $area->code, 'name' => $area->name, 'type' => $area->type],
      $this->areaMetadataFrom($records),
    );
  }

  /**
   * Normalizes indicator records.
   *
   * @param list<array<string, mixed>> $records
   *   The records.
   *
   * @return list<array{provider: string, code: string, name: string, description: string|null, source: string|null}>
   *   The indicators.
   */
  private function indicators(array $records): array {
    return array_map(
      static fn (IndicatorMetadata $indicator): array => [
        'provider' => self::PROVIDER_ID,
        'code' => $indicator->code,
        'name' => $indicator->name,
        'description' => $indicator->description,
        'source' => $indicator->sourceName,
      ],
      $this->indicatorMetadataFrom($records),
    );
  }

  /**
   * Returns what a validated areas response says about each area.
   *
   * This keeps more than normalize() does: the 2-letter code, the region and
   * the income level. The type is worked out the same way.
   *
   * @param \Drupal\oda_core\Model\RawResponse $response
   *   A response of kind Areas that passed validation.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\AreaMetadata>
   *   One entry for each record, in order.
   */
  public function areaMetadata(RawResponse $response): array {
    return $this->areaMetadataFrom($this->recordsOf($response, DataKind::Areas));
  }

  /**
   * Returns what a validated indicators response says about each indicator.
   *
   * This keeps more than normalize() does: the source ID and the attribution.
   *
   * @param \Drupal\oda_core\Model\RawResponse $response
   *   A response of kind Indicators that passed validation.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\IndicatorMetadata>
   *   One entry for each record, in order.
   */
  public function indicatorMetadata(RawResponse $response): array {
    return $this->indicatorMetadataFrom($this->recordsOf($response, DataKind::Indicators));
  }

  /**
   * Returns the records of a validated response of the expected kind.
   *
   * @return list<array<string, mixed>>
   *   The records.
   */
  private function recordsOf(RawResponse $response, DataKind $kind): array {
    $payload = $response->payload;
    if ($response->kind !== $kind || !is_array($payload) || !isset($payload[0]) || !is_array($payload[0])) {
      throw new \LogicException(sprintf('Only a response of kind %s that passed validation can be used here.', $kind->name));
    }
    /** @var list<array<string, mixed>> $records */
    $records = is_array($payload[1] ?? NULL) ? $payload[1] : [];
    return $records;
  }

  /**
   * Reads area records.
   *
   * @param list<array<string, mixed>> $records
   *   The records.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\AreaMetadata>
   *   The areas.
   */
  private function areaMetadataFrom(array $records): array {
    $areas = [];
    foreach ($records as $record) {
      $region = $this->classification($record['region'] ?? NULL);

      // The region "NA" (Aggregates) marks a group of countries. Any other
      // region means a single country. No region means we do not know.
      $type = match (TRUE) {
        $region === NULL => NULL,
        $region->id === self::AGGREGATE_REGION => AreaMetadata::TYPE_AGGREGATE,
        default => AreaMetadata::TYPE_COUNTRY,
      };

      $areas[] = new AreaMetadata(
        $this->text($record['id']),
        $this->optionalText($record['iso2Code'] ?? NULL),
        trim($this->text($record['name'])),
        $type,
        $region,
        $this->classification($record['incomeLevel'] ?? NULL),
      );
    }
    return $areas;
  }

  /**
   * Reads indicator records.
   *
   * @param list<array<string, mixed>> $records
   *   The records.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\IndicatorMetadata>
   *   The indicators.
   */
  private function indicatorMetadataFrom(array $records): array {
    $indicators = [];
    foreach ($records as $record) {
      $source = $this->map($record['source'] ?? NULL);
      $indicators[] = new IndicatorMetadata(
        $this->text($record['id']),
        trim($this->text($record['name'])),
        $this->optionalText($record['sourceNote'] ?? NULL),
        $this->optionalText($source['id'] ?? NULL),
        $this->optionalText($source['value'] ?? NULL),
        $this->optionalText($record['sourceOrganization'] ?? NULL),
      );
    }
    return $indicators;
  }

  /**
   * Reads a region or an income level.
   *
   * @return \Drupal\oda_worldbank\Lookup\Classification|null
   *   NULL when the API sent none, or one without an ID (which it does for
   *   details that do not apply, as empty text).
   */
  private function classification(mixed $value): ?Classification {
    $parts = $this->map($value);
    $id = $this->optionalText($parts['id'] ?? NULL);
    if ($id === NULL) {
      return NULL;
    }
    return new Classification($id, $this->optionalText($parts['iso2code'] ?? NULL), $this->optionalText($parts['value'] ?? NULL));
  }

  /**
   * Returns a value that the validator has accepted as text.
   *
   * A missing value is the empty string. Any other kind of value means that
   * the validator and the normalizer disagree, which is a bug, so it is not
   * turned into something else.
   */
  private function text(mixed $value): string {
    if ($value === NULL) {
      return '';
    }
    if (is_string($value)) {
      return $value;
    }
    if (is_int($value)) {
      return (string) $value;
    }
    throw new \LogicException('The validator accepted a value that is not text.');
  }

  /**
   * Returns a value that the validator has accepted as a whole number.
   */
  private function whole(mixed $value): int {
    if (is_int($value)) {
      return $value;
    }
    if (is_string($value) && ctype_digit($value)) {
      return (int) $value;
    }
    throw new \LogicException('The validator accepted a value that is not a whole number.');
  }

  /**
   * Returns an observation value exactly as the API sent it.
   *
   * No conversion is made: null stays null and a number stays the same number.
   */
  private function number(mixed $value): int|float|null {
    if ($value === NULL || is_int($value) || is_float($value)) {
      return $value;
    }
    throw new \LogicException('The validator accepted a value that is not a number.');
  }

  /**
   * Returns an object from the response, or an empty one when it is not there.
   *
   * @return array<mixed>
   *   The object's members.
   */
  private function map(mixed $value): array {
    return is_array($value) ? $value : [];
  }

  /**
   * Returns trimmed text, or NULL when there is nothing to return.
   */
  private function optionalText(mixed $value): ?string {
    if (is_int($value)) {
      return (string) $value;
    }
    if (!is_string($value)) {
      return NULL;
    }
    $text = trim($value);
    return $text === '' ? NULL : $text;
  }

}
