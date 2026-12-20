<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * The outcome of matching one area reference to the areas list.
 *
 * Either the area was found (area is set) or it was not (failure is set). When
 * it was not found, nothing is guessed, and the reason is stated.
 */
final readonly class AreaResolution {

  /**
   * Constructs a resolution. Use resolved() or failed().
   *
   * @param \Drupal\oda_worldbank\Lookup\AreaReference $reference
   *   What was matched.
   * @param \Drupal\oda_worldbank\Lookup\AreaMetadata|null $area
   *   The area of the list, or NULL when there is none.
   * @param \Drupal\oda_worldbank\Lookup\ResolutionFailure|null $failure
   *   Why there is none.
   * @param string $message
   *   One sentence that says what happened.
   * @param bool $viaIso2
   *   Whether the area was found by its 2-letter code, because the reference
   *   had no 3-letter code.
   * @param list<string> $warnings
   *   Things about a match that are odd but did not stop it.
   * @param list<string> $candidates
   *   For a failure that is an ambiguity: the codes of the areas that matched.
   */
  public function __construct(
    public AreaReference $reference,
    public ?AreaMetadata $area,
    public ?ResolutionFailure $failure,
    public string $message,
    public bool $viaIso2 = FALSE,
    public array $warnings = [],
    public array $candidates = [],
  ) {}

  /**
   * Makes the resolution of a reference that was matched.
   *
   * @param \Drupal\oda_worldbank\Lookup\AreaReference $reference
   *   What was matched.
   * @param \Drupal\oda_worldbank\Lookup\AreaMetadata $area
   *   The area of the list.
   * @param bool $via_iso2
   *   Whether the area was found by its 2-letter code.
   * @param list<string> $warnings
   *   Things about the match that are odd.
   */
  public static function resolved(AreaReference $reference, AreaMetadata $area, bool $via_iso2, array $warnings = []): self {
    return new self(
      $reference,
      $area,
      NULL,
      sprintf('%s is the area %s%s.', $reference->label(), $area->code, $via_iso2 ? ' (matched by its 2-letter code)' : ''),
      $via_iso2,
      $warnings,
    );
  }

  /**
   * Makes the resolution of a reference that was not matched.
   *
   * @param \Drupal\oda_worldbank\Lookup\AreaReference $reference
   *   What was not matched.
   * @param \Drupal\oda_worldbank\Lookup\ResolutionFailure $failure
   *   Why.
   * @param string $message
   *   One sentence that says what happened.
   * @param list<string> $candidates
   *   The codes of the areas that matched, for an ambiguity.
   */
  public static function failed(AreaReference $reference, ResolutionFailure $failure, string $message, array $candidates = []): self {
    return new self($reference, NULL, $failure, $message, FALSE, [], $candidates);
  }

  /**
   * Tells whether the reference was matched to an area.
   */
  public function isResolved(): bool {
    return $this->area !== NULL;
  }

}
