<?php

declare(strict_types=1);

namespace Drupal\oda_import\Queue;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\DatabaseQueue;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\oda_import\Entity\ImportRun;
use Drupal\oda_import\ImportRunStorage;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Run\DuplicateRunException;
use Drupal\oda_import\Run\RunSweeper;

/**
 * Puts the requests of an approved plan in the queue, and holds the retries.
 *
 * One item is made for each request of the plan, so the queue is the record of
 * what is left to do. A request that is done is gone from the queue; one that
 * failed and may be tried again is back in it as a later attempt. Nothing else
 * has to remember how far an import got, which is why this works without a
 * record of a run in the database.
 *
 * Queuing never fetches anything and never writes an observation.
 */
final class ImportQueue {

  /**
   * The name of the queue, which is also the ID of the worker plugin.
   */
  public const QUEUE_NAME = 'oda_import_observations';

  /**
   * The name of a queue that only ever holds one item, for a moment.
   *
   * See ensureQueueTable().
   */
  public const WARMUP_QUEUE = 'oda_import_warmup';

  /**
   * Constructs the queue service.
   *
   * @param \Drupal\Core\Queue\QueueFactory $queueFactory
   *   Makes the queue.
   * @param \Drupal\oda_import\Queue\TaskCodec $codec
   *   Turns a task into what the queue holds.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Says what time it is.
   * @param \Drupal\Component\Uuid\UuidInterface $uuid
   *   Names a unit of work, so its attempts can be found in the log.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Gives the storage that opens a run.
   * @param \Drupal\Core\Database\Connection $database
   *   Used to put the run and its items in one transaction.
   * @param \Drupal\oda_import\Run\RunSweeper $sweeper
   *   Closes a run that was left behind, so that it does not keep the same work
   *   from being imported for ever.
   */
  public function __construct(
    private readonly QueueFactory $queueFactory,
    private readonly TaskCodec $codec,
    private readonly TimeInterface $time,
    private readonly UuidInterface $uuid,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
    private readonly RunSweeper $sweeper,
  ) {}

  /**
   * Queues every request of a plan, one item each.
   *
   * @param \Drupal\oda_import\Plan\ImportPlan $plan
   *   A plan that can be run. A preview (a dry run) and a plan that covers
   *   nothing are refused, because queuing one would promise an import that
   *   cannot happen: a dry run did not create the entities its rows need.
   *
   * @return \Drupal\oda_import\Entity\ImportRun
   *   The run that was opened for it. Its ID is in every item that was queued,
   *   and what became of each request is recorded against it.
   *
   * @throws \InvalidArgumentException
   *   If the plan cannot be run.
   * @throws \Drupal\oda_import\Run\DuplicateRunException
   *   If the same work is already being imported. Nothing was queued.
   */
  public function enqueue(ImportPlan $plan): ImportRun {
    if (!$plan->isExecutable()) {
      throw new \InvalidArgumentException(sprintf(
        'This plan cannot be run, so it was not queued: it is %s, it holds %d request(s)%s.',
        $plan->status->value,
        count($plan->requests),
        $plan->dryRun ? ' and it is a preview that stored nothing' : '',
      ));
    }

    try {
      return $this->openAndQueue($plan);
    }
    catch (DuplicateRunException $e) {
      // The same work has an open run. If that run was left behind by a crash,
      // it would keep this work from ever being imported again, so the runs
      // that have sat still too long are closed, and one more try is made. A
      // run that is merely busy is not touched by the sweep, and the second
      // attempt then fails the same way, which is the right answer.
      if ($this->sweeper->sweep() === []) {
        throw $e;
      }
      return $this->openAndQueue($plan);
    }
  }

  /**
   * Opens the run and queues its items, as one piece.
   *
   * The run and its items belong together: a run with fewer items than it
   * counts on could never close, and an item without its run would have nowhere
   * to report. One transaction keeps the pair whole. It covers the queue
   * because Drupal's own queue is a table in this same database. A site that
   * puts its queue somewhere else loses that guarantee, and a run left half
   * queued is then closed as abandoned by the sweep instead.
   *
   * @throws \Drupal\oda_import\Run\DuplicateRunException
   *   If the same work already has an open run.
   */
  private function openAndQueue(ImportPlan $plan): ImportRun {
    $queue = $this->queue();
    $this->ensureQueueTable($queue);
    $now = $this->time->getCurrentTime();

    $transaction = $this->database->startTransaction();
    try {
      $run = $this->runStorage()->open($plan, $this->summaryOf($plan), $now);
      $id = (int) $run->id();
      foreach (array_keys($plan->requests) as $index) {
        $this->add($queue, new ImportTask($this->uuid->generate(), $plan, $index, 1, 0, $id));
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $transaction->commitOrRelease();

    return $run;
  }

  /**
   * Makes sure the table behind the queue exists before a transaction needs it.
   *
   * Drupal's database queue makes its table on demand, the first time an item
   * is put in. On a site that has never queued anything, which is the situation
   * of the first import there ever is, that would happen in the middle of the
   * transaction that holds the run and its items. Creating a table is not
   * something a transaction can take back: the database commits what came
   * before it, and a later rollback silently fails to undo the run. That would
   * leave a run that counts on items that were never queued.
   *
   * So the table is made first, in the way Drupal makes it: by putting an item
   * into a queue of its own and taking it out again. Nothing reads that queue.
   * Only the database queue is concerned, and only while its table is missing.
   */
  private function ensureQueueTable(QueueInterface $queue): void {
    if (!$queue instanceof DatabaseQueue || $this->database->schema()->tableExists(DatabaseQueue::TABLE_NAME)) {
      return;
    }

    $warmup = $this->queueFactory->get(self::WARMUP_QUEUE, TRUE);
    $warmup->createItem('The table behind the queue is made by the first item put in it.');
    $item = $warmup->claimItem();
    if (is_object($item)) {
      $warmup->deleteItem($item);
    }
  }

  /**
   * Returns what a plan covers, in a line a person can read.
   *
   * It is for reading only. What tells two runs apart is worked out from every
   * request, in ScopeKey.
   */
  private function summaryOf(ImportPlan $plan): string {
    $indicators = [];
    foreach ($plan->requests as $request) {
      foreach ($request->indicators as $code) {
        $indicators[$code] = TRUE;
      }
    }
    $first = $plan->requests[0] ?? NULL;
    $period = match (TRUE) {
      $first === NULL, $first->periodFrom === NULL => 'every period',
      $first->periodTo === NULL, $first->periodTo === $first->periodFrom => (string) $first->periodFrom,
      default => $first->periodFrom . ' to ' . $first->periodTo,
    };
    $codes = array_keys($indicators);

    return mb_substr(sprintf(
      '%s: %s for %d area(s), %s',
      $plan->provider,
      implode(', ', array_slice($codes, 0, 5)) . (count($codes) > 5 ? ', ...' : ''),
      $first === NULL ? 0 : count($first->areas),
      $period,
    ), 0, 255);
  }

  /**
   * Returns the storage that opens and closes runs.
   */
  public function runStorage(): ImportRunStorage {
    $storage = $this->entityTypeManager->getStorage('oda_import_run');
    if (!$storage instanceof ImportRunStorage) {
      throw new \LogicException('Import runs need their own storage, which records each request once.');
    }
    return $storage;
  }

  /**
   * Queues one attempt of one task.
   *
   * @param \Drupal\oda_import\Queue\ImportTask $task
   *   The task, which already says which attempt it is and when it may run.
   */
  public function enqueueTask(ImportTask $task): void {
    $this->add($this->queue(), $task);
  }

  /**
   * Returns the time to wait before a task may run, in seconds.
   *
   * It is 0 when the task is due, which is the usual case: only a task that was
   * queued as a later attempt carries a time, because a queue cannot delay an
   * item that does not exist yet.
   */
  public function waitFor(ImportTask $task): int {
    return max(0, $task->notBefore - $this->time->getCurrentTime());
  }

  /**
   * Returns the queue, making it if it is not there yet.
   */
  public function queue(): QueueInterface {
    // Reliable: an item must not be lost when a worker dies mid-import.
    $queue = $this->queueFactory->get(self::QUEUE_NAME, TRUE);
    $queue->createQueue();
    return $queue;
  }

  /**
   * Returns how many items are waiting.
   */
  public function count(): int {
    return $this->queue()->numberOfItems();
  }

  /**
   * Adds one task to a queue.
   */
  private function add(QueueInterface $queue, ImportTask $task): void {
    // Text, not an object: the queue's own serialization then has nothing but a
    // string to deal with, and the objects inside are restored by the codec,
    // which allows a closed list of classes.
    $queue->createItem($this->codec->encode($task));
  }

}
