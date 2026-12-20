<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

use Drupal\oda_core\Model\Provenance;

/**
 * What a lookup did, kept so that a result can be explained later.
 */
final readonly class LookupDiagnostics {

  /**
   * Constructs the diagnostics.
   *
   * @param \Drupal\oda_core\Model\Provenance|null $provenance
   *   Where the data came from, taken from the first response. NULL when no
   *   request was made.
   * @param int $requests
   *   How many requests were sent.
   * @param int $recordsReceived
   *   How many records came back, in all.
   * @param int|null $declaredTotal
   *   The total the API announced, or NULL when it announced none (for a lookup
   *   of several indicators, each has its own).
   * @param list<string> $urls
   *   The addresses that were requested, in order.
   * @param list<string> $warnings
   *   What the checks found odd in the responses.
   */
  public function __construct(
    public ?Provenance $provenance,
    public int $requests,
    public int $recordsReceived,
    public ?int $declaredTotal,
    public array $urls,
    public array $warnings,
  ) {}

}
