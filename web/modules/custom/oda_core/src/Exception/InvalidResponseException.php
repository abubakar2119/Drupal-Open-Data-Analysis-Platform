<?php

declare(strict_types=1);

namespace Drupal\oda_core\Exception;

use Drupal\oda_core\Model\ValidationResult;

/**
 * The provider answered, but the answer cannot be used.
 *
 * Examples: the body is not valid JSON, the provider reported an error inside
 * a successful HTTP response, or the structure is not what the provider
 * documents. It is never turned into an empty result, because "no data" and
 * "something is wrong" must stay different things.
 */
class InvalidResponseException extends DataProviderException {

  /**
   * Constructs the exception.
   *
   * @param string $message
   *   What is wrong, in one sentence.
   * @param \Drupal\oda_core\Model\ValidationResult|null $validation
   *   The detailed findings, when the body could be read far enough to check.
   * @param \Throwable|null $previous
   *   The underlying error.
   */
  public function __construct(
    string $message,
    public readonly ?ValidationResult $validation = NULL,
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($message, 0, $previous);
  }

}
