<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

use Drupal\oda_core\Model\NormalizedResult;

/**
 * All the pages of one request, read and joined. For MetadataLookup only.
 *
 * @template T of object
 */
final readonly class FetchedPages {

  /**
   * Constructs the joined pages.
   *
   * @param list<T> $records
   *   The records of every page, in order.
   * @param \Drupal\oda_core\Model\NormalizedResult $first
   *   The first page, for its header and provenance.
   * @param list<string> $urls
   *   The addresses that were requested, in order.
   * @param list<string> $warnings
   *   What the checks found odd, each said once.
   */
  public function __construct(
    public array $records,
    public NormalizedResult $first,
    public array $urls,
    public array $warnings,
  ) {}

}
