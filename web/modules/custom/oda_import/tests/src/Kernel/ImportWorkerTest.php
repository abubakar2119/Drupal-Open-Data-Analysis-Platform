<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\Tests\oda_import\Support\ProviderAnswers;
use Drupal\Tests\oda_import\Support\RecordingLogger;
use Drupal\Tests\oda_import\Support\RunnableProvider;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Queue\ImportTask;
use Drupal\oda_import\Queue\TaskCodec;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what the queue worker does with an item, and what it leaves behind.
 *
 * Drupal reads the end of processItem() as the answer: a worker that returns
 * has its item deleted, and a worker that throws has its item left in the
 * queue to be run again. So these tests are mostly about which of those two
 * happens, because getting it the wrong way round means either losing work or
 * repeating it for ever.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class ImportWorkerTest extends KernelTestBase {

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
   * Returns a provider that answers once with one row for Brazil.
   */
  private function workingProvider(): RunnableProvider {
    return new RunnableProvider(
      'stub',
      [ProviderAnswers::response()],
      static fn (): NormalizedResult => ProviderAnswers::observations([
        ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 210306415),
      ]),
    );
  }

  /**
   * Returns a provider that fails in a way that may pass.
   */
  private function failingProvider(bool $retryable = TRUE): RunnableProvider {
    return new RunnableProvider('stub', [
      new TransportException('The API answered with HTTP 502.', 502, $retryable),
    ]);
  }

  /**
   * Tests that a request which was imported leaves nothing in the queue.
   */
  public function testAnImportedRequestLeavesTheQueueEmpty(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $logger = new RecordingLogger();
    $worker = $this->workerFor($this->importerFor($this->workingProvider()), NULL, $logger);

    // Returning is how a worker says "done": Drupal then deletes the item.
    $worker->processItem($this->container->get('oda_import.task_codec')->encode($this->taskFor($plan)));

    $this->assertSame(0, $this->importQueue()->count(), 'Nothing was queued again.');
    $this->assertSame(['SP.POP.TOTL/BRA/2022' => 210306415.0], $this->storedObservations());
    $this->assertSame('info', $logger->records[0]['level'], 'A clean import is worth one line at info.');
    $this->assertStringContainsString('1 written (1 new, 0 updated)', $logger->records[0]['message']);
  }

  /**
   * Tests that a failure which may pass is queued again as a later attempt.
   */
  public function testFailureThatMayPassIsQueuedAgain(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $logger = new RecordingLogger();
    $worker = $this->workerFor($this->importerFor($this->failingProvider()), $this->retryPolicy(), $logger);
    $task = $this->taskFor($plan);
    $now = $this->container->get('datetime.time')->getCurrentTime();

    $worker->processItem($this->container->get('oda_import.task_codec')->encode($task));

    $waiting = $this->waitingTasks();
    $this->assertCount(1, $waiting, 'The work was handed to a successor item.');
    $this->assertSame(2, $waiting[0]->attempt);
    $this->assertSame($task->taskId, $waiting[0]->taskId, 'It is the same unit of work.');
    $this->assertSame(0, $waiting[0]->requestIndex);
    $this->assertEquals($plan, $waiting[0]->plan, 'With the whole plan still in it.');
    $this->assertGreaterThanOrEqual($now + 30, $waiting[0]->notBefore, 'And it waits before it runs.');
    $this->assertSame('warning', $logger->records[0]['level']);
    $this->assertStringContainsString('Trying again in 30 seconds, as attempt 2 of 4', $logger->records[0]['message']);
    $this->assertSame([], $this->storedObservations());
  }

  /**
   * Tests that a task which is not due yet is held back, and keeps its turn.
   */
  public function testTaskThatIsNotDueIsHeldBack(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $provider = $this->workingProvider();
    $worker = $this->workerFor($this->importerFor($provider));
    $now = $this->container->get('datetime.time')->getCurrentTime();
    $payload = $this->container->get('oda_import.task_codec')->encode($this->taskFor($plan, 0, 2, $now + 90));

    try {
      $worker->processItem($payload);
      $this->fail('A task that is not due was run.');
    }
    catch (DelayedRequeueException $e) {
      $this->assertGreaterThan(0, $e->getDelay());
      $this->assertLessThanOrEqual(90, $e->getDelay());
    }

    $this->assertSame([], $provider->fetched, 'The source was not asked anything.');
    $this->assertSame(1, $provider->answersLeft());
    $this->assertSame([], $this->storedObservations());
  }

  /**
   * Tests that the last attempt is the last: nothing is queued after it.
   */
  public function testTheLastAttemptIsTheLast(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $logger = new RecordingLogger();
    $worker = $this->workerFor($this->importerFor($this->failingProvider()), $this->retryPolicy(3), $logger);

    // The third attempt of a policy that allows three.
    $worker->processItem($this->container->get('oda_import.task_codec')->encode($this->taskFor($plan, 0, 3)));

    $this->assertSame(0, $this->importQueue()->count(), 'An item is not retried for ever.');
    $this->assertSame('error', $logger->records[0]['level']);
    $this->assertStringContainsString('gave up after 3 attempt(s)', $logger->records[0]['message']);
    $this->assertStringContainsString('HTTP 502', $logger->records[0]['message']);
  }

  /**
   * Tests that a failure which cannot pass is not tried again at all.
   */
  public function testFailureThatCannotPassIsNotTriedAgain(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $logger = new RecordingLogger();
    $worker = $this->workerFor($this->importerFor($this->failingProvider(FALSE)), NULL, $logger);

    $worker->processItem($this->container->get('oda_import.task_codec')->encode($this->taskFor($plan)));

    $this->assertSame(0, $this->importQueue()->count(), 'The first attempt was also the last.');
    $this->assertSame('error', $logger->records[0]['level']);
  }

  /**
   * Tests that a whole run of retries ends, and imports when the source heals.
   *
   * This is the outage that was measured: the source fails for a while and then
   * answers. Each attempt hands on to the next, and the last one stores the
   * data.
   */
  public function testRetriesEndWithAnImportWhenTheSourceHeals(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $codec = $this->container->get('oda_import.task_codec');
    $queue = $this->importQueue();
    $queue->enqueue($plan);
    $attempts = [];

    for ($round = 1; $round <= 3; $round++) {
      $item = $this->claimItem();
      $task = $codec->decode($this->payloadOf($item));
      $attempts[] = $task->attempt;
      // The source fails twice and then answers.
      $provider = $round < 3 ? $this->failingProvider() : $this->workingProvider();
      // A task queued as a later attempt is due at once here, so that the
      // rounds can be run without waiting.
      $due = $task->attempt === 1 ? $task : $task->nextAttempt($task->attempt, 0);
      $this->workerFor($this->importerFor($provider), $this->retryPolicy())->processItem($codec->encode($due));
      $queue->queue()->deleteItem($item);
    }

    $this->assertSame([1, 2, 3], $attempts, 'Each attempt was handed to the next.');
    $this->assertSame(0, $queue->count(), 'And the queue is empty when it worked.');
    $this->assertSame(['SP.POP.TOTL/BRA/2022' => 210306415.0], $this->storedObservations());
  }

  /**
   * Tests that an item which cannot be read is dropped, with a reason.
   */
  public function testAnItemThatCannotBeReadIsDropped(): void {
    $logger = new RecordingLogger();
    $worker = $this->workerFor($this->importerFor($this->workingProvider()), NULL, $logger);

    // None of these may throw: an item that throws is run again for ever.
    foreach (['not a payload at all', '', 'O:11:"ArrayObject":0:{}'] as $payload) {
      $worker->processItem($payload);
    }

    $this->assertCount(3, $logger->records);
    foreach ($logger->records as $record) {
      $this->assertSame('error', $record['level']);
      $this->assertStringContainsString('cannot be run', $record['message']);
    }
    $this->assertSame(0, $this->importQueue()->count());
    $this->assertSame([], $this->storedObservations());
  }

  /**
   * Tests that an item of another version is dropped, not read as empty.
   */
  public function testAnItemOfAnotherVersionIsDropped(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $logger = new RecordingLogger();
    $provider = $this->workingProvider();
    $worker = $this->workerFor($this->importerFor($provider), NULL, $logger);
    $payload = $this->container->get('oda_import.task_codec')->encode(
      new ImportTask('old', $plan, 0, 1, 0, 1, ImportTask::VERSION + 1),
    );

    $worker->processItem($payload);

    $this->assertSame('error', $logger->records[0]['level']);
    $this->assertStringContainsString('written for version', $logger->records[0]['message']);
    $this->assertSame([], $provider->fetched, 'Nothing was asked of the source.');
    $this->assertSame([], $this->storedObservations(), 'And an unreadable item is not an import of nothing.');
  }

  /**
   * Tests that one request failing leaves the others' data alone.
   *
   * Each request of a plan is its own item, which is what makes a half-done
   * plan safe: the one that failed comes back, and the one that worked does
   * not.
   */
  public function testOneRequestFailingLeavesTheOthersAlone(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $queue = $this->importQueue();
    $queue->enqueue($plan);
    $this->assertSame(2, $queue->count());

    // The first request works.
    $first = $this->claimItem();
    $this->workerFor($this->importerFor($this->workingProvider()))->processItem($this->payloadOf($first));
    $queue->queue()->deleteItem($first);

    // The second fails in a way that may pass.
    $second = $this->claimItem();
    $this->workerFor($this->importerFor($this->failingProvider()), $this->retryPolicy())->processItem($this->payloadOf($second));
    $queue->queue()->deleteItem($second);

    $this->assertSame(['SP.POP.TOTL/BRA/2022' => 210306415.0], $this->storedObservations(), 'What worked was kept.');
    $waiting = $this->waitingTasks();
    $this->assertCount(1, $waiting, 'Only the request that failed is waiting.');
    $this->assertSame(1, $waiting[0]->requestIndex, 'And it is the second one.');
    $this->assertSame(2, $waiting[0]->attempt);
  }

  /**
   * Tests that retrying one request does not fetch the others again.
   */
  public function testRetryingOneRequestDoesNotFetchTheOthers(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $codec = $this->container->get('oda_import.task_codec');
    $retry = $this->taskFor($plan, 1, 2);
    $provider = new RunnableProvider(
      'stub',
      [ProviderAnswers::response()],
      static fn (): NormalizedResult => ProviderAnswers::observations([
        ProviderAnswers::row('NY.GDP.MKTP.CD', 'BRA', '2022', 1920095562018.0),
      ]),
    );

    $this->workerFor($this->importerFor($provider))->processItem($codec->encode($retry));

    $this->assertCount(1, $provider->fetched, 'One request was fetched, not both.');
    $this->assertSame(['NY.GDP.MKTP.CD'], $provider->fetched[0]->indicators);
    $this->assertSame(['NY.GDP.MKTP.CD/BRA/2022' => 1920095562018.0], $this->storedObservations());
  }

  /**
   * Tests that a partly placed request is reported as a warning, not an error.
   */
  public function testPartlyPlacedRequestOnlyWarns(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND'], ['SP.POP.TOTL']);
    $this->database()->delete('oda_area')->condition('code', 'IND')->execute();
    $logger = new RecordingLogger();
    $provider = new RunnableProvider(
      'stub',
      [ProviderAnswers::response()],
      static fn (): NormalizedResult => ProviderAnswers::observations([
        ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0),
        ProviderAnswers::row('SP.POP.TOTL', 'IND', '2022', 2.0),
      ]),
    );

    $this->workerFor($this->importerFor($provider), NULL, $logger)->processItem(
      $this->container->get('oda_import.task_codec')->encode($this->taskFor($plan)),
    );

    $this->assertSame('warning', $logger->records[0]['level']);
    $this->assertStringContainsString('1 unresolved', $logger->records[0]['message']);
    $this->assertStringContainsString('The area IND has no entity', $logger->records[0]['message']);
    $this->assertSame(0, $this->importQueue()->count(), 'A row that cannot be placed is not worth retrying.');
  }

  /**
   * Tests that the log says who, what and how much, and no more.
   */
  public function testTheLogSaysWhoWhatAndHowMuch(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $logger = new RecordingLogger();

    $this->workerFor($this->importerFor($this->workingProvider()), NULL, $logger)->processItem(
      $this->container->get('oda_import.task_codec')->encode($this->taskFor($plan)),
    );

    $message = $logger->records[0]['message'];
    $expectations = [
      'stub', 'task-0', 'SP.POP.TOTL', 'BRA', '2022', 'imported',
      '1 received', '1 normalized', '1 written', '0 unresolved',
      '1 page(s)', 'attempt 1',
    ];
    foreach ($expectations as $expected) {
      $this->assertStringContainsString($expected, $message, "The log says \"$expected\".");
    }
  }

  /**
   * Tests that a plan which cannot be run never reaches the queue.
   */
  public function testPreviewIsNeverQueued(): void {
    $ready = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $preview = new ImportPlan('stub', $ready->scope, $ready->status, TRUE, $ready->areas, $ready->indicators, $ready->requests, $ready->expected, $ready->metadata);

    $this->expectException(\InvalidArgumentException::class);
    $this->importQueue()->enqueue($preview);
  }

  /**
   * Tests that the codec the worker uses is the one the queue service uses.
   */
  public function testTheWorkerReadsWhatTheQueueWrote(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $this->importQueue()->enqueue($plan);
    $task = $this->container->get(TaskCodec::class)->decode($this->payloadOf($this->claimItem()));
    $this->assertSame(1, $task->attempt);
    $this->assertEquals($plan->requests[0], $task->request());
  }

}
