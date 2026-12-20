<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Plan\ObservationScope;
use Drupal\oda_import\Plan\PlanStatus;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what a plan can tell, without any database.
 */
#[Group('oda_import')]
class ImportPlanTest extends UnitTestCase {

  /**
   * Makes an entry.
   */
  private function entry(DataKind $kind, string $code, EntryStatus $status, ?int $id = NULL): MetadataEntry {
    return new MetadataEntry($kind, $code, $status, 'Message.', $code, NULL, NULL, [], $id);
  }

  /**
   * Makes a plan from entries.
   *
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $areas
   *   The area entries.
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $indicators
   *   The indicator entries.
   * @param list<\Drupal\oda_core\Model\DataRequest> $requests
   *   The requests.
   * @param \Drupal\oda_import\Plan\PlanStatus $status
   *   The status.
   * @param bool $dry_run
   *   Whether it is a dry run.
   */
  private function plan(array $areas, array $indicators, array $requests, PlanStatus $status = PlanStatus::Ready, bool $dry_run = FALSE): ImportPlan {
    return new ImportPlan(
      'stub',
      DataRequest::observations(['I1'], ['A1', 'A2'], '2020', '2021'),
      $status,
      $dry_run,
      $areas,
      $indicators,
      $requests,
      new ObservationScope(1, 2, FALSE, '2020', '2021', 2, count($requests), 4),
      new MetadataDescription('stub'),
      ['A warning.'],
    );
  }

  /**
   * Makes the requests of a plan with one indicator.
   *
   * @return list<\Drupal\oda_core\Model\DataRequest>
   *   One request.
   */
  private function requests(): array {
    return [DataRequest::observations(['I1'], ['A1', 'A2'], '2020', '2021')];
  }

  /**
   * Tests that IDs are found by code, for what is stored.
   */
  public function testIdsAreFoundByCode(): void {
    $plan = $this->plan(
      [
        $this->entry(DataKind::Areas, 'A1', EntryStatus::Reused, 11),
        $this->entry(DataKind::Areas, 'A2', EntryStatus::Created, 12),
        $this->entry(DataKind::Areas, 'A3', EntryStatus::Unknown),
        $this->entry(DataKind::Areas, 'A4', EntryStatus::WouldCreate),
      ],
      [$this->entry(DataKind::Indicators, 'I1', EntryStatus::Reused, 21)],
      $this->requests(),
    );

    $this->assertSame(11, $plan->areaId('A1'));
    $this->assertSame(12, $plan->areaId('A2'));
    $this->assertNull($plan->areaId('A3'), 'An unknown area has no ID.');
    $this->assertNull($plan->areaId('A4'), 'An area that does not exist yet has no ID.');
    $this->assertNull($plan->areaId('A5'), 'A code that was never planned has no ID.');
    $this->assertSame(21, $plan->indicatorId('I1'));
    $this->assertNull($plan->indicatorId('A1'), 'An area code is not an indicator code.');
  }

  /**
   * Tests that only a plan that holds work, and is not a preview, can be run.
   */
  public function testExecutable(): void {
    $reused = [$this->entry(DataKind::Areas, 'A1', EntryStatus::Reused, 1)];
    $indicator = [$this->entry(DataKind::Indicators, 'I1', EntryStatus::Reused, 2)];

    $this->assertTrue($this->plan($reused, $indicator, $this->requests())->isExecutable());
    $this->assertTrue($this->plan($reused, $indicator, $this->requests(), PlanStatus::Partial)->isExecutable());
    $this->assertFalse($this->plan($reused, $indicator, $this->requests(), PlanStatus::Ready, TRUE)->isExecutable(), 'A preview is not run.');
    $this->assertFalse($this->plan($reused, $indicator, $this->requests(), PlanStatus::Blocked)->isExecutable());
    $this->assertFalse($this->plan($reused, $indicator, [])->isExecutable(), 'No request, no work.');
  }

  /**
   * Tests that the problems are the entries that cannot be used, areas first.
   */
  public function testProblems(): void {
    $plan = $this->plan(
      [
        $this->entry(DataKind::Areas, 'A1', EntryStatus::Reused, 1),
        $this->entry(DataKind::Areas, 'A2', EntryStatus::Ambiguous),
        $this->entry(DataKind::Areas, 'A3', EntryStatus::WouldCreate),
      ],
      [
        $this->entry(DataKind::Indicators, 'I1', EntryStatus::Invalid),
        $this->entry(DataKind::Indicators, 'I2', EntryStatus::Created, 2),
      ],
      $this->requests(),
    );

    $this->assertSame(['A2', 'I1'], array_map(static fn (MetadataEntry $entry): string => (string) $entry->code, $plan->problems()));
  }

  /**
   * Tests the counts of each status.
   */
  public function testCounts(): void {
    $plan = $this->plan(
      [
        $this->entry(DataKind::Areas, 'A1', EntryStatus::Reused, 1),
        $this->entry(DataKind::Areas, 'A2', EntryStatus::Reused, 2),
      ],
      [$this->entry(DataKind::Indicators, 'I1', EntryStatus::Unknown)],
      $this->requests(),
    );

    $this->assertSame(2, $plan->counts(TRUE)['reused']);
    $this->assertSame(0, $plan->counts(TRUE)['unknown']);
    $this->assertSame(1, $plan->counts(FALSE)['unknown']);
    $this->assertCount(count(EntryStatus::cases()), $plan->counts(TRUE), 'Every status is counted.');
  }

  /**
   * Tests the plain-data form: it has no object in it, and says it all.
   */
  public function testToArrayIsPlainData(): void {
    $plan = $this->plan(
      [
        $this->entry(DataKind::Areas, 'A1', EntryStatus::Reused, 1),
        $this->entry(DataKind::Areas, 'A2', EntryStatus::Reused, 2),
      ],
      [$this->entry(DataKind::Indicators, 'I1', EntryStatus::Reused, 3)],
      $this->requests(),
    );

    $array = $plan->toArray();

    $this->assertSame('ready', $array['status']);
    $this->assertTrue($array['executable']);
    $this->assertSame([
      'indicators' => ['I1'],
      'areas' => ['A1', 'A2'],
      'period_from' => '2020',
      'period_to' => '2021',
      'per_page' => NULL,
      'options' => [],
    ], $array['requests'][0]);
    $this->assertSame(['A warning.'], $array['warnings']);
    $this->assertSame(4, $array['expected']['max_observations']);
    $this->assertSame(1, $array['areas'][0]['entity_id']);
    $round_trip = json_decode((string) json_encode($array), TRUE);
    $this->assertSame($array, $round_trip, 'Only scalars, arrays and NULL: it survives JSON unchanged.');
  }

  /**
   * Tests the plain-data form of the expected scope.
   */
  public function testObservationScopeToArray(): void {
    $scope = new ObservationScope(2, 3, TRUE, '2020', NULL, NULL, 2, NULL);

    $this->assertSame([
      'indicators' => 2,
      'areas' => 3,
      'every_area' => TRUE,
      'period_from' => '2020',
      'period_to' => NULL,
      'periods' => NULL,
      'requests' => 2,
      'max_observations' => NULL,
    ], $scope->toArray());
  }

}
