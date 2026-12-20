<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_import\Run\RequestStatus;
use Drupal\oda_import\Run\RunProgress;
use Drupal\oda_import\Run\RunStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how a run's status is worked out from what became of its requests.
 *
 * The status is never counted up as the run goes. It is read off the record of
 * each request, once all of them are in, and these are the rules it follows.
 */
#[Group('oda_import')]
class RunProgressTest extends UnitTestCase {

  /**
   * Builds the progress of a run from the status of each of its requests.
   *
   * @param list<string> $requests
   *   The status of each request that has reported back.
   * @param int $total
   *   How many requests the plan held. By default, as many as reported.
   * @param int $unresolved
   *   How many rows could not be placed, over all of them.
   */
  private static function progress(array $requests, ?int $total = NULL, int $unresolved = 0): RunProgress {
    $counts = array_count_values($requests);

    return new RunProgress(
      $total ?? count($requests),
      count($requests),
      $counts[RequestStatus::Failed->value] ?? 0,
      $counts[RequestStatus::Partial->value] ?? 0,
      10 * count($requests),
      $unresolved,
    );
  }

  /**
   * Each combination of what became of the requests, and the run's status.
   *
   * @return array<string, array{list<string>, string, int}>
   *   The requests, the status the run gets, and how many rows were unplaced.
   */
  public static function outcomes(): array {
    return [
      'everything imported' => [['imported', 'imported'], 'completed', 0],
      'the source had nothing for one' => [['imported', 'empty'], 'completed', 0],
      'the source had nothing for any' => [['empty', 'empty'], 'completed', 0],
      'one request, imported' => [['imported'], 'completed', 0],
      'one failed' => [['imported', 'failed'], 'partial', 0],
      'one failed, and one had nothing' => [['empty', 'failed'], 'partial', 0],
      'one stored only some of its rows' => [['imported', 'partial'], 'partial', 2],
      'the only request stored only some' => [['partial'], 'partial', 3],
      'rows were unplaced though no request is partial' => [['imported', 'imported'], 'partial', 1],
      'all failed' => [['failed', 'failed'], 'failed', 0],
      'the only request failed' => [['failed'], 'failed', 0],
    ];
  }

  /**
   * Tests that a finished run gets the status its requests deserve.
   *
   * @param list<string> $requests
   *   What became of each request.
   * @param string $expected
   *   The status the run should get.
   * @param int $unresolved
   *   How many rows could not be placed.
   */
  #[DataProvider('outcomes')]
  public function testFinishedRunGetsTheStatusItsRequestsDeserve(array $requests, string $expected, int $unresolved): void {
    $progress = self::progress($requests, NULL, $unresolved);

    $this->assertTrue($progress->isFinished());
    $this->assertSame(RunStatus::from($expected), $progress->outcome());
  }

  /**
   * Tests that a run is not finished until every request has reported back.
   */
  public function testRunIsNotFinishedUntilEveryRequestReports(): void {
    $progress = self::progress(['imported'], 3);

    $this->assertFalse($progress->isFinished());
    $this->assertSame(2, $progress->outstanding());
    $this->assertSame(1, $progress->succeeded());
  }

  /**
   * Tests that a run that has seen as many records as requests is finished.
   */
  public function testRunIsFinishedWhenTheLastRequestReports(): void {
    $progress = self::progress(['imported', 'failed', 'empty'], 3);

    $this->assertTrue($progress->isFinished());
    $this->assertSame(0, $progress->outstanding());
    $this->assertSame(2, $progress->succeeded(), 'A request the source had nothing for succeeded.');
  }

  /**
   * Tests that the figures never go negative, however they are fed.
   */
  public function testFiguresNeverGoNegative(): void {
    // More failures than records cannot happen, but the arithmetic must hold.
    $progress = new RunProgress(2, 1, 5, 0, 0, 0);

    $this->assertSame(0, $progress->succeeded());
    $this->assertSame(1, $progress->outstanding());
    $this->assertSame(RunStatus::Failed, $progress->outcome());
  }

  /**
   * Tests that the progress reads as plain data.
   */
  public function testReadsAsPlainData(): void {
    $data = self::progress(['imported', 'failed'], 3)->toArray();

    $this->assertSame([
      'total' => 3,
      'recorded' => 2,
      'succeeded' => 1,
      'failed' => 1,
      'partial' => 0,
      'outstanding' => 1,
      'written' => 20,
      'unresolved' => 0,
      'finished' => FALSE,
    ], $data);
  }

  /**
   * Tests which run statuses are closed.
   */
  public function testOnlyRunningIsOpen(): void {
    $this->assertFalse(RunStatus::Running->isClosed());
    foreach ([RunStatus::Completed, RunStatus::Partial, RunStatus::Failed, RunStatus::Abandoned] as $status) {
      $this->assertTrue($status->isClosed(), $status->value . ' is an end.');
    }
  }

  /**
   * Tests what each request status means.
   */
  public function testRequestStatusesSaySuccessAndWholeness(): void {
    $this->assertTrue(RequestStatus::Imported->succeeded());
    $this->assertTrue(RequestStatus::Partial->succeeded());
    $this->assertTrue(RequestStatus::Empty->succeeded());
    $this->assertFalse(RequestStatus::Failed->succeeded());

    $this->assertTrue(RequestStatus::Imported->isWhole());
    $this->assertTrue(RequestStatus::Empty->isWhole());
    $this->assertFalse(RequestStatus::Partial->isWhole(), 'Some of its rows were not placed.');
    $this->assertFalse(RequestStatus::Failed->isWhole());
  }

}
