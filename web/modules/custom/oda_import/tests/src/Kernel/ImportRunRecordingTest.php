<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\oda_import\Entity\ImportRun;
use Drupal\oda_import\ImportRunStorage;
use Drupal\oda_import\Run\RequestStatus;
use Drupal\oda_import\Run\RunStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests how each request of a run is recorded, and how the run is closed.
 *
 * Several workers finish requests of one run at once, in different processes,
 * and a worker can die between finishing a request and the queue deleting its
 * item, after which the item is handed out again. The numbers must come out
 * right through all of that, so these tests are less about what one call does
 * than about what happens when two of them meet.
 *
 * Each call to the storage is a single statement, so whatever the processes do,
 * the database sees them in some order. The interleaving tests below run every
 * order two workers can have, and run them on two separate database sessions,
 * not one. A last test starts real processes and lets them race.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class ImportRunRecordingTest extends KernelTestBase {

  use ImportTestTrait;

  /**
   * The time everything here happens at, so that results can be compared.
   */
  private const NOW = 1797600000;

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
   * Opens a run for a plan with the given number of requests.
   *
   * @param int $requests
   *   How many requests the plan holds.
   */
  private function runOf(int $requests): ImportRun {
    $indicators = [];
    for ($i = 0; $i < $requests; $i++) {
      $indicators[] = sprintf('IND.%02d', $i);
    }
    $plan = $this->planFor('stub', ['BRA'], $indicators);

    return $this->importQueue()->enqueue($plan);
  }

  /**
   * Returns a storage that works on its own, separate database session.
   *
   * It is the real storage on another connection, which is what a second
   * process would have. Two sessions share nothing but the database, so what
   * holds between them is what the database itself guarantees.
   *
   * @param string $name
   *   A name for the connection.
   */
  private function storageOnOwnSession(string $name): ImportRunStorage {
    $info = Database::getConnectionInfo('default');
    Database::addConnectionInfo($name, 'default', $info['default']);
    $connection = Database::getConnection('default', $name);
    $this->assertNotSame($this->database(), $connection, 'A session of its own.');

    return $this->storageOn($connection);
  }

  /**
   * Returns the real storage, working on the given connection.
   *
   * @param \Drupal\Core\Database\Connection $connection
   *   The connection it should use.
   */
  private function storageOn(Connection $connection): ImportRunStorage {
    $clone = clone $this->importQueue()->runStorage();
    \Closure::bind(function () use ($connection): void {
      $this->database = $connection;
    }, $clone, ImportRunStorage::class)();

    return $clone;
  }

  /**
   * Returns the run row as it stands in the database.
   *
   * @return array<string, mixed>
   *   The columns of the row.
   */
  private function rowOf(int $id): array {
    return (array) $this->database()->select('oda_import_run', 'r')->fields('r')->condition('id', $id)->execute()?->fetchAssoc();
  }

  /**
   * Tests that a request is recorded, with everything that was said about it.
   */
  public function testRecordsOneRequest(): void {
    $run = $this->runOf(2);
    $storage = $this->importQueue()->runStorage();

    $recorded = $storage->recordRequest((int) $run->id(), 1, RequestStatus::Partial, 2, 40, 3, 'Three rows had no area.', self::NOW);

    $this->assertTrue($recorded);
    $this->assertSame([
      1 => [
        'status' => 'partial',
        'attempts' => 2,
        'finished' => self::NOW,
        'rows_written' => 40,
        'rows_unresolved' => 3,
        'last_error' => 'Three rows had no area.',
      ],
    ], $storage->requestRecords((int) $run->id()));
  }

  /**
   * Tests that a second record of the same request is refused.
   *
   * This is the queue item that came back after a crash. It must not count
   * again, and it must not overwrite what the first attempt recorded either.
   */
  public function testSecondRecordOfTheSameRequestIsRefused(): void {
    $run = $this->runOf(2);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();
    $this->assertTrue($storage->recordRequest($id, 0, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW));

    $again = $storage->recordRequest($id, 0, RequestStatus::Failed, 3, 0, 0, 'It came back and failed.', self::NOW + 99);

    $this->assertFalse($again);
    $records = $storage->requestRecords($id);
    $this->assertCount(1, $records, 'Still one row for the request.');
    $this->assertSame('imported', $records[0]['status'], 'The first record stands.');
    $this->assertSame(5, $records[0]['rows_written']);
    $this->assertSame(1, $records[0]['attempts']);
    $this->assertNull($records[0]['last_error']);
  }

  /**
   * Tests that different requests of a run are each recorded.
   */
  public function testDifferentRequestsAreRecordedSeparately(): void {
    $run = $this->runOf(3);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();

    foreach ([0, 1, 2] as $index) {
      $this->assertTrue($storage->recordRequest($id, $index, RequestStatus::Imported, 1, 10 * ($index + 1), 0, NULL, self::NOW));
    }

    $this->assertSame([0, 1, 2], array_keys($storage->requestRecords($id)));
  }

  /**
   * Tests that nothing is recorded against a run that has closed.
   *
   * The request is one the run counted on and that never reported: the run was
   * closed as abandoned while it was still outstanding. It is the run's own
   * request number, so nothing but the run being closed can refuse it.
   */
  public function testNothingIsRecordedAfterRunClosed(): void {
    $run = $this->runOf(2);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW);
    $closed = $storage->closeAbandoned(self::NOW + 1000, self::NOW + 1000);
    $this->assertSame([$id => 'abandoned'], $closed, 'Request 1 never came back, so the run was closed without it.');
    $before = $this->rowOf($id);

    $late = $storage->recordRequest($id, 1, RequestStatus::Imported, 1, 99, 0, NULL, self::NOW + 2000);

    $this->assertFalse($late);
    $this->assertCount(1, $storage->requestRecords($id), 'Nothing was written for it.');
    $this->assertSame($before, $this->rowOf($id), 'And the run did not move: not its status, its time or its counters.');
  }

  /**
   * Tests that a request of a run that closed normally cannot be added to it.
   */
  public function testRequestOfFinishedRunIsNotRecordedAgain(): void {
    $run = $this->runOf(2);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW);
    $storage->recordRequest($id, 1, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW);
    $this->assertSame(RunStatus::Completed, $storage->closeIfFinished($id, self::NOW));
    $before = $this->rowOf($id);

    $this->assertFalse($storage->recordRequest($id, 0, RequestStatus::Failed, 9, 0, 0, 'Late.', self::NOW + 500));

    $this->assertSame($before, $this->rowOf($id));
    $this->assertSame('imported', $storage->requestRecords($id)[0]['status']);
  }

  /**
   * Tests that a failure which is not a duplicate is not mistaken for one.
   *
   * A refused second record is answered with FALSE because the request is on
   * record. Anything else that goes wrong must reach the caller, or a request
   * could be lost without anyone being told. The failure here is a column that
   * is gone, which no constraint has anything to do with.
   *
   * The assertion is made outside the try on purpose: a failed assertion is an
   * exception too, and inside the try it would be caught by the very code that
   * is being tested for catching too much.
   */
  public function testFailureThatIsNotDuplicateIsNotSwallowed(): void {
    $run = $this->runOf(1);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();
    $this->database()->schema()->dropField('oda_import_run_request', 'last_error');
    $this->expectException(\Exception::class);

    try {
      $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 1, 0, NULL, self::NOW);
    }
    finally {
      // Runs whether or not the failure came: nothing may have been recorded.
      $this->assertSame(0, (int) $this->database()->query('SELECT COUNT(*) FROM {oda_import_run_request}')->fetchField(), 'Nothing was recorded.');
    }
  }

  /**
   * Tests that a request the run did not count on cannot finish it early.
   */
  public function testRequestNumberBeyondTheRunIsRefused(): void {
    $run = $this->runOf(2);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();

    $this->assertFalse($storage->recordRequest($id, 2, RequestStatus::Imported, 1, 1, 0, NULL, self::NOW), 'A run of two has requests 0 and 1.');
    $this->assertFalse($storage->recordRequest($id, 99, RequestStatus::Imported, 1, 1, 0, NULL, self::NOW));

    $this->assertSame([], $storage->requestRecords($id));
    $this->assertSame(0, $storage->progress($id)?->recorded, 'A damaged item cannot make a run look finished.');
  }

  /**
   * Tests that nothing is recorded against a run that does not exist.
   */
  public function testNothingIsRecordedAgainstMissingRun(): void {
    $storage = $this->importQueue()->runStorage();

    $this->assertFalse($storage->recordRequest(9999, 0, RequestStatus::Imported, 1, 1, 0, NULL, self::NOW));
    $this->assertSame(0, (int) $this->database()->query('SELECT COUNT(*) FROM {oda_import_run_request}')->fetchField());
    $this->assertNull($storage->closeIfFinished(9999, self::NOW), 'And closing it is not an error.');
    $this->assertNull($storage->progress(9999));
  }

  /**
   * Tests that a recorded request shows the run is alive.
   */
  public function testRecordedRequestMovesTheLastProgressTime(): void {
    $run = $this->runOf(2);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();

    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 1, 0, NULL, self::NOW + 77);

    $this->assertSame(self::NOW + 77, (int) $this->rowOf($id)['changed']);
    $this->assertNull($this->rowOf($id)['finished'], 'It is still open.');
  }

  /**
   * Tests that an error longer than the column is cut, not refused.
   */
  public function testLongErrorIsCutToTheColumn(): void {
    $run = $this->runOf(1);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();

    $this->assertTrue($storage->recordRequest($id, 0, RequestStatus::Failed, 1, 0, 0, str_repeat('é', 400), self::NOW));

    $this->assertSame(255, mb_strlen((string) $storage->requestRecords($id)[0]['last_error']));
  }

  /**
   * Tests that a run is not closed while a request is outstanding.
   */
  public function testRunStaysOpenUntilEveryRequestReports(): void {
    $run = $this->runOf(2);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW);

    $this->assertNull($storage->closeIfFinished($id, self::NOW));

    $row = $this->rowOf($id);
    $this->assertSame('running', $row['status']);
    $this->assertNull($row['finished']);
    $this->assertNotNull($row['open_key'], 'The work is still held.');
    $this->assertSame(0, (int) $row['rows_written'], 'The counters stay zero while it is open.');
  }

  /**
   * What became of each request, and the status the run is closed with.
   *
   * @return array<string, array{list<array{string, int, int}>, string}>
   *   For each request its status, rows written and rows unplaced, then the
   *   status of the run.
   */
  public static function closings(): array {
    return [
      'everything imported' => [[['imported', 5, 0], ['imported', 7, 0]], 'completed'],
      'one request had nothing' => [[['imported', 5, 0], ['empty', 0, 0]], 'completed'],
      'a request failed' => [[['imported', 5, 0], ['failed', 0, 0]], 'partial'],
      'a request stored only some rows' => [[['imported', 5, 0], ['partial', 3, 2]], 'partial'],
      'all failed' => [[['failed', 0, 0], ['failed', 0, 0]], 'failed'],
      'one request, imported' => [[['imported', 5, 0]], 'completed'],
      'one request, failed' => [[['failed', 0, 0]], 'failed'],
    ];
  }

  /**
   * Tests that a run is closed with the status its records give.
   *
   * @param list<array{string, int, int}> $requests
   *   What became of each request.
   * @param string $expected
   *   The status the run should be closed with.
   */
  #[DataProvider('closings')]
  public function testRunIsClosedWithTheStatusItsRecordsGive(array $requests, string $expected): void {
    $run = $this->runOf(count($requests));
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();
    $closed = NULL;

    foreach ($requests as $index => [$status, $written, $unresolved]) {
      $storage->recordRequest($id, $index, RequestStatus::from($status), 1, $written, $unresolved, $status === 'failed' ? 'It failed.' : NULL, self::NOW + $index);
      $closed = $storage->closeIfFinished($id, self::NOW + 100);
    }

    $this->assertSame(RunStatus::from($expected), $closed, 'The last request to report is the one that closes it.');
    $row = $this->rowOf($id);
    $this->assertSame($expected, $row['status']);
    $this->assertSame(self::NOW + 100, (int) $row['finished']);
    $this->assertSame(self::NOW + 100, (int) $row['changed']);
    $this->assertNull($row['open_key'], 'The work is free to be imported again.');
    $this->assertSame(array_sum(array_column($requests, 1)), (int) $row['rows_written']);
    $this->assertSame(array_sum(array_column($requests, 2)), (int) $row['rows_unresolved']);
    $failed = count(array_filter($requests, static fn (array $r): bool => $r[0] === 'failed'));
    $this->assertSame($failed, (int) $row['requests_failed']);
    $this->assertSame(count($requests) - $failed, (int) $row['requests_done']);
  }

  /**
   * Tests that a run that is closed stays exactly as it was closed.
   */
  public function testClosedRunIsNotClosedAgain(): void {
    $run = $this->runOf(1);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW);
    $this->assertSame(RunStatus::Completed, $storage->closeIfFinished($id, self::NOW + 1));
    $before = $this->rowOf($id);

    $this->assertNull($storage->closeIfFinished($id, self::NOW + 9999), 'Already closed: nothing to do.');

    $this->assertSame($before, $this->rowOf($id), 'Not the time, not the status, not a counter.');
  }

  /**
   * Tests that the counters come from the records, not from the calls.
   *
   * The same request is reported twice with different numbers. The counters
   * must show the first, which is what is on record, and only once.
   */
  public function testCountersCountEachRequestOnce(): void {
    $run = $this->runOf(2);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();

    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 10, 0, NULL, self::NOW);
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 10, 0, NULL, self::NOW);
    $storage->recordRequest($id, 0, RequestStatus::Imported, 2, 777, 5, NULL, self::NOW);
    $storage->recordRequest($id, 1, RequestStatus::Imported, 1, 20, 0, NULL, self::NOW);
    $storage->recordRequest($id, 1, RequestStatus::Failed, 1, 0, 0, 'Late.', self::NOW);
    $storage->closeIfFinished($id, self::NOW);

    $row = $this->rowOf($id);
    $this->assertSame(30, (int) $row['rows_written'], 'Ten and twenty, however often they were reported.');
    $this->assertSame(0, (int) $row['rows_unresolved']);
    $this->assertSame(2, (int) $row['requests_done']);
    $this->assertSame(0, (int) $row['requests_failed']);
    $this->assertSame('completed', $row['status']);
  }

  /**
   * Tests that a run that lost its count cannot close with too many requests.
   *
   * The total is written once. Whatever is reported afterwards, the number of
   * records can never pass it, because the key allows one record per request
   * and the request number is bounded by the total.
   */
  public function testRecordsCanNeverPassTheTotal(): void {
    $run = $this->runOf(2);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();

    foreach ([0, 1, 0, 1, 2, 3, 0] as $index) {
      $storage->recordRequest($id, $index, RequestStatus::Imported, 1, 1, 0, NULL, self::NOW);
    }

    $progress = $storage->progress($id);
    $this->assertNotNull($progress);
    $this->assertSame(2, $progress->recorded);
    $this->assertSame(2, $progress->total);
    $this->assertSame(0, $progress->outstanding());
  }

  /**
   * Tests that the run keeps the most recent failure to explain itself.
   */
  public function testRunKeepsTheMostRecentFailure(): void {
    $run = $this->runOf(3);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();

    $storage->recordRequest($id, 0, RequestStatus::Failed, 1, 0, 0, 'The first to fail.', self::NOW + 1);
    $storage->recordRequest($id, 1, RequestStatus::Failed, 1, 0, 0, 'The last to fail.', self::NOW + 5);
    $storage->recordRequest($id, 2, RequestStatus::Imported, 1, 4, 0, NULL, self::NOW + 9);
    $storage->closeIfFinished($id, self::NOW + 10);

    $this->assertSame('The last to fail.', $this->rowOf($id)['last_error']);
  }

  /**
   * Tests that a run with no failure has no error.
   */
  public function testRunWithNoFailureHasNoError(): void {
    $run = $this->runOf(1);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 4, 0, NULL, self::NOW);

    $storage->closeIfFinished($id, self::NOW);

    $this->assertNull($this->rowOf($id)['last_error']);
  }

  /**
   * Tests how far an open run has got, counted from the records.
   */
  public function testProgressOfAnOpenRun(): void {
    $run = $this->runOf(3);
    $storage = $this->importQueue()->runStorage();
    $id = (int) $run->id();
    $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 10, 0, NULL, self::NOW);
    $storage->recordRequest($id, 1, RequestStatus::Failed, 1, 0, 0, 'Failed.', self::NOW);

    $progress = $storage->progress($id);

    $this->assertNotNull($progress);
    $this->assertSame(3, $progress->total);
    $this->assertSame(2, $progress->recorded);
    $this->assertSame(1, $progress->failed);
    $this->assertSame(1, $progress->succeeded());
    $this->assertSame(1, $progress->outstanding());
    $this->assertSame(10, $progress->written);
    $this->assertFalse($progress->isFinished());
  }

  /**
   * The ways two workers' two steps can follow each other.
   *
   * Each worker records a request and then tries to close the run. Whatever the
   * two do, the database sees the four statements in some order that keeps each
   * worker's own two in sequence, and these are all six of them.
   *
   * @return array<string, array{list<string>}>
   *   The order: "rA" is A recording, "cA" is A trying to close, and so on.
   */
  public static function orders(): array {
    return [
      'A all the way, then B' => [['rA', 'cA', 'rB', 'cB']],
      'both record, then A closes first' => [['rA', 'rB', 'cA', 'cB']],
      'both record, then B closes first' => [['rA', 'rB', 'cB', 'cA']],
      'B records first, A closes first' => [['rB', 'rA', 'cA', 'cB']],
      'B records first, B closes first' => [['rB', 'rA', 'cB', 'cA']],
      'B all the way, then A' => [['rB', 'cB', 'rA', 'cA']],
    ];
  }

  /**
   * Tests two workers on the SAME request, in every order, on two sessions.
   *
   * This is the duplicate: a queue item handed out twice, or a retry queued by
   * a worker that then died. Both finish the request, with different numbers so
   * that counting it twice cannot hide, and both then try to close the run.
   *
   * @param list<string> $order
   *   The order of the four steps.
   */
  #[DataProvider('orders')]
  public function testTwoWorkersOnTheSameRequestCountItOnce(array $order): void {
    $run = $this->runOf(1);
    $id = (int) $run->id();
    $workers = [
      'A' => [$this->importQueue()->runStorage(), 10],
      'B' => [$this->storageOnOwnSession('worker_b'), 7],
    ];
    $recorded = [];
    $closers = [];

    foreach ($order as $step) {
      [$storage, $written] = $workers[$step[1]];
      if ($step[0] === 'r') {
        $recorded[$step[1]] = $storage->recordRequest($id, 0, RequestStatus::Imported, 1, $written, 0, NULL, self::NOW);
      }
      elseif ($storage->closeIfFinished($id, self::NOW + 5) !== NULL) {
        $closers[] = $step[1];
      }
    }

    $first = $order[0][1];
    $this->assertCount(1, array_filter($recorded), 'Exactly one of them recorded the request.');
    $this->assertTrue($recorded[$first], 'The first to ask is the one that did.');
    $this->assertCount(1, $closers, 'Exactly one of them closed the run.');
    $this->assertSame(1, (int) $this->database()->query('SELECT COUNT(*) FROM {oda_import_run_request}')->fetchField());
    $row = $this->rowOf($id);
    $this->assertSame('completed', $row['status']);
    $this->assertSame($workers[$first][1], (int) $row['rows_written'], 'The first record stands, and the other was not added to it.');
    $this->assertSame(1, (int) $row['requests_done'], 'The request counts once.');
    $this->assertNull($row['open_key']);
  }

  /**
   * Tests two workers on DIFFERENT requests, in every order, on two sessions.
   *
   * The last one to report closes the run, whoever it is, and nobody closes it
   * before. One request is imported and one fails, so the run is partial.
   *
   * @param list<string> $order
   *   The order of the four steps.
   */
  #[DataProvider('orders')]
  public function testTwoWorkersOnDifferentRequestsCloseTheRunOnce(array $order): void {
    $run = $this->runOf(2);
    $id = (int) $run->id();
    $workers = [
      'A' => [$this->importQueue()->runStorage(), 0, RequestStatus::Imported, 10],
      'B' => [$this->storageOnOwnSession('worker_b'), 1, RequestStatus::Failed, 0],
    ];
    $closers = [];
    $closedBeforeBothRecorded = FALSE;
    $recordedCount = 0;

    foreach ($order as $step) {
      [$storage, $index, $status, $written] = $workers[$step[1]];
      if ($step[0] === 'r') {
        $this->assertTrue($storage->recordRequest($id, $index, $status, 1, $written, 0, $status === RequestStatus::Failed ? 'It failed.' : NULL, self::NOW));
        $recordedCount++;
      }
      else {
        $closed = $storage->closeIfFinished($id, self::NOW + 5);
        if ($closed !== NULL) {
          $closers[] = $step[1];
          $closedBeforeBothRecorded = $closedBeforeBothRecorded || $recordedCount < 2;
        }
      }
    }

    $this->assertFalse($closedBeforeBothRecorded, 'Nobody closed the run while a request was outstanding.');
    $this->assertCount(1, $closers, 'Exactly one worker closed the run.');
    $row = $this->rowOf($id);
    $this->assertSame('partial', $row['status']);
    $this->assertSame(10, (int) $row['rows_written']);
    $this->assertSame(1, (int) $row['requests_failed']);
    $this->assertSame(1, (int) $row['requests_done']);
  }

  /**
   * Tests that the same close, attempted from two sessions, closes once.
   *
   * The two sessions both see a finished run, and both try to close it.
   */
  public function testTwoSessionsClosingTheSameRunCloseItOnce(): void {
    $run = $this->runOf(1);
    $id = (int) $run->id();
    $a = $this->importQueue()->runStorage();
    $b = $this->storageOnOwnSession('worker_b');
    $a->recordRequest($id, 0, RequestStatus::Imported, 1, 5, 0, NULL, self::NOW);

    $results = [$a->closeIfFinished($id, self::NOW + 1), $b->closeIfFinished($id, self::NOW + 2)];

    $this->assertSame([RunStatus::Completed, NULL], $results);
    $this->assertSame(self::NOW + 1, (int) $this->rowOf($id)['finished'], 'The time is the first closer\'s.');
  }

  /**
   * Tests real processes racing for the same run.
   *
   * Several processes each try to record every request of a run, and to close
   * it, as fast as they can. That is the worst case of duplicate workers: not
   * one process handing out an item twice, but many of them working the same
   * items at once. Each request must be recorded by exactly one of them, and
   * the run closed by exactly one.
   *
   * A child must not touch the connection it inherited, or closing it would
   * close the parent's too. Each opens its own, and ends by killing itself, so
   * that no destructor runs on a connection it does not own.
   */
  public function testRealProcessesRacingForTheSameRun(): void {
    if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
      $this->markTestSkipped('Real processes need the pcntl and posix extensions.');
    }
    $requests = 40;
    $processes = 5;
    $run = $this->runOf($requests);
    $id = (int) $run->id();
    $dir = sys_get_temp_dir() . '/oda-race-' . getmypid();
    mkdir($dir);

    $children = [];
    for ($n = 1; $n <= $processes; $n++) {
      $pid = pcntl_fork();
      $this->assertNotSame(-1, $pid, 'A process could be started.');
      if ($pid === 0) {
        $result = ['recorded' => 0, 'closed' => 0, 'error' => NULL];
        try {
          $storage = $this->storageOnOwnSession('racer_' . $n);
          // Start in a different place in each process, so that they meet.
          $indexes = range(0, $requests - 1);
          $offset = (int) (($n - 1) * $requests / $processes);
          $indexes = [...array_slice($indexes, $offset), ...array_slice($indexes, 0, $offset)];
          foreach ($indexes as $index) {
            if ($storage->recordRequest($id, $index, RequestStatus::Imported, 1, 3, 0, NULL, self::NOW + $n)) {
              $result['recorded']++;
            }
            if ($storage->closeIfFinished($id, self::NOW + 100 + $n) !== NULL) {
              $result['closed']++;
            }
          }
        }
        catch (\Throwable $e) {
          $result['error'] = $e->getMessage();
        }
        file_put_contents($dir . '/' . $n . '.json', json_encode($result));
        // No destructors: the connection that was inherited is the parent's.
        posix_kill(posix_getpid(), SIGKILL);
        exit(1);
      }
      $children[$n] = $pid;
    }

    foreach ($children as $pid) {
      pcntl_waitpid($pid, $status);
    }

    $recorded = $closed = 0;
    foreach (array_keys($children) as $n) {
      $result = json_decode((string) file_get_contents($dir . '/' . $n . '.json'), TRUE, 512, JSON_THROW_ON_ERROR);
      $this->assertNull($result['error'], "Process $n finished without an error.");
      $recorded += $result['recorded'];
      $closed += $result['closed'];
      unlink($dir . '/' . $n . '.json');
    }
    rmdir($dir);

    $this->assertSame($requests, $recorded, 'Every request was recorded by exactly one process, though each tried them all.');
    $this->assertSame(1, $closed, 'The run was closed by exactly one process.');
    $row = $this->rowOf($id);
    $this->assertSame('completed', $row['status']);
    $this->assertSame($requests, (int) $this->database()->query('SELECT COUNT(*) FROM {oda_import_run_request} WHERE run_id = :id', [':id' => $id])->fetchField());
    $this->assertSame($requests * 3, (int) $row['rows_written'], 'Each request counted once: 40 requests of 3 rows.');
    $this->assertSame($requests, (int) $row['requests_done']);
    $this->assertNull($row['open_key']);
  }

}
