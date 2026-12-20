<?php

declare(strict_types=1);

namespace Drupal\oda_import\Run;

/**
 * What became of a whole import run.
 *
 * A run's status is never counted up as it goes: it is worked out at the end
 * from the record of each of its requests, which is kept once per request and
 * cannot be written twice. So a queue item that is run again after a crash
 * cannot push a run into the wrong status.
 */
enum RunStatus: string {

  // The requests are queued, and not all of them have finished.
  case Running = 'running';

  // Every request finished, none failed, and every row found its entities.
  case Completed = 'completed';

  // Every request finished, and at least one failed or left rows unplaced.
  // Whatever did arrive was stored.
  case Partial = 'partial';

  // Every request finished and not one of them brought anything.
  case Failed = 'failed';

  // The run stopped being worked on: some request never reported back, and
  // the run sat still for longer than a retry could possibly take. Whatever
  // was imported before that is stored and is not undone.
  case Abandoned = 'abandoned';

  /**
   * Tells whether the run is over, however it ended.
   */
  public function isClosed(): bool {
    return $this !== self::Running;
  }

}
