<?php

declare(strict_types=1);

namespace Drupal\oda_core\Model;

/**
 * What a provider returned, after it has been checked but before it is used.
 *
 * The payload keeps the provider's own structure, which is why it is typed as
 * "mixed": only the provider that produced it knows its shape. Callers pass it
 * back to the same provider's normalize() method.
 *
 * An object of this class only exists for a response that passed validation.
 * Problems that did not stop it (missing optional details) are in $validation.
 */
final readonly class RawResponse {

  /**
   * Constructs a response.
   *
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   What kind of data the payload holds.
   * @param string $url
   *   The address the response came from, or the file it was read from.
   * @param int $statusCode
   *   The HTTP status code, or 200 for a response read from a file.
   * @param mixed $payload
   *   The decoded body, in the provider's own structure.
   * @param int $fetchedAt
   *   When the response was received, as a Unix timestamp.
   * @param float $elapsed
   *   How many seconds the request took. 0.0 for a response read from a file.
   * @param \Drupal\oda_core\Model\ValidationResult $validation
   *   The validation outcome, with any warnings.
   */
  public function __construct(
    public DataKind $kind,
    public string $url,
    public int $statusCode,
    public mixed $payload,
    public int $fetchedAt,
    public float $elapsed,
    public ValidationResult $validation,
  ) {}

}
