<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * The outcome of looking up several indicator codes.
 *
 * Every code that was asked for has exactly one entry, found or failed, in the
 * order it was asked for. Nothing is dropped.
 */
final readonly class IndicatorLookupResult {

  /**
   * The entries by the code that was requested.
   *
   * @var array<array-key, \Drupal\oda_worldbank\Lookup\IndicatorLookupEntry>
   */
  private array $byRequested;

  /**
   * Constructs a result.
   *
   * @param list<\Drupal\oda_worldbank\Lookup\IndicatorLookupEntry> $entries
   *   One entry for each different code that was asked for.
   * @param \Drupal\oda_worldbank\Lookup\LookupDiagnostics $diagnostics
   *   What the lookup did.
   */
  public function __construct(public array $entries, public LookupDiagnostics $diagnostics) {
    $by_requested = [];
    foreach ($entries as $entry) {
      $by_requested[$entry->requested] = $entry;
    }
    if (count($by_requested) !== count($entries)) {
      throw new \LogicException('A code can have only one entry.');
    }
    $this->byRequested = $by_requested;
  }

  /**
   * Returns the entry of a requested code.
   *
   * @return \Drupal\oda_worldbank\Lookup\IndicatorLookupEntry|null
   *   The entry, or NULL when the code was not asked for.
   */
  public function get(string $code): ?IndicatorLookupEntry {
    return $this->byRequested[$code] ?? NULL;
  }

  /**
   * Returns the metadata that was found, in the order asked for.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\IndicatorMetadata>
   *   The metadata.
   */
  public function found(): array {
    $found = [];
    foreach ($this->entries as $entry) {
      if ($entry->metadata !== NULL) {
        $found[] = $entry->metadata;
      }
    }
    return $found;
  }

  /**
   * Returns the entries of the codes without metadata, in the order asked for.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\IndicatorLookupEntry>
   *   The entries, each with its reason.
   */
  public function failed(): array {
    return array_values(array_filter($this->entries, static fn (IndicatorLookupEntry $entry): bool => !$entry->isFound()));
  }

  /**
   * Tells whether every code that was asked for has metadata.
   */
  public function isComplete(): bool {
    return $this->failed() === [];
  }

}
