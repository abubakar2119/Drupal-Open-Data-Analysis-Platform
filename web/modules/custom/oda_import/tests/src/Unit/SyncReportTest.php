<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;
use Drupal\oda_import\Sync\SyncReport;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what a synchronization report counts and says.
 */
#[Group('oda_import')]
class SyncReportTest extends UnitTestCase {

  /**
   * Makes an entry of a kind with a status.
   */
  private function entry(DataKind $kind, string $code, EntryStatus $status): MetadataEntry {
    return new MetadataEntry($kind, $code, $status, 'Message.', $code, NULL, NULL, [], $status->hasEntity() ? 1 : NULL);
  }

  /**
   * Tests the counts of a mixed report.
   */
  public function testCounts(): void {
    $report = new SyncReport('stub', FALSE, [
      $this->entry(DataKind::Areas, 'A1', EntryStatus::Created),
      $this->entry(DataKind::Areas, 'A2', EntryStatus::Created),
      $this->entry(DataKind::Areas, 'A3', EntryStatus::Reused),
      $this->entry(DataKind::Areas, 'A4', EntryStatus::Unknown),
    ], [
      $this->entry(DataKind::Indicators, 'I1', EntryStatus::Created),
      $this->entry(DataKind::Indicators, 'I2', EntryStatus::Ambiguous),
      $this->entry(DataKind::Indicators, 'I3', EntryStatus::CaseMismatch),
    ]);

    $this->assertSame(2, $report->count(DataKind::Areas, EntryStatus::Created));
    $this->assertSame(1, $report->count(DataKind::Indicators, EntryStatus::Created));
    $this->assertSame(3, $report->createdCount());
    $this->assertSame(3, $report->problemCount(), 'Unknown, ambiguous and case mismatch cannot be used.');
    $counts = $report->counts();
    $this->assertSame(['areas', 'indicators'], array_keys($counts));
    $this->assertSame(array_map(static fn (EntryStatus $status): string => $status->value, EntryStatus::cases()), array_keys($counts['areas']), 'Every status is counted, also at zero.');
    $this->assertSame(1, $counts['areas']['unknown']);
    $this->assertSame(0, $counts['areas']['invalid']);
  }

  /**
   * Tests that observations are not counted as if they were something else.
   */
  public function testObservationsCannotBeCounted(): void {
    $report = new SyncReport('stub', FALSE, [], [$this->entry(DataKind::Indicators, 'I1', EntryStatus::Created)]);

    $this->expectException(\InvalidArgumentException::class);
    $report->count(DataKind::Observations, EntryStatus::Created);
  }

  /**
   * Tests that would-create entries are not problems, and are not created.
   */
  public function testWouldCreateIsNeitherCreatedNorProblem(): void {
    $report = new SyncReport('stub', TRUE, [$this->entry(DataKind::Areas, 'A1', EntryStatus::WouldCreate)], []);

    $this->assertSame(0, $report->createdCount());
    $this->assertSame(0, $report->problemCount());
    $this->assertSame('Previewed metadata of stub (areas: 1 would create; indicators: none)', $report->summary());
  }

  /**
   * Tests the sentence that says it all.
   */
  public function testSummary(): void {
    $report = new SyncReport('stub', FALSE, [
      $this->entry(DataKind::Areas, 'A1', EntryStatus::Created),
      $this->entry(DataKind::Areas, 'A2', EntryStatus::CaseMismatch),
    ], [$this->entry(DataKind::Indicators, 'I1', EntryStatus::Reused)]);

    $this->assertSame('Synchronized metadata of stub (areas: 1 created, 1 case mismatch; indicators: 1 reused)', $report->summary());
  }

}
