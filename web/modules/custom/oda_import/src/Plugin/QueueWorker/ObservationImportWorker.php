<?php

declare(strict_types=1);

namespace Drupal\oda_import\Plugin\QueueWorker;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\oda_import\Queue\ImportQueue;
use Drupal\oda_import\Queue\ImportTask;
use Drupal\oda_import\Queue\InvalidTaskException;
use Drupal\oda_import\Queue\RetryPolicy;
use Drupal\oda_import\Queue\TaskCodec;
use Drupal\oda_import\Run\ImportOutcome;
use Drupal\oda_import\Run\ObservationImporter;
use Drupal\oda_import\Run\OutcomeStatus;
use Drupal\oda_import\Run\RequestStatus;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Imports the observations of one request of an import plan.
 *
 * How the queue is used, which matters because Drupal reads the end of this
 * method as the answer:
 *
 * - Stored, wholly or in part: it returns, and the item is deleted. The work
 *   is done.
 * - The source had nothing: it returns. That is an answer, not a fault.
 * - A fault that may pass, with attempts left: it queues the next attempt and
 *   returns. This item goes, and its successor carries the work on.
 * - A fault that may pass, with no attempts left: it logs an error and
 *   returns, so that an item is not tried for ever.
 * - A fault that will not pass: it logs an error and returns.
 * - An item that cannot be read: it logs an error and returns.
 * - An item that is not due yet: it throws DelayedRequeueException, so the
 *   queue holds the item back and no attempt is used.
 *
 * It never lets an exception out for a failure of the source, because Drupal
 * leaves an item that throws in the queue and would run it again without end.
 * A retry is therefore a thing this worker arranges, with a bounded number of
 * attempts, and not something it leaves to chance.
 */
#[QueueWorker(
  id: ImportQueue::QUEUE_NAME,
  title: new TranslatableMarkup('Open Data Analysis Platform: import observations'),
  // Seconds cron may spend on this queue, and the lease an item is claimed
  // for. A single request of the World Bank has been measured at 15 to 39
  // seconds, and a request may have several pages, so a short lease would let
  // a second worker claim an item that is still being imported.
  cron: ['time' => 300],
)]
final class ObservationImportWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Constructs the worker.
   *
   * The injected services are protected, and not readonly, on purpose: a
   * plugin can be serialized, and Drupal puts its services back only into
   * properties it can reach and set.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\oda_import\Queue\TaskCodec $codec
   *   Reads a queue item.
   * @param \Drupal\oda_import\Run\ObservationImporter $importer
   *   Runs the request.
   * @param \Drupal\oda_import\Queue\ImportQueue $queue
   *   Queues the next attempt.
   * @param \Drupal\oda_import\Queue\RetryPolicy $retries
   *   Says whether and when to try again.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   Says what time it is.
   * @param \Psr\Log\LoggerInterface $logger
   *   Records what happened.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected TaskCodec $codec,
    protected ObservationImporter $importer,
    protected ImportQueue $queue,
    protected RetryPolicy $retries,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get(TaskCodec::class),
      $container->get(ObservationImporter::class),
      $container->get(ImportQueue::class),
      $container->get(RetryPolicy::class),
      $container->get('datetime.time'),
      $container->get('logger.channel.oda_import'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    try {
      $task = $this->codec->decode($data);
    }
    catch (InvalidTaskException $e) {
      // Not something to run and not something to retry. It is dropped, and it
      // is never read as "a plan with nothing in it".
      $this->logger->error('An import queue item was dropped because it cannot be run: @why', ['@why' => $e->getMessage()]);
      return;
    }

    $wait = $this->queue->waitFor($task);
    if ($wait > 0) {
      // Due later. The queue holds it back, and this does not count as an
      // attempt, because nothing was asked of the source.
      throw new DelayedRequeueException($wait, sprintf('Attempt %d of import task %s is due in %d seconds.', $task->attempt, $task->taskId, $wait));
    }

    $outcome = $this->importer->run($task);
    if ($outcome->status !== OutcomeStatus::Retry) {
      // The line about the task comes first and the line about the run, if this
      // task was the last of it, after: that is the order things happened in.
      $this->report($task, $outcome);
      $this->finish($task, $outcome, self::requestStatusOf($outcome->status));
      return;
    }

    if (!$this->retries->mayRetry($task->attempt)) {
      $this->logger->error('Import task @task for @provider gave up after @attempts attempt(s). @scope. Last failure: @why', [
        '@task' => $task->taskId,
        '@provider' => $outcome->provider,
        '@attempts' => $task->attempt,
        '@scope' => $task->scope(),
        '@why' => $outcome->failure ?? 'not said',
      ]);
      // Out of attempts. The request has failed for good, and the run must be
      // told so, or it would wait for it for ever.
      $this->finish($task, $outcome, RequestStatus::Failed);
      return;
    }

    $delay = $this->retries->delayAfter($task->attempt);
    $this->queue->enqueueTask($task->nextAttempt($task->attempt + 1, $this->time->getCurrentTime() + $delay));
    // A request that is waiting for its next attempt is alive, and the run must
    // not be taken for abandoned while it waits.
    if ($task->runId > 0) {
      $this->queue->runStorage()->touch($task->runId, $this->time->getCurrentTime());
    }
    $this->report($task, $outcome->retryingIn($delay));
  }

  /**
   * Records what became of the request, and closes the run if it was the last.
   *
   * The record is written once for each request, by the database, so a queue
   * item that is handed out again after a crash adds nothing and cannot push
   * the run into the wrong status. A request that reports back after its run
   * closed writes nothing either.
   *
   * A task that knows no run (nothing queues one today without a run, but an
   * item could have been made by hand) is simply not recorded.
   */
  private function finish(ImportTask $task, ImportOutcome $outcome, RequestStatus $status): void {
    if ($task->runId < 1) {
      return;
    }

    $storage = $this->queue->runStorage();
    $now = $this->time->getCurrentTime();
    $recorded = $storage->recordRequest(
      $task->runId,
      $task->requestIndex,
      $status,
      $task->attempt,
      $outcome->written,
      $outcome->unresolved,
      $outcome->failure,
      $now,
    );
    if (!$recorded) {
      // Already recorded, or the run is closed. The run's own numbers are right
      // and are not touched.
      $this->logger->info('Import task @task was not recorded against run @run: it was already recorded, or the run has closed.', [
        '@task' => $task->taskId,
        '@run' => $task->runId,
      ]);
    }

    // Closing is attempted either way, and that is deliberate. A worker may die
    // after it recorded the last request and before it closed the run. The item
    // then comes back, finds its request already recorded, and must still be
    // the one to close the run, or nothing would until the run was swept. It
    // costs one read, and it is harmless on a run that is already closed.
    $closed = $storage->closeIfFinished($task->runId, $now);
    if ($closed !== NULL) {
      $progress = $storage->progress($task->runId);
      $this->logger->info('Import run @run for @provider is @status: @counts', [
        '@run' => $task->runId,
        '@provider' => $outcome->provider,
        '@status' => $closed->value,
        '@counts' => $progress === NULL ? 'no record' : sprintf(
          '%d of %d request(s) succeeded, %d failed, %d observation(s) written, %d row(s) unplaced',
          $progress->succeeded(),
          $progress->total,
          $progress->failed,
          $progress->written,
          $progress->unresolved,
        ),
      ]);
    }
  }

  /**
   * Returns what an outcome means for the record of a request.
   */
  private static function requestStatusOf(OutcomeStatus $status): RequestStatus {
    return match ($status) {
      OutcomeStatus::Imported => RequestStatus::Imported,
      OutcomeStatus::PartiallyImported => RequestStatus::Partial,
      OutcomeStatus::NothingToImport => RequestStatus::Empty,
      OutcomeStatus::Failed, OutcomeStatus::Retry => RequestStatus::Failed,
    };
  }

  /**
   * Writes what happened to the log, at the level the outcome deserves.
   */
  private function report(ImportTask $task, ImportOutcome $outcome): void {
    $context = [
      '@provider' => $outcome->provider,
      '@task' => $outcome->taskId,
      '@scope' => $task->scope(),
      '@summary' => $outcome->summary(),
      '@problems' => $outcome->problems === []
        ? 'none'
        : implode(' ', array_slice($outcome->problems, 0, 5)) . (count($outcome->problems) > 5 ? sprintf(' (and %d more)', count($outcome->problems) - 5) : ''),
    ];
    $message = 'Import task @task for @provider: @scope. @summary. Unresolved: @problems';

    match ($outcome->status) {
      OutcomeStatus::Imported, OutcomeStatus::NothingToImport => $this->logger->info($message, $context),
      OutcomeStatus::PartiallyImported => $this->logger->warning($message, $context),
      OutcomeStatus::Retry => $this->logger->warning(
        $message . '. Trying again in @delay seconds, as attempt @next of @max',
        $context + [
          '@delay' => $outcome->retryAfter ?? 0,
          '@next' => $task->attempt + 1,
          '@max' => $this->retries->maxAttempts,
        ],
      ),
      OutcomeStatus::Failed => $this->logger->error($message, $context),
    };
  }

}
