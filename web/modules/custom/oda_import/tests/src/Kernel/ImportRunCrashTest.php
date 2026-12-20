<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\Core\Queue\DatabaseQueue;
use Drupal\Core\Queue\QueueFactory;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\Tests\oda_import\Support\ProviderAnswers;
use Drupal\Tests\oda_import\Support\RecordingLogger;
use Drupal\Tests\oda_import\Support\RunnableProvider;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_import\Entity\ImportRun;
use Drupal\oda_import\Queue\ImportQueue;
use Drupal\oda_import\Queue\ImportTask;
use Drupal\oda_import\Run\RequestStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what happens to a run when a worker dies, or when two of them meet.
 *
 * Drupal's queue hands an item out for a while and deletes it when the worker
 * returns. A worker that dies in between does not lose the item: the item comes
 * back, and the request is run again. So everything a worker does must be safe
 * to do twice, and that is what is shown here, point by point along the way a
 * worker goes: it imports, records, closes the run, and only then does the
 * queue delete the item. A crash is acted out by not deleting the item and
 * handing it out again.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class ImportRunCrashTest extends KernelTestBase {

  use ImportTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_import'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTables();
  }

  /**
   * Returns a provider that answers any number of times with the given rows.
   *
   * @param list<array{indicator: string, area: string, period: string, value: int|float|null, obs_status: string, fetched: int}> $rows
   *   What it sends for every request.
   * @param int $answers
   *   How many requests it will answer.
   */
  private function providerSending(array $rows, int $answers = 6): RunnableProvider {
    return new RunnableProvider(
      'stub',
      array_fill(0, $answers, ProviderAnswers::response()),
      static fn (): NormalizedResult => ProviderAnswers::observations($rows),
    );
  }

  /**
   * Returns a provider that fails the given number of times, retryably.
   *
   * @param int $failures
   *   How many requests fail before it starts to answer.
   * @param list<array{indicator: string, area: string, period: string, value: int|float|null, obs_status: string, fetched: int}> $rows
   *   What it sends once it answers.
   */
  private function providerFailing(int $failures, array $rows = []): RunnableProvider {
    $answers = [];
    for ($i = 0; $i < $failures; $i++) {
      $answers[] = new TransportException('The API answered with HTTP 502.', 502, TRUE);
    }
    $answers[] = ProviderAnswers::response();

    return new RunnableProvider(
      'stub',
      $answers,
      static fn (): NormalizedResult => ProviderAnswers::observations($rows),
    );
  }

  /**
   * Returns the numbers of the requests recorded against a run.
   *
   * @return array<int, array<string, mixed>>
   *   One record for each request that has reported, by request number.
   */
  private function records(ImportRun $run): array {
    return $this->importQueue()->runStorage()->requestRecords((int) $run->id());
  }

  /**
   * Tests a worker that dies after recording its request, before the delete.
   *
   * The headline case. The request is recorded, the run may even be closed, and
   * then the process dies before Drupal deletes the item. The lease runs out,
   * the item is handed out again, and the whole request is run a second time.
   * Nothing about the run may change.
   */
  public function testCrashAfterRecordingBeforeTheQueueDeletesTheItem(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $rows = [ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 100.0)];
    $provider = $this->providerSending($rows);
    $logger = new RecordingLogger();
    $worker = $this->workerFor($this->importerFor($provider), NULL, $logger);

    // The first time round: everything is done, and then the process dies.
    $item = $this->claimItem();
    $worker->processItem($this->payloadOf($item));
    $rowAfterFirst = $this->runRow($id);
    $recordsAfterFirst = $this->records($run);
    $observationsAfterFirst = $this->storedObservations();
    $this->assertSame('completed', $rowAfterFirst['status'], 'The run was closed before the process died.');

    // The lease runs out, and the same item is handed out again.
    $this->importQueue()->queue()->releaseItem($item);
    $again = $this->claimItem();
    $this->assertSame($this->payloadOf($item), $this->payloadOf($again), 'It is the same item.');
    $worker->processItem($this->payloadOf($again));
    $this->importQueue()->queue()->deleteItem($again);

    $this->assertCount(2, $provider->fetched, 'The request really was run twice.');
    $this->assertSame($rowAfterFirst, $this->runRow($id), 'The run is exactly as it was: not its status, its times or its counters.');
    $this->assertSame($recordsAfterFirst, $this->records($run), 'There is still one record, and it is the first.');
    $this->assertSame($observationsAfterFirst, $this->storedObservations(), 'And no observation was added or changed.');
    $this->assertCount(1, $this->rows('oda_observation'));
    $this->assertSame(1, (int) $rowAfterFirst['requests_done'], 'Counted once.');
    $this->assertSame(1, (int) $this->runRow($id)['rows_written']);
    $this->assertSame(0, $this->importQueue()->count(), 'The item is gone at last.');
    $messages = implode("\n", array_column($logger->records, 'message'));
    $this->assertStringContainsString('was not recorded against run ' . $id, $messages, 'And the second pass said that it added nothing.');
  }

  /**
   * Tests the same crash in a run of two requests, where the run closes later.
   *
   * The first request's item comes back after the run has been told about it
   * once. Counting it again would let the run close with the second request
   * still outstanding.
   */
  public function testRecordedRequestComingBackDoesNotCloseTheRunEarly(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $worker = $this->workerFor($this->importerFor($this->providerSending([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0)])));

    $first = $this->claimItem();
    $worker->processItem($this->payloadOf($first));
    $this->importQueue()->queue()->releaseItem($first);

    // The item for the first request comes back, and is run again.
    $again = $this->claimItem();
    $this->assertSame($this->payloadOf($first), $this->payloadOf($again));
    $worker->processItem($this->payloadOf($again));

    $this->assertSame('running', $this->runRow($id)['status'], 'One request has reported, however often. The other has not.');
    $this->assertNull($this->runRow($id)['finished']);
    $this->assertCount(1, $this->records($run));

    // Only now does the second request finish.
    $this->importQueue()->queue()->deleteItem($again);
    $second = $this->claimItem();
    $this->assertNotSame($this->payloadOf($first), $this->payloadOf($second), 'The other request.');
    $worker->processItem($this->payloadOf($second));

    $this->assertSame('completed', $this->runRow($id)['status']);
    $this->assertCount(2, $this->records($run));
  }

  /**
   * Tests a worker that dies after recording the LAST request, before closing.
   *
   * The run has every record it needs and is still open, because the process
   * died between the two statements. The item that comes back finds its
   * request already recorded, and it must still close the run, or nothing would
   * until a sweep. This is the case that closing "only if I recorded it" would
   * get wrong.
   */
  public function testCrashAfterRecordingTheLastRequestBeforeClosingTheRun(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $rows = [ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 100.0)];
    $logger = new RecordingLogger();
    $worker = $this->workerFor($this->importerFor($this->providerSending($rows)), NULL, $logger);

    // What a worker does up to the crash: it imports, and it records. The run
    // is not closed.
    $item = $this->claimItem();
    $task = $this->container->get('oda_import.task_codec')->decode($this->payloadOf($item));
    $this->importerFor($this->providerSending($rows))->run($task);
    $this->assertTrue($this->importQueue()->runStorage()->recordRequest($id, 0, RequestStatus::Imported, 1, 1, 0, NULL, time()));
    $this->assertSame('running', $this->runRow($id)['status'], 'The process died here: everything is recorded and the run is open.');
    $this->assertSame(0, (int) $this->runRow($id)['requests_done']);

    // The item comes back.
    $this->importQueue()->queue()->releaseItem($item);
    $again = $this->claimItem();
    $worker->processItem($this->payloadOf($again));

    $row = $this->runRow($id);
    $this->assertSame('completed', $row['status'], 'The returning item closed the run.');
    $this->assertNull($row['open_key']);
    $this->assertSame(1, (int) $row['requests_done']);
    $this->assertSame(1, (int) $row['rows_written']);
    $messages = implode("\n", array_column($logger->records, 'message'));
    $this->assertStringContainsString('Import run ' . $id . ' for stub is completed', $messages);
    $this->assertStringContainsString('was not recorded against run', $messages, 'It added no record: the request had one.');
  }

  /**
   * Tests a worker that dies after importing its rows, before recording.
   *
   * The rows are stored and nothing says so. The item comes back, imports the
   * same rows again, which changes nothing because the write is repeatable, and
   * records the request once.
   */
  public function testCrashAfterImportingBeforeRecording(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $rows = [
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2021', 1.0),
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 2.0),
    ];
    $item = $this->claimItem();
    $task = $this->container->get('oda_import.task_codec')->decode($this->payloadOf($item));
    $outcome = $this->importerFor($this->providerSending($rows))->run($task);
    $this->assertSame(2, $outcome->inserted, 'The rows are stored, and no record says so.');
    $this->assertSame([], $this->records($run));
    $stored = $this->storedObservations();

    $this->importQueue()->queue()->releaseItem($item);
    $this->workerFor($this->importerFor($this->providerSending($rows)))->processItem($this->payloadOf($this->claimItem()));

    $this->assertSame($stored, $this->storedObservations(), 'The same rows, once.');
    $this->assertCount(2, $this->rows('oda_observation'));
    $this->assertCount(1, $this->records($run), 'Recorded once, by the second pass.');
    $row = $this->runRow($id);
    $this->assertSame('completed', $row['status']);
    $this->assertSame(2, (int) $row['rows_written'], 'Two rows, not four.');
  }

  /**
   * Tests a worker that dies after queuing a retry, before deleting its item.
   *
   * Two retries of the same request now exist. Both will run. The request must
   * still be counted once, and the second to finish must add nothing.
   */
  public function testCrashAfterQueuingRetryLeavesTwoRetriesThatCountOnce(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $rows = [ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 5.0)];
    // It fails the first two times it is asked: once for each pass of the
    // first attempt.
    $provider = $this->providerFailing(2, $rows);
    $worker = $this->workerFor($this->importerFor($provider), $this->retryPolicy());

    $item = $this->claimItem();
    $worker->processItem($this->payloadOf($item));
    $this->importQueue()->queue()->releaseItem($item);
    $worker->processItem($this->payloadOf($this->claimItem()));
    // The original is still claimed, so what is waiting is the two successors.
    $retries = $this->waitingTasks();
    $this->assertSame([2, 2], array_map(static fn ($task): int => $task->attempt, $retries), 'Two successors for one attempt: the wasted work is real.');
    $this->assertSame('running', $this->runRow($id)['status'], 'Waiting to retry is not an end.');
    $beforeRetries = $this->records($run);
    $this->assertSame([], $beforeRetries, 'And is not recorded as one.');

    // Both retries run, now that the source answers.
    $answering = $this->workerFor($this->importerFor($this->providerSending($rows)));
    foreach ($retries as $retry) {
      $answering->processItem($this->container->get('oda_import.task_codec')->encode($retry->nextAttempt(2, 0)));
    }

    $afterRetries = $this->records($run);
    $this->assertCount(1, $afterRetries, 'The request is recorded once.');
    $row = $this->runRow($id);
    $this->assertSame('completed', $row['status']);
    $this->assertSame(1, (int) $row['rows_written'], 'And counted once.');
    $this->assertCount(1, $this->rows('oda_observation'));
  }

  /**
   * Tests two workers that are in the middle of the SAME request at once.
   *
   * Not one after the other: the second runs to the end while the first is
   * still fetching. This is two processes that were both handed the item, which
   * is what a lease that ran out too soon would do. The first to record wins,
   * and the other finds it done.
   */
  public function testTwoWorkersInTheMiddleOfTheSameRequest(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $payload = $this->payloadOf($this->claimItem());
    $loggerB = new RecordingLogger();
    $workerB = $this->workerFor($this->importerFor($this->providerSending([
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2021', 1.0),
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 2.0),
    ])), NULL, $loggerB);
    $entered = FALSE;
    $loggerA = new RecordingLogger();
    $providerA = new RunnableProvider(
      'stub',
      [ProviderAnswers::response()],
      function () use (&$entered, $workerB, $payload): NormalizedResult {
        // While A is in the middle of its request, B runs the whole of its own.
        if (!$entered) {
          $entered = TRUE;
          $workerB->processItem($payload);
        }
        return ProviderAnswers::observations([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 9.0)]);
      },
    );

    $this->workerFor($this->importerFor($providerA), NULL, $loggerA)->processItem($payload);

    $this->assertTrue($entered, 'B did run in the middle of A.');
    $records = $this->records($run);
    $this->assertCount(1, $records, 'One record for one request.');
    $this->assertSame(2, $records[0]['rows_written'], 'B finished first, so B\'s record stands.');
    $row = $this->runRow($id);
    $this->assertSame('completed', $row['status']);
    $this->assertSame(2, (int) $row['rows_written'], 'Counted from B\'s record only, not added to A\'s.');
    $this->assertSame(1, (int) $row['requests_done']);
    $this->assertStringContainsString('Import run ' . $id . ' for stub is completed', implode("\n", array_column($loggerB->records, 'message')), 'B closed the run.');
    $this->assertStringNotContainsString('is completed', implode("\n", array_column($loggerA->records, 'message')), 'A did not.');
    $this->assertStringContainsString('was not recorded against run', implode("\n", array_column($loggerA->records, 'message')));
    $this->assertCount(2, $this->rows('oda_observation'), 'The data of both is stored, and A\'s newer value stands for 2022.');
    $this->assertSame(9.0, $this->storedObservations()['SP.POP.TOTL/BRA/2022']);
  }

  /**
   * Tests that the last of two workers on different requests closes the run.
   *
   * B finishes request 1 while A is still in the middle of request 0, so A is
   * the one that finds the run complete.
   */
  public function testLastWorkerToFinishClosesTheRun(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $first = $this->payloadOf($this->claimItem());
    $second = $this->payloadOf($this->claimItem());
    $workerB = $this->workerFor($this->importerFor($this->providerSending([ProviderAnswers::row('NY.GDP.MKTP.CD', 'BRA', '2022', 8.0)])));
    $entered = FALSE;
    $loggerA = new RecordingLogger();
    $providerA = new RunnableProvider(
      'stub',
      [ProviderAnswers::response()],
      function () use (&$entered, $workerB, $second): NormalizedResult {
        if (!$entered) {
          $entered = TRUE;
          $workerB->processItem($second);
          $this->assertSame('running', $this->runRow(1)['status'], 'B finished, and A has not: the run is still open.');
        }
        return ProviderAnswers::observations([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 7.0)]);
      },
    );

    $this->workerFor($this->importerFor($providerA), NULL, $loggerA)->processItem($first);

    $this->assertTrue($entered);
    $row = $this->runRow($id);
    $this->assertSame('completed', $row['status']);
    $this->assertCount(2, $this->records($run));
    $this->assertSame(2, (int) $row['rows_written']);
    $this->assertStringContainsString('Import run ' . $id . ' for stub is completed', implode("\n", array_column($loggerA->records, 'message')), 'A, the last to finish, closed it.');
  }

  /**
   * Tests that a request that is retried is not an end, and its exhaustion is.
   *
   * No record is written for an attempt that will be retried. When the last
   * attempt fails, the request is recorded as failed, the run closes, and its
   * error says why.
   */
  public function testRetryExhaustionRecordsTheFailureAndClosesTheRun(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $codec = $this->container->get('oda_import.task_codec');
    $provider = $this->providerFailing(2);
    $worker = $this->workerFor($this->importerFor($provider), $this->retryPolicy(2));
    $this->database()->update('oda_import_run')->fields(['changed' => 1000])->condition('id', $id)->execute();

    // Attempt 1 fails and is retried. The run is not told: nothing has ended.
    $item = $this->claimItem();
    $worker->processItem($this->payloadOf($item));
    $this->importQueue()->queue()->deleteItem($item);
    $this->assertSame([], $this->records($run));
    $row = $this->runRow($id);
    $this->assertSame('running', $row['status']);
    $this->assertGreaterThan(1000, (int) $row['changed'], 'But it is alive: waiting to retry counts as progress.');

    // Attempt 2 is the last, and fails. Now the request has ended.
    $retry = $this->claimItem();
    $this->assertSame(2, $codec->decode($this->payloadOf($retry))->attempt);
    $worker->processItem($this->dueNow($this->payloadOf($retry)));

    $records = $this->records($run);
    $this->assertSame('failed', $records[0]['status']);
    $this->assertSame(2, $records[0]['attempts'], 'It ran out of attempts at the second.');
    $this->assertStringContainsString('HTTP 502', (string) $records[0]['last_error']);
    $row = $this->runRow($id);
    $this->assertSame('failed', $row['status']);
    $this->assertSame(1, (int) $row['requests_failed']);
    $this->assertSame(0, (int) $row['requests_done']);
    $this->assertStringContainsString('HTTP 502', (string) $row['last_error']);
    $this->assertNull($row['open_key']);
  }

  /**
   * Tests that a retry which succeeds records the attempt that did.
   */
  public function testRetrySucceedingRecordsItsAttemptNumber(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $rows = [ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 5.0)];
    $worker = $this->workerFor($this->importerFor($this->providerFailing(1, $rows)), $this->retryPolicy());

    $first = $this->claimItem();
    $worker->processItem($this->payloadOf($first));
    $this->importQueue()->queue()->deleteItem($first);
    $retry = $this->claimItem();
    $worker->processItem($this->dueNow($this->payloadOf($retry)));

    $records = $this->records($run);
    $this->assertSame('imported', $records[0]['status']);
    $this->assertSame(2, $records[0]['attempts'], 'It took two attempts.');
    $this->assertSame('completed', $this->runRow($id)['status']);
  }

  /**
   * Tests that a request which fails for good does not harm another's data.
   */
  public function testOneRequestFailingForGoodLeavesTheOthersAlone(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $good = $this->workerFor($this->importerFor($this->providerSending([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 4.0)])));
    $bad = $this->workerFor($this->importerFor(new RunnableProvider('stub', [new TransportException('The API answered with HTTP 404.', 404, FALSE)])));

    $good->processItem($this->payloadOf($this->claimItem()));
    $midway = $this->runRow($id);
    $this->assertSame('running', $midway['status']);
    $bad->processItem($this->payloadOf($this->claimItem()));

    $row = $this->runRow($id);
    $this->assertSame('partial', $row['status']);
    $this->assertSame(['SP.POP.TOTL/BRA/2022' => 4.0], $this->storedObservations(), 'What the good request brought is kept.');
    $this->assertSame(1, (int) $row['requests_done']);
    $this->assertSame(1, (int) $row['requests_failed']);
    $this->assertSame(4 - 3, (int) $row['rows_written']);
    $statuses = array_column($this->records($run), 'status');
    sort($statuses);
    $this->assertSame(['failed', 'imported'], $statuses);
  }

  /**
   * Tests that rows left unplaced make the request and the run partial.
   */
  public function testUnplacedRowsMakeTheRunPartial(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $this->database()->delete('oda_area')->condition('code', 'IND')->execute();
    $worker = $this->workerFor($this->importerFor($this->providerSending([
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0),
      ProviderAnswers::row('SP.POP.TOTL', 'IND', '2022', 2.0),
    ])));

    $worker->processItem($this->payloadOf($this->claimItem()));

    $this->assertSame('partial', $this->records($run)[0]['status']);
    $row = $this->runRow($id);
    $this->assertSame('partial', $row['status']);
    $this->assertSame(1, (int) $row['rows_written']);
    $this->assertSame(1, (int) $row['rows_unresolved']);
  }

  /**
   * Tests that an answer with nothing in it is a success for the run.
   */
  public function testAnEmptyAnswerCompletesTheRun(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();

    $this->workerFor($this->importerFor($this->providerSending([])))->processItem($this->payloadOf($this->claimItem()));

    $this->assertSame('empty', $this->records($run)[0]['status']);
    $this->assertSame('completed', $this->runRow($id)['status'], 'The source said there is none. That is an answer.');
    $this->assertSame(0, (int) $this->runRow($id)['rows_written']);
  }

  /**
   * Tests that an item that cannot be read leaves its run open until swept.
   *
   * It carries no run, because it cannot be read, so it cannot report. This is
   * the one hole that counting cannot close, which is what the sweep is for.
   */
  public function testUnreadableItemLeavesTheRunOpen(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $run = $this->importQueue()->enqueue($plan);
    $id = (int) $run->id();
    $worker = $this->workerFor($this->importerFor($this->providerSending([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0)])));

    // One item is intact. The other is damaged on its way out of the queue.
    $worker->processItem($this->payloadOf($this->claimItem()));
    $worker->processItem('damaged beyond reading');

    $row = $this->runRow($id);
    $this->assertSame('running', $row['status'], 'A request is missing, and the run cannot know why.');
    $this->assertCount(1, $this->records($run));
    $this->assertSame(1, $this->importQueue()->runStorage()->progress($id)?->outstanding());
  }

  /**
   * Tests that a task whose run is gone still imports its data.
   *
   * Nothing is recorded, and nothing fails: the data is the point.
   */
  public function testTaskWhoseRunIsGoneStillImports(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $task = $this->taskFor($plan, 0, 1, 0, 424242);
    $worker = $this->workerFor($this->importerFor($this->providerSending([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 3.0)])));

    $worker->processItem($this->container->get('oda_import.task_codec')->encode($task));

    $this->assertSame(['SP.POP.TOTL/BRA/2022' => 3.0], $this->storedObservations());
    $this->assertSame(0, (int) $this->database()->query('SELECT COUNT(*) FROM {oda_import_run_request}')->fetchField());
  }

  /**
   * Tests that an item written before runs existed is refused, not run.
   *
   * It knows no run, so a run whose requests were queued then could never
   * close. Refusing it is the safe answer, and it is logged.
   */
  public function testItemFromBeforeRunsExistedIsRefused(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $logger = new RecordingLogger();
    $provider = $this->providerSending([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0)]);
    $worker = $this->workerFor($this->importerFor($provider), NULL, $logger);
    $old = $this->container->get('oda_import.task_codec')->encode(new ImportTask('old', $plan, 0, 1, 0, 0, 1));

    $worker->processItem($old);

    $this->assertSame('error', $logger->records[0]['level']);
    $this->assertStringContainsString('written for version 1 of the plan, and this release runs version 2', $logger->records[0]['message']);
    $this->assertSame([], $provider->fetched, 'Nothing was asked of the source.');
    $this->assertSame([], $this->storedObservations());
  }

  /**
   * Tests that the run is opened and its items queued as one piece.
   *
   * If queuing the second item fails, the run and the first item must not be
   * left behind: a run that expects two requests and has one could never close.
   *
   * This is acted out on a site that has never queued anything, which is the
   * first import there ever is, and so the hardest case: Drupal's queue makes
   * its table the first time an item is put in, and a table made in the middle
   * of a transaction commits it. The queue table is therefore made first, and a
   * test that began with the table already there would never have shown it.
   */
  public function testRunAndItemsAreQueuedAsOnePieceEvenTheFirstTime(): void {
    $this->assertFalse($this->database()->schema()->tableExists('queue'), 'Nothing has ever been queued here.');
    $connection = $this->database();
    $failing = new class(ImportQueue::QUEUE_NAME, $connection) extends DatabaseQueue {

      /**
       * How many items were put in.
       */
      public int $created = 0;

      /**
       * {@inheritdoc}
       */
      public function createItem($data) {
        $this->created++;
        if ($this->created === 2) {
          throw new \RuntimeException('The queue broke on the second item.');
        }
        return parent::createItem($data);
      }

    };
    $factory = $this->createStub(QueueFactory::class);
    $factory->method('get')->willReturnCallback(
      static fn (string $name): DatabaseQueue => $name === ImportQueue::QUEUE_NAME ? $failing : new DatabaseQueue($name, $connection),
    );
    $queue = new ImportQueue(
      $factory,
      $this->container->get('oda_import.task_codec'),
      $this->container->get('datetime.time'),
      $this->container->get('uuid'),
      $this->container->get('entity_type.manager'),
      $connection,
      $this->container->get('oda_import.run_sweeper'),
    );
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);

    try {
      $queue->enqueue($plan);
      $this->fail('A queue that broke was not noticed.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString('broke on the second item', $e->getMessage());
    }

    $this->assertTrue($this->database()->schema()->tableExists('queue'), 'The table was made, before the transaction.');
    $this->assertSame(0, (int) $this->database()->query('SELECT COUNT(*) FROM {oda_import_run}')->fetchField(), 'No run was left behind.');
    $this->assertSame(0, $this->importQueue()->count(), 'And no item of it: the first one was taken back.');
    $this->assertSame(0, (int) $this->database()->query('SELECT COUNT(*) FROM {queue}')->fetchField(), 'Nor the warm-up item.');
    // And the work is free to be queued properly afterwards.
    $this->assertNotNull($this->importQueue()->enqueue($plan)->id());
  }

  /**
   * Tests that the log says how a run ended, with counts and nothing private.
   */
  public function testTheLogSaysHowTheRunEnded(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $run = $this->importQueue()->enqueue($plan);
    $logger = new RecordingLogger();
    $good = $this->workerFor($this->importerFor($this->providerSending([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 4.0)])), NULL, $logger);
    $bad = $this->workerFor($this->importerFor(new RunnableProvider('stub', [new TransportException('The API answered with HTTP 404.', 404, FALSE)])), NULL, $logger);

    $good->processItem($this->payloadOf($this->claimItem()));
    $bad->processItem($this->payloadOf($this->claimItem()));

    $lines = array_column($logger->records, 'message');
    $last = (string) end($lines);
    $this->assertStringContainsString('Import run ' . $run->id() . ' for stub is partial: 1 of 2 request(s) succeeded, 1 failed, 1 observation(s) written, 0 row(s) unplaced', $last);
    $this->assertStringNotContainsString('http://', $last);
  }

  /**
   * Tests that the retry policy the worker uses is the bounded one.
   */
  public function testTheConfiguredPolicyIsBounded(): void {
    $policy = $this->container->get('oda_import.retry_policy');

    $this->assertSame(4, $policy->maxAttempts);
    $this->assertFalse($policy->mayRetry(4));
  }

}
