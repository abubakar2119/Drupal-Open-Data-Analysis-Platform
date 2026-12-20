<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Plan\ObservationScope;
use Drupal\oda_import\Plan\PlanStatus;
use Drupal\oda_import\Queue\ImportQueue;
use Drupal\oda_import\Queue\ImportTask;
use Drupal\oda_import\Queue\InvalidTaskException;
use Drupal\oda_import\Queue\TaskCodec;
use Drupal\oda_core\Metadata\MetadataDescription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what goes in the import queue, and what comes back out of it.
 *
 * A queue item is the only thing that carries an approved plan to the worker
 * that runs it, possibly in another process and after a release of the site. So
 * these tests are about two things: that a plan survives the journey whole, and
 * that an item which cannot be trusted is refused rather than half believed.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class ImportQueueTest extends KernelTestBase {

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
   * Returns the codec as Drupal builds it.
   */
  private function codec(): TaskCodec {
    return $this->container->get('oda_import.task_codec');
  }

  /**
   * Tests that one item is queued for each request of a plan.
   */
  public function testQueuesOneItemForEachRequest(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $queue = $this->importQueue();

    $run = $queue->enqueue($plan);

    $this->assertSame(2, $queue->count(), 'One item for each indicator.');
    $this->assertSame(2, (int) $run->get('requests_total')->value, 'And the run knows how many to wait for.');
    $names = [];
    foreach ($this->waitingTasks() as $task) {
      $names[$task->taskId] = TRUE;
      $this->assertSame((int) $run->id(), $task->runId, 'Every item says which run it belongs to.');
    }
    $this->assertCount(2, $names, 'Each has its own name in the log.');
  }

  /**
   * Tests that a queued plan comes back exactly as it went in.
   *
   * It goes through the real queue, so Drupal's own storage of an item is part
   * of what is tested here.
   */
  public function testQueuedPlanSurvivesTheQueue(): void {
    $plan = $this->planFor('stub', ['BRA', 'XD' => ['XD']], ['SP.POP.TOTL']);
    $queue = $this->importQueue();
    $queue->enqueue($plan);

    $payload = $this->payloadOf($this->claimItem());

    $task = $this->codec()->decode($payload);
    $this->assertEquals($plan, $task->plan, 'The whole plan came back, the metadata description included.');
    $this->assertSame(0, $task->requestIndex);
    $this->assertSame(1, $task->attempt);
    $this->assertEquals($plan->requests[0], $task->request());
    // What the worker needs in order to place a row is all there.
    $this->assertNotNull($task->plan->areaId('XD'));
    $this->assertSame(['XD'], $task->plan->metadata->areas[1]->aliases);
  }

  /**
   * Tests that a task holds only the classes it is allowed to hold.
   *
   * The payload itself is read for the names of the classes in it. If a plan
   * ever came to hold something else, the allowed list would have to grow, and
   * this test is what says so.
   */
  public function testTaskHoldsOnlyTheClassesItMay(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $payload = $this->codec()->encode($this->taskFor($plan));

    preg_match_all('/[OE]:\d+:"([^"]+)"/', $payload, $matches);
    $classes = [];
    foreach ($matches[1] as $name) {
      // An enum is written as "Class:CASE".
      $classes[explode(':', $name)[0]] = TRUE;
    }

    $this->assertNotSame([], $classes);
    $this->assertSame([], array_diff(array_keys($classes), TaskCodec::ALLOWED_CLASSES), 'Every class in a task is one the codec allows.');
  }

  /**
   * Tests that an item of another version is refused and not run.
   */
  public function testItemOfAnotherVersionIsRefused(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $payload = $this->codec()->encode(new ImportTask('t', $plan, 0, 1, 0, 1, ImportTask::VERSION + 1));

    $this->expectException(InvalidTaskException::class);
    $this->expectExceptionMessage(sprintf('written for version %d of the plan, and this release runs version %d', ImportTask::VERSION + 1, ImportTask::VERSION));
    $this->codec()->decode($payload);
  }

  /**
   * Tests that an item asking for a request the plan has not is refused.
   */
  public function testItemAskingForMissingRequestIsRefused(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $payload = $this->codec()->encode($this->taskFor($plan, 5));

    $this->expectException(InvalidTaskException::class);
    $this->expectExceptionMessage('asks for request 5 of a plan that holds 1');
    $this->codec()->decode($payload);
  }

  /**
   * Payloads that cannot be run, each with what should be said about it.
   *
   * @return array<string, array{mixed, string}>
   *   The payload and part of the message.
   */
  public static function unusablePayloads(): array {
    return [
      'nothing' => [NULL, 'is null'],
      'a number' => [42, 'is int'],
      'an array' => [['plan' => 'here'], 'is array'],
      'empty text' => ['', 'is string'],
      'text that is not a payload' => ['not serialized at all', 'damaged'],
      'a payload cut in half' => ['O:38:"Drupal\\oda_import\\Queue\\ImportTask":6:{s:6:"taskId"', 'damaged'],
      'something else entirely' => ['i:7;', 'holds int'],
      'another kind of object' => ['O:11:"ArrayObject":0:{}', 'may not hold'],
    ];
  }

  /**
   * Tests that a payload which cannot be run is refused with a reason.
   *
   * None of these is ever read as "a plan with nothing in it": an item that
   * cannot be understood and an import with no work are different answers.
   */
  #[DataProvider('unusablePayloads')]
  public function testUnusablePayloadIsRefused(mixed $payload, string $expected): void {
    $this->expectException(InvalidTaskException::class);
    $this->expectExceptionMessageMatches('/' . preg_quote($expected, '/') . '/');
    $this->codec()->decode($payload);
  }

  /**
   * Tests that a tampered payload cannot smuggle another class into a task.
   *
   * The plan inside the item is replaced with a class the codec does not
   * allow. It must not come back as that class, and the item must be refused.
   */
  public function testTamperedPayloadIsRefused(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $payload = $this->codec()->encode($this->taskFor($plan));
    $tampered = str_replace(
      sprintf('O:%d:"%s"', strlen(ImportPlan::class), ImportPlan::class),
      sprintf('O:%d:"%s"', strlen('ArrayObject'), 'ArrayObject'),
      $payload,
    );
    $this->assertNotSame($payload, $tampered, 'The payload was changed.');

    try {
      $this->codec()->decode($tampered);
      $this->fail('A tampered item was accepted.');
    }
    catch (InvalidTaskException $e) {
      $this->assertNotSame('', $e->getMessage());
    }
  }

  /**
   * Tests that a plan which cannot be run is never queued.
   *
   * Queuing a preview would promise an import that cannot happen: a dry run
   * created none of the entities its rows need.
   */
  public function testPlanThatCannotBeRunIsNeverQueued(): void {
    $queue = $this->importQueue();
    $ready = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $unusable = [
      'a preview' => new ImportPlan('stub', $ready->scope, PlanStatus::Ready, TRUE, $ready->areas, $ready->indicators, $ready->requests, $ready->expected, $ready->metadata),
      'a blocked plan' => new ImportPlan('stub', $ready->scope, PlanStatus::Blocked, FALSE, $ready->areas, $ready->indicators, [], $ready->expected, $ready->metadata),
      'a plan with no request' => new ImportPlan('stub', $ready->scope, PlanStatus::Ready, FALSE, $ready->areas, $ready->indicators, [], $ready->expected, $ready->metadata),
    ];

    foreach ($unusable as $what => $plan) {
      try {
        $queue->enqueue($plan);
        $this->fail("$what was queued.");
      }
      catch (\InvalidArgumentException $e) {
        $this->assertStringContainsString('cannot be run', $e->getMessage());
      }
    }
    $this->assertSame(0, $queue->count(), 'Nothing was queued.');
  }

  /**
   * Tests that a task is due at once, and a later attempt is not.
   */
  public function testLaterAttemptIsNotDueAtOnce(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $now = $this->container->get('datetime.time')->getCurrentTime();
    $queue = $this->importQueue();

    $this->assertSame(0, $queue->waitFor($this->taskFor($plan)));
    $this->assertSame(0, $queue->waitFor($this->taskFor($plan, 0, 2, $now - 5)), 'A wait that has passed is over.');
    $this->assertSame(120, $queue->waitFor($this->taskFor($plan, 0, 2, $now + 120)));
  }

  /**
   * Tests that a later attempt keeps the plan and the request it belongs to.
   */
  public function testLaterAttemptKeepsThePlanAndTheRequest(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $first = $this->taskFor($plan, 1);

    $second = $first->nextAttempt(2, 1797600000);

    $this->assertSame($first->taskId, $second->taskId, 'The attempts of one request are one unit of work.');
    $this->assertSame(1, $second->requestIndex);
    $this->assertSame(2, $second->attempt);
    $this->assertSame(1797600000, $second->notBefore);
    $this->assertEquals($first->plan, $second->plan);
    $this->assertEquals($first->request(), $second->request());
  }

  /**
   * Tests that the queue the worker reads is the queue the plan goes into.
   */
  public function testTheWorkerAndTheQueueAgreeOnTheName(): void {
    $definition = $this->container->get('plugin.manager.queue_worker')->getDefinition(ImportQueue::QUEUE_NAME);
    $this->assertSame(ImportQueue::QUEUE_NAME, $definition['id']);
    $this->assertSame(300, $definition['cron']['time'], 'Long enough for a slow source with several pages.');
  }

  /**
   * Tests that what a task says about itself names no site and no person.
   */
  public function testScopeSaysWhatIsAskedForAndNothingElse(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND'], ['SP.POP.TOTL']);

    $scope = $this->taskFor($plan)->scope();

    $this->assertStringContainsString('SP.POP.TOTL', $scope);
    $this->assertStringContainsString('BRA', $scope);
    $this->assertStringContainsString('2022', $scope);
    $this->assertStringNotContainsString('http', $scope);
  }

  /**
   * Tests what a task says when its plan has no such request.
   */
  public function testScopeOfTaskWithNoRequestSaysSo(): void {
    $plan = new ImportPlan(
      'stub',
      DataRequest::observations(['SP.POP.TOTL'], ['BRA']),
      PlanStatus::Blocked,
      FALSE,
      [],
      [],
      [],
      new ObservationScope(0, 0, FALSE, NULL, NULL, NULL, 0, NULL),
      new MetadataDescription('stub'),
    );

    $this->assertStringContainsString('which the plan does not have', $this->taskFor($plan, 3)->scope());
  }

}
