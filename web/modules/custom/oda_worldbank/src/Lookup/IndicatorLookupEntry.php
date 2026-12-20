<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * The outcome of looking up one indicator code.
 *
 * It holds the metadata, or the reason why there is none.
 */
final readonly class IndicatorLookupEntry {

  /**
   * Constructs an entry. Use found() or failed().
   *
   * @param string $requested
   *   The code that was asked for.
   * @param \Drupal\oda_worldbank\Lookup\IndicatorMetadata|null $metadata
   *   What the API said, or NULL when it said nothing usable.
   * @param \Drupal\oda_worldbank\Lookup\IndicatorLookupFailure|null $failure
   *   Why there is no metadata.
   * @param string $message
   *   One sentence that says what happened.
   * @param list<string> $warnings
   *   Things that were odd but did not stop the metadata being used.
   */
  public function __construct(
    public string $requested,
    public ?IndicatorMetadata $metadata,
    public ?IndicatorLookupFailure $failure,
    public string $message,
    public array $warnings = [],
  ) {}

  /**
   * Makes the entry of a code whose metadata was found.
   *
   * @param string $requested
   *   The code that was asked for.
   * @param \Drupal\oda_worldbank\Lookup\IndicatorMetadata $metadata
   *   What the API said.
   * @param list<string> $warnings
   *   Things that were odd.
   */
  public static function found(string $requested, IndicatorMetadata $metadata, array $warnings = []): self {
    return new self($requested, $metadata, NULL, sprintf('Found the indicator %s.', $requested), $warnings);
  }

  /**
   * Makes the entry of a code whose metadata was not found.
   *
   * @param string $requested
   *   The code that was asked for.
   * @param \Drupal\oda_worldbank\Lookup\IndicatorLookupFailure $failure
   *   Why there is no metadata.
   * @param string $message
   *   One sentence that says what happened.
   */
  public static function failed(string $requested, IndicatorLookupFailure $failure, string $message): self {
    return new self($requested, NULL, $failure, $message);
  }

  /**
   * Tells whether the metadata was found.
   */
  public function isFound(): bool {
    return $this->metadata !== NULL;
  }

}
