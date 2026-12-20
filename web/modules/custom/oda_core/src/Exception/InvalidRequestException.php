<?php

declare(strict_types=1);

namespace Drupal\oda_core\Exception;

/**
 * The request was refused before anything was sent.
 *
 * Something in it is not an acceptable value for the provider, for example a
 * code with illegal characters. Trying again without changing the request
 * cannot help.
 */
class InvalidRequestException extends DataProviderException {

  /**
   * Constructs the exception.
   *
   * @param list<string> $problems
   *   Every problem found, each as a full sentence.
   */
  public function __construct(public readonly array $problems) {
    parent::__construct('The request is not valid: ' . implode(' ', $problems));
  }

}
