<?php

declare(strict_types=1);

namespace Drupal\oda_import\Run;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\oda_import\ImportRunStorage;
use Psr\Log\LoggerInterface;

/**
 * Closes the runs that have been left behind.
 *
 * Counting each request once makes a crash harmless to the numbers, but it does
 * not make a run finish when something never comes back. These are the ways a
 * run is left open for ever, and what closes each:
 *
 * - **A worker died after recording the last request and before closing the
 *   run.** The queue item is handed out again and closes it itself, which the
 *   worker always attempts. If that item is lost too, the sweep does it, with
 *   the status the records give. Nothing is abandoned: the run was finished.
 * - **A queue item was lost, or could not be read** and so never knew which run
 *   it belonged to. The run waits for a request that will not report. The
 *   sweep closes it as abandoned once it has sat still for long enough.
 * - **Part of a plan was never queued**, on a site whose queue is not in the
 *   database and so could not share a transaction with the run. The same.
 *
 * "Long enough" has to be longer than a request can legitimately take, or the
 * sweep would close runs that are only slow. A request that is waiting for its
 * next attempt touches its run when it is queued, so what the time must cover
 * is the longest single wait of the retry policy, plus the time until cron next
 * picks the item up, plus the time one attempt may take.
 *
 * What the sweep closes keeps what was imported: nothing is undone. It only
 * ends the bookkeeping, and frees the work to be imported again.
 */
final class RunSweeper {

  /**
   * How long a run may sit still before it is taken for abandoned, in seconds.
   *
   * A day. The retry policy waits at most an hour between attempts, and cron
   * may run less often than that, so this is a figure for a site whose cron
   * runs at least hourly. A site that runs cron less often must raise it, or
   * the sweep will close runs that are only waiting for cron.
   */
  public const DEFAULT_IDLE_SECONDS = 86400;

  /**
   * Constructs the sweeper.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Gives the storage of the runs.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Says what time it is.
   * @param \Psr\Log\LoggerInterface $logger
   *   Records what was closed.
   * @param int $idleSeconds
   *   How long a run may sit still before it is taken for abandoned.
   *
   * @throws \InvalidArgumentException
   *   If the time is shorter than a minute, which no retry could fit in.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
    public readonly int $idleSeconds = self::DEFAULT_IDLE_SECONDS,
  ) {
    if ($idleSeconds < 60) {
      throw new \InvalidArgumentException('A run cannot be taken for abandoned before a minute has passed.');
    }
  }

  /**
   * Closes every open run that has sat still for too long.
   *
   * @return array<int, string>
   *   The status each run was closed with, keyed by run ID. Empty when nothing
   *   was left behind.
   */
  public function sweep(): array {
    $storage = $this->entityTypeManager->getStorage('oda_import_run');
    if (!$storage instanceof ImportRunStorage) {
      throw new \LogicException('Import runs need their own storage.');
    }

    $now = $this->time->getCurrentTime();
    $closed = $storage->closeAbandoned($now - $this->idleSeconds, $now);

    foreach ($closed as $id => $status) {
      $this->logger->warning('Import run @run was closed by the sweep as @status: it had not reported progress for @idle seconds.', [
        '@run' => $id,
        '@status' => $status,
        '@idle' => $this->idleSeconds,
      ]);
    }

    return $closed;
  }

}
