<?php

declare(strict_types=1);

namespace Drupal\oda_core\Model;

/**
 * Provider data in the platform's own shape, ready for a later import step.
 *
 * Every provider returns this same structure, so the importer never sees a
 * provider's JSON. The three lists use the field names of the matching oda_core
 * entity, with one difference: references are codes, not entity IDs, because a
 * provider knows codes and only the importer knows which entities exist.
 *
 * Only the list that matches the kind of the request is filled.
 *
 * Rules every provider follows:
 * - A missing value is NULL. It is never turned into zero.
 * - A period is the provider's own text, for example "2022" or "2022Q1".
 * - A detail the provider did not supply is NULL. Nothing is invented.
 *
 * This object holds data only. Nothing here is stored.
 */
final readonly class NormalizedResult {

  /**
   * Constructs a result.
   *
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   What kind of data this is.
   * @param \Drupal\oda_core\Model\Provenance $provenance
   *   Where the data came from.
   * @param \Drupal\oda_core\Model\Pagination $pagination
   *   Where this page sits in the whole result.
   * @param list<array{code: string, name: string, type: string|null}> $areas
   *   Areas. "type" is "country", "aggregate", or NULL when the provider did
   *   not say.
   * @param list<array{provider: string, code: string, name: string, description: string|null, source: string|null}> $indicators
   *   Indicators.
   * @param list<array{indicator: string, area: string, period: string, value: int|float|null, obs_status: string, fetched: int}> $observations
   *   Observations. "indicator" and "area" are codes. "value" is exactly the
   *   number the provider sent, or NULL. "fetched" is a Unix timestamp.
   * @param list<string> $warnings
   *   Things that were missing or odd but did not stop the data being used.
   */
  public function __construct(
    public DataKind $kind,
    public Provenance $provenance,
    public Pagination $pagination,
    public array $areas = [],
    public array $indicators = [],
    public array $observations = [],
    public array $warnings = [],
  ) {}

  /**
   * Returns how many records the result holds.
   */
  public function count(): int {
    return count($this->areas) + count($this->indicators) + count($this->observations);
  }

}
