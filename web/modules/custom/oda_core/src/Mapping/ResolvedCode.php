<?php

declare(strict_types=1);

namespace Drupal\oda_core\Mapping;

/**
 * A code that was mapped to exactly one stored entity.
 */
final readonly class ResolvedCode {

  /**
   * Constructs a resolved code.
   *
   * @param string $requested
   *   The code exactly as the caller passed it.
   * @param string $code
   *   The code as it is stored. It differs from the requested one only when the
   *   mapper normalized the case (area codes).
   * @param int $id
   *   The entity ID.
   */
  public function __construct(
    public string $requested,
    public string $code,
    public int $id,
  ) {}

}
