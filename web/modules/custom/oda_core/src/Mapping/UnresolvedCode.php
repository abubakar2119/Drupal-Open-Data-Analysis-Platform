<?php

declare(strict_types=1);

namespace Drupal\oda_core\Mapping;

/**
 * A code that could not be mapped, and why.
 */
final readonly class UnresolvedCode {

  /**
   * Constructs an unresolved code.
   *
   * @param string $requested
   *   The code exactly as the caller passed it.
   * @param \Drupal\oda_core\Mapping\MappingFailure $reason
   *   Why there is no ID.
   * @param string $message
   *   One sentence for a person, naming the code and what was found.
   * @param array<int, string> $candidates
   *   The entities that were found but not used, as stored code by entity ID.
   *   Filled for a case mismatch and for an ambiguous code, otherwise empty.
   */
  public function __construct(
    public string $requested,
    public MappingFailure $reason,
    public string $message,
    public array $candidates = [],
  ) {}

}
