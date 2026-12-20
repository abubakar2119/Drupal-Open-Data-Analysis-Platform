<?php

declare(strict_types=1);

namespace Drupal\oda_core\Metadata;

use Drupal\oda_core\Model\DataKind;

/**
 * What a provider says about the areas and indicators a request involves.
 *
 * It is plain data: it holds no service and no connection, so it can be kept,
 * passed to another process and given back to the provider that made it (see
 * MetadataAwareProviderInterface::normalizeWithMetadata()).
 *
 * Every thing the request named ends up in exactly one of two places: a
 * descriptor, when the provider could describe it, or a problem, when it could
 * not. Nothing is dropped without a trace.
 */
final readonly class MetadataDescription {

  /**
   * Constructs a description.
   *
   * @param string $provider
   *   The ID of the provider that made it.
   * @param list<\Drupal\oda_core\Metadata\AreaDescriptor> $areas
   *   The areas, each code once.
   * @param list<\Drupal\oda_core\Metadata\IndicatorDescriptor> $indicators
   *   The indicators, each code once.
   * @param list<\Drupal\oda_core\Metadata\MetadataProblem> $problems
   *   What could not be described.
   * @param list<string> $warnings
   *   Anything worth knowing that did not stop the description.
   */
  public function __construct(
    public string $provider,
    public array $areas = [],
    public array $indicators = [],
    public array $problems = [],
    public array $warnings = [],
  ) {}

  /**
   * Returns the problems of one kind.
   *
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   DataKind::Areas or DataKind::Indicators.
   *
   * @return list<\Drupal\oda_core\Metadata\MetadataProblem>
   *   The problems about areas, or about indicators.
   */
  public function problemsAbout(DataKind $kind): array {
    return array_values(array_filter(
      $this->problems,
      static fn (MetadataProblem $problem): bool => $problem->kind === $kind,
    ));
  }

}
