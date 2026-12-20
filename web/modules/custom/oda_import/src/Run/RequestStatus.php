<?php

declare(strict_types=1);

namespace Drupal\oda_import\Run;

/**
 * What became of one request of a run.
 *
 * Exactly one of these is recorded for each request, the first time that
 * request reaches an end. A request that is waiting for another attempt has no
 * record yet: a retry is not an outcome.
 */
enum RequestStatus: string {

  // Everything the source sent for it was stored.
  case Imported = 'imported';

  // Some of its rows were stored and some could not be placed.
  case Partial = 'partial';

  // The source had nothing for it. That is an answer, not a fault.
  case Empty = 'empty';

  // It failed in a way that cannot pass, or it ran out of attempts.
  case Failed = 'failed';

  /**
   * Tells whether the request brought data, or at least asked and was answered.
   */
  public function succeeded(): bool {
    return $this !== self::Failed;
  }

  /**
   * Tells whether everything the source sent for it could be stored.
   */
  public function isWhole(): bool {
    return $this === self::Imported || $this === self::Empty;
  }

}
