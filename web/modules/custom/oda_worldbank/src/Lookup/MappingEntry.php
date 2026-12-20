<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * The result for one area reference or one indicator code.
 */
final readonly class MappingEntry {

  /**
   * Constructs an entry.
   *
   * @param string $requested
   *   What was asked for, as short text: "XD (High income)" or "SP.POP.TOTL".
   * @param \Drupal\oda_worldbank\Lookup\MappingStatus $status
   *   How far it got.
   * @param string $message
   *   One sentence that says what happened.
   * @param string|null $code
   *   The World Bank code, once it is known. For the income group "XD" this is
   *   "HIC". NULL when the World Bank side could not name it.
   * @param \Drupal\oda_worldbank\Lookup\AreaMetadata|\Drupal\oda_worldbank\Lookup\IndicatorMetadata|null $metadata
   *   What the World Bank says about it, when it knows it.
   * @param int|null $entityId
   *   The entity ID. Set only when the status is Mapped.
   * @param list<string> $warnings
   *   Things that were odd but did not stop the mapping.
   */
  public function __construct(
    public string $requested,
    public MappingStatus $status,
    public string $message,
    public ?string $code = NULL,
    public AreaMetadata|IndicatorMetadata|null $metadata = NULL,
    public ?int $entityId = NULL,
    public array $warnings = [],
  ) {}

  /**
   * Tells whether the entry has an entity ID.
   */
  public function isMapped(): bool {
    return $this->status === MappingStatus::Mapped;
  }

}
