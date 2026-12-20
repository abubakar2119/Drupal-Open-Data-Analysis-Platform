<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_core\Traits\OdaDataTrait;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Entity\Indicator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the bulk write method, ObservationStorage::upsertMultiple().
 *
 * "Upsert" means insert a new row or update the existing one. The importer
 * will depend on it being repeatable (running twice changes nothing), all or
 * nothing, and strict about what it accepts.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class ObservationUpsertTest extends KernelTestBase {

  use OdaDataTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options'];

  /**
   * An area used by the tests.
   */
  protected Area $area;

  /**
   * An indicator used by the tests.
   */
  protected Indicator $indicator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('oda_area');
    $this->installEntitySchema('oda_indicator');
    $this->installEntitySchema('oda_observation');

    $this->area = $this->createArea('BRA', 'Brazil');
    $this->indicator = $this->createIndicator('SP.POP.TOTL', 'Population, total');
  }

  /**
   * Builds a valid row for the test area and indicator.
   *
   * @param string $period
   *   The period.
   * @param float|null $value
   *   The value.
   * @param array<string, mixed> $extra
   *   Other keys to add or override.
   *
   * @return array<string, mixed>
   *   The row.
   */
  protected function row(string $period, ?float $value = 1.0, array $extra = []): array {
    return [
      'indicator' => (int) $this->indicator->id(),
      'area' => (int) $this->area->id(),
      'period' => $period,
      'value' => $value,
    ] + $extra;
  }

  /**
   * Tests that new rows are inserted and the number of rows is returned.
   */
  public function testInsertsNewRows(): void {
    $processed = $this->observationStorage()->upsertMultiple([
      $this->row('2021', 10.5, ['obs_status' => 'E', 'fetched' => 1700000000]),
      $this->row('2022', 11.5),
    ]);

    $this->assertSame(2, $processed);
    $this->assertSame(2, $this->countObservations());

    $first = $this->loadObservation($this->indicator->id(), $this->area->id(), '2021');
    $this->assertSame(10.5, (float) $first->get('value')->value);
    $this->assertSame('E', $first->get('obs_status')->value);
    $this->assertSame(1700000000, (int) $first->get('fetched')->value);

    // Optional keys have defaults: no status, and "now" for the fetch time.
    $second = $this->loadObservation($this->indicator->id(), $this->area->id(), '2022');
    $this->assertTrue($second->get('obs_status')->isEmpty() || $second->get('obs_status')->value === '');
    $this->assertEqualsWithDelta(
      $this->container->get('datetime.time')->getRequestTime(),
      (int) $second->get('fetched')->value,
      5,
    );
  }

  /**
   * Tests that doing the same import twice creates no duplicates.
   */
  public function testRepeatingTheSameImportChangesNothing(): void {
    $rows = [$this->row('2020', 1.0), $this->row('2021', 2.0), $this->row('2022', 3.0)];
    $storage = $this->observationStorage();

    $storage->upsertMultiple($rows);
    $ids_before = $this->observationIds();
    $storage->upsertMultiple($rows);
    $storage->upsertMultiple($rows);

    $this->assertSame(3, $this->countObservations());
    $this->assertSame($ids_before, $this->observationIds(), 'Existing rows are updated in place, not replaced.');
  }

  /**
   * Tests that a changed value updates the existing row.
   */
  public function testChangedValueUpdatesTheExistingRow(): void {
    $storage = $this->observationStorage();
    $storage->upsertMultiple([$this->row('2022', 1.0, ['obs_status' => '', 'fetched' => 1700000000])]);
    $id = $this->loadObservation($this->indicator->id(), $this->area->id(), '2022')->id();

    // The provider revised the figure and now flags it as an estimate.
    $storage->upsertMultiple([$this->row('2022', 2.5, ['obs_status' => 'E', 'fetched' => 1800000000])]);

    $this->assertSame(1, $this->countObservations());
    $updated = $this->loadObservation($this->indicator->id(), $this->area->id(), '2022');
    $this->assertSame($id, $updated->id());
    $this->assertSame(2.5, (float) $updated->get('value')->value);
    $this->assertSame('E', $updated->get('obs_status')->value);
    $this->assertSame(1800000000, (int) $updated->get('fetched')->value);
  }

  /**
   * Tests that the real sample imports, and that importing it again is a no-op.
   */
  public function testSampleDataImportIsIdempotent(): void {
    $fixture = self::loadFixture();
    $area_ids = [];
    foreach ($fixture['areas'] as $area) {
      $area_ids[$area['code']] = (int) ($area['code'] === 'BRA'
        ? $this->area->id()
        : $this->createArea($area['code'], $area['name'], $area['type'])->id());
    }
    $indicator_ids = [];
    foreach ($fixture['indicators'] as $indicator) {
      $indicator_ids[$indicator['code']] = (int) $this->createIndicator($indicator['code'], $indicator['name'], $indicator['provider'])->id();
    }
    $rows = array_map(static fn (array $o): array => [
      'indicator' => $indicator_ids[$o['indicator']],
      'area' => $area_ids[$o['area']],
      'period' => $o['period'],
      'value' => $o['value'],
      'obs_status' => $o['obs_status'],
    ], $fixture['observations']);

    $storage = $this->observationStorage();
    $this->assertSame(120, $storage->upsertMultiple($rows));
    $this->assertSame(120, $this->countObservations());

    $this->assertSame(120, $storage->upsertMultiple($rows));
    $this->assertSame(120, $this->countObservations(), 'The second import added nothing.');

    $first = $fixture['observations'][0];
    $stored = $this->loadObservation($indicator_ids[$first['indicator']], $area_ids[$first['area']], $first['period']);
    $this->assertSame((float) $first['value'], (float) $stored->get('value')->value);
  }

  /**
   * Tests writing more rows than fit in one chunk.
   */
  public function testChunking(): void {
    $rows = [];
    for ($i = 0; $i < 25; $i++) {
      $rows[] = $this->row((string) (2000 + $i), (float) $i);
    }
    $storage = $this->observationStorage();

    $this->assertSame(25, $storage->upsertMultiple($rows, 7), 'Four chunks: 7, 7, 7 and 4 rows.');
    $this->assertSame(25, $this->countObservations());
    $this->assertSame(25, $storage->upsertMultiple($rows, 7));
    $this->assertSame(25, $this->countObservations());

    // The default chunk size handles a realistic import in one call.
    $many = [];
    for ($i = 0; $i < 2500; $i++) {
      $many[] = $this->row('P' . $i, (float) $i);
    }
    $this->assertSame(2500, $storage->upsertMultiple($many));
    $this->assertSame(2525, $this->countObservations());
  }

  /**
   * Tests that a missing value is stored as empty and can replace a number.
   */
  public function testNullValues(): void {
    $storage = $this->observationStorage();

    $storage->upsertMultiple([$this->row('2022', NULL), $this->row('2023', 0.0)]);
    $this->assertTrue($this->loadObservation($this->indicator->id(), $this->area->id(), '2022')->get('value')->isEmpty());
    $zero = $this->loadObservation($this->indicator->id(), $this->area->id(), '2023');
    $this->assertFalse($zero->get('value')->isEmpty());
    $this->assertSame(0.0, (float) $zero->get('value')->value);

    // The source later says there is no data after all: the number is cleared.
    $storage->upsertMultiple([$this->row('2023', NULL)]);
    $this->assertTrue($this->loadObservation($this->indicator->id(), $this->area->id(), '2023')->get('value')->isEmpty());
    $this->assertSame(2, $this->countObservations());
  }

  /**
   * Tests that numbers keep their full precision and numeric strings work.
   */
  public function testPrecisionAndNumericStrings(): void {
    $this->observationStorage()->upsertMultiple([
      $this->row('2015', 1802212206814.5),
      [
        'indicator' => (string) $this->indicator->id(),
        'area' => (string) $this->area->id(),
        'period' => '2016',
        'value' => '12.25',
      ],
    ]);

    $this->assertSame(1802212206814.5, (float) $this->loadObservation($this->indicator->id(), $this->area->id(), '2015')->get('value')->value);
    $this->assertSame(12.25, (float) $this->loadObservation($this->indicator->id(), $this->area->id(), '2016')->get('value')->value);
  }

  /**
   * Tests that the later of two rows for the same key wins.
   */
  public function testLaterRowWinsWithinOneCall(): void {
    $this->observationStorage()->upsertMultiple([$this->row('2022', 1.0), $this->row('2022', 9.0)]);

    $this->assertSame(1, $this->countObservations());
    $this->assertSame(9.0, (float) $this->loadObservation($this->indicator->id(), $this->area->id(), '2022')->get('value')->value);
  }

  /**
   * Tests that an empty list is accepted and does nothing.
   */
  public function testEmptyInput(): void {
    $this->assertSame(0, $this->observationStorage()->upsertMultiple([]));
    $this->assertSame(0, $this->countObservations());
  }

  /**
   * Tests that one invalid row means nothing at all is written.
   */
  #[DataProvider('provideInvalidRows')]
  public function testInvalidRowWritesNothing(mixed $bad_row): void {
    $good = $this->row('2021', 1.0);

    try {
      $this->observationStorage()->upsertMultiple([$good, $bad_row]);
      $this->fail('An invalid row should have been rejected.');
    }
    catch (\InvalidArgumentException $e) {
      $this->assertStringContainsString('Row 1', $e->getMessage(), 'The message names the bad row.');
    }

    $this->assertSame(0, $this->countObservations(), 'The valid row before the bad one was not written either.');
  }

  /**
   * Provides rows that must be rejected.
   *
   * The IDs here are placeholders; row() fills in valid ones where needed.
   */
  public static function provideInvalidRows(): \Iterator {
    $ok = ['indicator' => 1, 'area' => 1, 'period' => '2022', 'value' => 1.0];

    yield 'not an array' => ['2022'];
    yield 'missing indicator' => [array_diff_key($ok, ['indicator' => 1])];
    yield 'missing area' => [array_diff_key($ok, ['area' => 1])];
    yield 'indicator zero' => [['indicator' => 0] + $ok];
    yield 'indicator negative' => [['indicator' => -4] + $ok];
    yield 'indicator text' => [['indicator' => 'SP.POP.TOTL'] + $ok];
    yield 'indicator decimal' => [['indicator' => 1.5] + $ok];
    yield 'area null' => [['area' => NULL] + $ok];
    yield 'missing period' => [array_diff_key($ok, ['period' => 1])];
    yield 'empty period' => [['period' => ''] + $ok];
    yield 'period too long' => [['period' => str_repeat('9', 17)] + $ok];
    yield 'period is a number' => [['period' => 2022] + $ok];
    yield 'value text' => [['value' => 'many'] + $ok];
    yield 'value infinity' => [['value' => INF] + $ok];
    yield 'value not a number' => [['value' => NAN] + $ok];
    yield 'status too long' => [['obs_status' => str_repeat('x', 33)] + $ok];
    yield 'status not text' => [['obs_status' => 5] + $ok];
    yield 'fetched not a timestamp' => [['fetched' => 'yesterday'] + $ok];
  }

  /**
   * Tests that the chunk size must be positive.
   */
  public function testChunkSizeMustBePositive(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->observationStorage()->upsertMultiple([$this->row('2022')], 0);
  }

  /**
   * Tests that a database failure part-way through undoes the earlier chunks.
   */
  public function testDatabaseFailureRollsBackEarlierChunks(): void {
    if ($this->container->get('database')->driver() !== 'mysql') {
      $this->markTestSkipped('Relies on MySQL/MariaDB strict mode rejecting an out-of-range ID.');
    }

    // The second row passes our checks but no database ID can be this large,
    // so the database refuses it. With one row per chunk, the first row has
    // already been sent by then.
    $too_big = ['indicator' => 99999999999] + $this->row('2022');

    $failed = FALSE;
    try {
      $this->observationStorage()->upsertMultiple([$this->row('2021'), $too_big], 1);
    }
    catch (\Throwable) {
      $failed = TRUE;
    }

    $this->assertTrue($failed, 'The database should have refused the second row.');
    $this->assertSame(0, $this->countObservations(), 'The first chunk was rolled back.');
  }

  /**
   * Tests that a bulk write refreshes cached lists of observations.
   */
  public function testListCacheTagIsInvalidated(): void {
    $cache = $this->container->get('cache.default');
    $cache->set('oda_test_list', 'cached view output', Cache::PERMANENT, ['oda_observation_list']);
    $this->assertNotFalse($cache->get('oda_test_list'));

    $this->observationStorage()->upsertMultiple([$this->row('2022')]);

    $this->assertFalse($cache->get('oda_test_list'), 'The cached list was invalidated.');
  }

  /**
   * Tests that a write that fails validation leaves caches alone.
   */
  public function testRejectedWriteDoesNotInvalidateCaches(): void {
    $cache = $this->container->get('cache.default');
    $cache->set('oda_test_list', 'cached view output', Cache::PERMANENT, ['oda_observation_list']);

    try {
      $this->observationStorage()->upsertMultiple([['period' => '']]);
    }
    catch (\InvalidArgumentException) {
      // Expected.
    }

    $this->assertNotFalse($cache->get('oda_test_list'));
  }

  /**
   * Returns the IDs of all observations, sorted.
   *
   * @return int[]
   *   The IDs.
   */
  protected function observationIds(): array {
    $ids = array_map('intval', array_values($this->observationStorage()->getQuery()->accessCheck(FALSE)->execute()));
    sort($ids);
    return $ids;
  }

}
