<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\Tests\oda_import\Support\RecordingLogger;
use Drupal\oda_import\Entity\ImportRun;
use Drupal\oda_import\Run\DuplicateRunException;
use Drupal\oda_import\Run\RequestStatus;
use Drupal\oda_import\Run\RunSweeper;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests how runs that were left behind are found and closed.
 *
 * Counting each request once makes a crash harmless to the numbers, but it
 * does not make a run finish when something never comes back. A run that sits
 * open for ever would also keep its own work from being imported again, so
 * these are the ways it is let go, and the ways it is not.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class ImportRunSweepTest extends KernelTestBase {

  use ImportTestTrait;

  /**
   * The time everything here is measured from.
   */
  private const NOW = 1797600000;

  /**
   * A day, which is how long the sweeper lets a run sit still.
   */
  private const DAY = 86400;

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
   * Opens a run and says it last moved at the given time.
   *
   * @param int $requests
   *   How many requests it has.
   * @param int $lastProgress
   *   When it last moved.
   * @param string $provider
   *   The provider, so that two runs do not hold the same work.
   */
  private function runThatLastMoved(int $requests, int $lastProgress, string $provider = 'stub'): ImportRun {
    $indicators = [];
    for ($i = 0; $i < $requests; $i++) {
      $indicators[] = sprintf('IND.%02d', $i);
    }
    $plan = $this->planFor($provider, ['BRA'], $indicators, store: FALSE);
    $run = $this->importQueue()->runStorage()->open($plan, 'A run made for a test', $lastProgress);
    $this->assertSame($lastProgress, (int) $this->freshRun((int) $run->id())->get('changed')->value);

    return $run;
  }

  /**
   * Makes a sweeper that thinks it is the given time.
   *
   * @param int $now
   *   The time it thinks it is.
   * @param \Drupal\Tests\oda_import\Support\RecordingLogger|null $logger
   *   Where it writes, or NULL to write nowhere.
   * @param int $idle
   *   How long it lets a run sit still.
   */
  private function sweeperAt(int $now, ?RecordingLogger $logger = NULL, int $idle = self::DAY): RunSweeper {
    $time = $this->createStub(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn($now);

    return new RunSweeper($this->container->get('entity_type.manager'), $time, $logger ?? new RecordingLogger(), $idle);
  }

  /**
   * Returns a row of the run table as it stands.
   *
   * @return array<string, mixed>
   *   The columns.
   */
  private function rowOf(int $id): array {
    return (array) $this->database()->select('oda_import_run', 'r')->fields('r')->condition('id', $id)->execute()?->fetchAssoc();
  }

  /**
   * Tests that a run that sat still too long is closed as abandoned.
   */
  public function testRunThatSatStillTooLongIsAbandoned(): void {
    $run = $this->runThatLastMoved(2, self::NOW - 2 * self::DAY);
    $id = (int) $run->id();
    $this->importQueue()->runStorage()->recordRequest($id, 0, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW - 2 * self::DAY);
    $this->database()->update('oda_import_run')->fields(['changed' => self::NOW - 2 * self::DAY])->condition('id', $id)->execute();

    $closed = $this->sweeperAt(self::NOW)->sweep();

    $this->assertSame([$id => 'abandoned'], $closed);
    $row = $this->rowOf($id);
    $this->assertSame('abandoned', $row['status']);
    $this->assertSame(self::NOW, (int) $row['finished']);
    $this->assertNull($row['open_key'], 'The work is free to be imported again.');
    $this->assertSame(5, (int) $row['rows_written'], 'What was imported before is kept, and counted.');
    $this->assertSame(1, (int) $row['requests_done']);
    $this->assertCount(1, $this->importQueue()->runStorage()->requestRecords($id), 'And so is the record of the request that did report.');
  }

  /**
   * Tests that a run that is merely slow is left alone.
   */
  public function testRecentRunIsLeftAlone(): void {
    $run = $this->runThatLastMoved(2, self::NOW - self::DAY + 60);
    $before = $this->rowOf((int) $run->id());

    $closed = $this->sweeperAt(self::NOW)->sweep();

    $this->assertSame([], $closed);
    $this->assertSame($before, $this->rowOf((int) $run->id()));
  }

  /**
   * Tests the edge: exactly as long as the limit is not yet too long.
   */
  public function testRunExactlyAtTheLimitIsLeftAlone(): void {
    $run = $this->runThatLastMoved(2, self::NOW - self::DAY);

    $this->assertSame([], $this->sweeperAt(self::NOW)->sweep(), 'Sitting still for exactly a day is not more than a day.');
    $this->assertSame([(int) $run->id() => 'abandoned'], $this->sweeperAt(self::NOW + 1)->sweep(), 'A second more is.');
  }

  /**
   * Tests that a run that finished but was never closed is closed truthfully.
   *
   * The worker that recorded the last request died before it could close the
   * run, and its queue item was lost too. Nothing is abandoned here: the run
   * is finished, and it must say how it ended and not that it was left.
   */
  public function testFinishedRunThatWasNeverClosedGetsItsRealStatus(): void {
    $run = $this->runThatLastMoved(2, self::NOW - 2 * self::DAY);
    $id = (int) $run->id();
    $storage = $this->importQueue()->runStorage();
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW - 2 * self::DAY);
    $storage->recordRequest($id, 1, RequestStatus::Failed, 3, 0, 0, 'It ran out of attempts.', self::NOW - 2 * self::DAY);
    $this->database()->update('oda_import_run')->fields(['changed' => self::NOW - 2 * self::DAY])->condition('id', $id)->execute();

    $closed = $this->sweeperAt(self::NOW)->sweep();

    $this->assertSame([$id => 'partial'], $closed, 'Partial, because one failed. Not abandoned: it was finished.');
    $row = $this->rowOf($id);
    $this->assertSame('partial', $row['status']);
    $this->assertSame('It ran out of attempts.', $row['last_error']);
  }

  /**
   * Tests that a run in which every request failed is failed, not abandoned.
   */
  public function testFinishedRunWhereEverythingFailedIsFailed(): void {
    $run = $this->runThatLastMoved(1, self::NOW - 2 * self::DAY);
    $id = (int) $run->id();
    $this->importQueue()->runStorage()->recordRequest($id, 0, RequestStatus::Failed, 1, 0, 0, 'No.', self::NOW - 2 * self::DAY);
    $this->database()->update('oda_import_run')->fields(['changed' => self::NOW - 2 * self::DAY])->condition('id', $id)->execute();

    $this->assertSame([$id => 'failed'], $this->sweeperAt(self::NOW)->sweep());
  }

  /**
   * Tests that a closed run is never touched by a sweep.
   */
  public function testClosedRunIsNotTouched(): void {
    $run = $this->runThatLastMoved(1, self::NOW - 3 * self::DAY);
    $id = (int) $run->id();
    $storage = $this->importQueue()->runStorage();
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW - 3 * self::DAY);
    $storage->closeIfFinished($id, self::NOW - 3 * self::DAY);
    $before = $this->rowOf($id);

    $closed = $this->sweeperAt(self::NOW)->sweep();

    $this->assertSame([], $closed);
    $this->assertSame($before, $this->rowOf($id), 'Closed three days ago, and as it was.');
  }

  /**
   * Tests that a sweep does not close the same run twice.
   */
  public function testSweepingTwiceChangesNothingTheSecondTime(): void {
    $run = $this->runThatLastMoved(2, self::NOW - 2 * self::DAY);
    $sweeper = $this->sweeperAt(self::NOW);

    $first = $sweeper->sweep();
    $after = $this->rowOf((int) $run->id());
    $second = $sweeper->sweep();

    $this->assertCount(1, $first);
    $this->assertSame([], $second);
    $this->assertSame($after, $this->rowOf((int) $run->id()));
  }

  /**
   * Tests that only the runs that sat still are closed, among several.
   */
  public function testOnlyStaleRunsAmongSeveralAreClosed(): void {
    $stale = $this->runThatLastMoved(1, self::NOW - 5 * self::DAY, 'one');
    $fresh = $this->runThatLastMoved(1, self::NOW - 100, 'two');
    $alsoStale = $this->runThatLastMoved(1, self::NOW - 2 * self::DAY, 'three');

    $closed = $this->sweeperAt(self::NOW)->sweep();

    $this->assertEqualsCanonicalizing([(int) $stale->id() => 'abandoned', (int) $alsoStale->id() => 'abandoned'], $closed);
    $this->assertSame('running', $this->rowOf((int) $fresh->id())['status']);
  }

  /**
   * Tests that a retry waiting for its turn keeps its run from being swept.
   */
  public function testRunWhoseRequestIsWaitingToRetryIsNotAbandoned(): void {
    $run = $this->runThatLastMoved(1, self::NOW - 2 * self::DAY);
    $id = (int) $run->id();

    // A worker queues the next attempt, and says the run is alive.
    $this->importQueue()->runStorage()->touch($id, self::NOW - 60);

    $this->assertSame([], $this->sweeperAt(self::NOW)->sweep());
    $this->assertSame('running', $this->rowOf($id)['status']);
  }

  /**
   * Tests that touching a closed run does nothing.
   */
  public function testTouchingClosedRunDoesNothing(): void {
    $run = $this->runThatLastMoved(1, self::NOW - 100);
    $id = (int) $run->id();
    $storage = $this->importQueue()->runStorage();
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 1, 0, NULL, self::NOW - 90);
    $storage->closeIfFinished($id, self::NOW - 80);
    $before = $this->rowOf($id);

    $storage->touch($id, self::NOW);

    $this->assertSame($before, $this->rowOf($id));
  }

  /**
   * Tests that a request which reports after its run was swept changes nothing.
   *
   * The queue item was only slow. Its data is stored all the same, which is
   * right, and the run that was closed without it is not reopened or changed.
   */
  public function testRequestThatReportsAfterTheSweepChangesNothing(): void {
    $run = $this->runThatLastMoved(2, self::NOW - 2 * self::DAY);
    $id = (int) $run->id();
    $this->sweeperAt(self::NOW)->sweep();
    $before = $this->rowOf($id);

    $late = $this->importQueue()->runStorage()->recordRequest($id, 0, RequestStatus::Imported, 1, 50, 0, NULL, self::NOW + 10);

    $this->assertFalse($late);
    $this->assertSame($before, $this->rowOf($id), 'Closed as abandoned, and still that.');
    $this->assertSame([], $this->importQueue()->runStorage()->requestRecords($id));
  }

  /**
   * Tests that the sweep says what it closed.
   */
  public function testSweepWritesToTheLog(): void {
    $run = $this->runThatLastMoved(1, self::NOW - 2 * self::DAY);
    $logger = new RecordingLogger();

    $this->sweeperAt(self::NOW, $logger)->sweep();

    $this->assertCount(1, $logger->records);
    $this->assertSame('warning', $logger->records[0]['level']);
    $this->assertStringContainsString('Import run ' . $run->id() . ' was closed by the sweep as abandoned', $logger->records[0]['message']);
    $this->assertStringContainsString((string) self::DAY, $logger->records[0]['message']);
  }

  /**
   * Tests that a sweep with nothing to close says nothing.
   */
  public function testEmptySweepIsQuiet(): void {
    $logger = new RecordingLogger();

    $this->assertSame([], $this->sweeperAt(self::NOW, $logger)->sweep());
    $this->assertSame([], $logger->records);
  }

  /**
   * Tests that a limit shorter than a minute is refused.
   */
  public function testLimitShorterThanMinuteIsRefused(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->sweeperAt(self::NOW, NULL, 59);
  }

  /**
   * Tests that the sweeper the site is configured with waits a day.
   */
  public function testConfiguredSweeperWaitsOneDay(): void {
    $this->assertSame(86400, $this->container->get('oda_import.run_sweeper')->idleSeconds);
  }

  /**
   * Tests that queuing the same work again is allowed once its run was left.
   *
   * A crash left a run open. It would keep the work from ever being imported
   * again, so queuing it sweeps the runs that sat still too long, and tries
   * once more.
   */
  public function testQueuingWorkWhoseRunWasLeftBehindSweepsAndSucceeds(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $old = $this->importQueue()->enqueue($plan);
    $this->database()->update('oda_import_run')
      ->fields(['changed' => time() - 2 * self::DAY])
      ->condition('id', $old->id())
      ->execute();

    $new = $this->importQueue()->enqueue($plan);

    $this->assertNotSame($old->id(), $new->id(), 'A new run was opened.');
    $this->assertSame('abandoned', $this->rowOf((int) $old->id())['status'], 'The left run was closed.');
    $this->assertSame('running', $this->rowOf((int) $new->id())['status']);
    $this->assertSame(2, $this->importQueue()->count(), 'The first run\'s item is still waiting, and the new run queued its own.');
  }

  /**
   * Tests that work whose run is still busy is not queued again.
   *
   * The sweep must not make a busy run give way: the run is recent, so it is
   * not closed, and the second attempt is refused as it should be.
   */
  public function testQueuingWorkWhoseRunIsBusyIsRefused(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $busy = $this->importQueue()->enqueue($plan);

    try {
      $this->importQueue()->enqueue($plan);
      $this->fail('The same work was started while it was being imported.');
    }
    catch (DuplicateRunException) {
      $this->assertSame('running', $this->rowOf((int) $busy->id())['status'], 'The busy run was left alone.');
    }
    $this->assertSame(1, $this->importQueue()->count(), 'Nothing was queued by the refused attempt.');
  }

  /**
   * Tests that the work can be queued again once its run has closed.
   */
  public function testWorkCanBeQueuedAgainOnceItsRunClosed(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $first = $this->importQueue()->enqueue($plan);
    $storage = $this->importQueue()->runStorage();
    $storage->recordRequest((int) $first->id(), 0, RequestStatus::Imported, 1, 1, 0, NULL, self::NOW);
    $storage->closeIfFinished((int) $first->id(), self::NOW);

    $second = $this->importQueue()->enqueue($plan);

    $this->assertNotSame($first->id(), $second->id());
  }

}
