<?php

declare(strict_types=1);

namespace Drupal\oda_core\Exception;

/**
 * Base class for everything that can go wrong when using a data provider.
 *
 * Callers that only want to know "did the provider fail?" catch this class.
 * The subclasses say what kind of failure it was.
 */
class DataProviderException extends \RuntimeException {

  /**
   * Tells whether trying the same request again later could work.
   *
   * The provider code never retries by itself. The importer decides whether and
   * when to retry, because it knows how often it already tried.
   */
  public function isRetryable(): bool {
    return FALSE;
  }

}
