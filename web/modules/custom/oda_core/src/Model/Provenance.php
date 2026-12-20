<?php

declare(strict_types=1);

namespace Drupal\oda_core\Model;

/**
 * Where a set of data came from and under which terms.
 *
 * It travels with the data so that charts and reports can credit the source,
 * and so that nobody has to guess later when a value was retrieved.
 */
final readonly class Provenance {

  /**
   * Constructs the provenance.
   *
   * @param string $provider
   *   The provider plugin ID, for example "weather".
   * @param string $attribution
   *   The credit line to show with the data.
   * @param string|null $license
   *   The terms the data is published under, as stated by the provider.
   * @param string|null $sourceId
   *   The provider's own ID for the dataset, when the response names one.
   * @param string|null $sourceLastUpdated
   *   When the provider last updated the dataset, exactly as the provider
   *   reported it (a date), or NULL when it did not say.
   * @param string $url
   *   The address the data was requested from, or the file it was read from.
   * @param int $fetchedAt
   *   When this copy was retrieved, as a Unix timestamp.
   */
  public function __construct(
    public string $provider,
    public string $attribution,
    public ?string $license,
    public ?string $sourceId,
    public ?string $sourceLastUpdated,
    public string $url,
    public int $fetchedAt,
  ) {}

}
