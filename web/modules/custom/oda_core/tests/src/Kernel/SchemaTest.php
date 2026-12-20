<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_core\Traits\OdaDataTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the database tables created for the entity types.
 *
 * The unique key and the indexes are what keep imports duplicate-free and
 * charts fast, so they are checked against the real tables. The index checks
 * read MySQL/MariaDB's index list and are skipped on other databases. This
 * project runs on MariaDB.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class SchemaTest extends KernelTestBase {

  use OdaDataTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('oda_area');
    $this->installEntitySchema('oda_indicator');
    $this->installEntitySchema('oda_observation');
  }

  /**
   * Tests that the tables and their columns exist.
   */
  public function testTablesAndColumns(): void {
    $schema = $this->container->get('database')->schema();
    $expected = [
      'oda_area' => ['id', 'code', 'name', 'type'],
      'oda_indicator' => ['id', 'provider', 'code', 'name', 'description', 'source'],
      'oda_observation' => ['id', 'indicator', 'area', 'period', 'value', 'obs_status', 'fetched'],
    ];

    foreach ($expected as $table => $columns) {
      $this->assertTrue($schema->tableExists($table), "Table $table exists.");
      foreach ($columns as $column) {
        $this->assertTrue($schema->fieldExists($table, $column), "Column $table.$column exists.");
      }
    }

    // Single table per entity type: no revision or translation tables.
    foreach (['oda_area', 'oda_indicator', 'oda_observation'] as $table) {
      $this->assertFalse($schema->tableExists($table . '_field_data'));
      $this->assertFalse($schema->tableExists($table . '_revision'));
    }
  }

  /**
   * Tests the keys and indexes of the observation table.
   */
  public function testObservationIndexes(): void {
    $indexes = $this->getIndexes('oda_observation');

    // The rule that makes duplicate observations impossible.
    $this->assertSame(
      ['unique' => TRUE, 'columns' => ['indicator', 'area', 'period']],
      $indexes['oda_observation__natural_key'],
    );
    // The two directions charts read the data in.
    $this->assertSame(
      ['unique' => FALSE, 'columns' => ['indicator', 'period']],
      $indexes['oda_observation__indicator_period'],
    );
    $this->assertSame(
      ['unique' => FALSE, 'columns' => ['area', 'period']],
      $indexes['oda_observation__area_period'],
    );

    // Nothing else: Drupal's automatic one-column indexes on the references
    // are redundant and every extra index slows down bulk writes.
    $this->assertEqualsCanonicalizing(
      [
        'PRIMARY',
        'oda_observation__natural_key',
        'oda_observation__indicator_period',
        'oda_observation__area_period',
      ],
      array_keys($indexes),
    );
  }

  /**
   * Tests the keys of the area and indicator tables.
   */
  public function testAreaAndIndicatorKeys(): void {
    $area = $this->getIndexes('oda_area');
    $this->assertSame(['unique' => TRUE, 'columns' => ['code']], $area['oda_area__code']);
    // The only other index is on the type, which the list field adds.
    unset($area['PRIMARY'], $area['oda_area__code']);
    foreach ($area as $name => $index) {
      $this->assertSame(['type'], $index['columns'], "Unexpected index $name on oda_area.");
    }

    $indicator = $this->getIndexes('oda_indicator');
    $this->assertSame(
      ['unique' => TRUE, 'columns' => ['provider', 'code']],
      $indicator['oda_indicator__provider_code'],
    );
    $this->assertEqualsCanonicalizing(['PRIMARY', 'oda_indicator__provider_code'], array_keys($indicator));
  }

  /**
   * Tests that the value column is double precision and nullable.
   *
   * Drupal's default float field is single precision, which keeps about seven
   * digits. A GDP figure would be silently corrupted.
   */
  public function testValueColumnIsDoublePrecisionAndNullable(): void {
    $this->skipUnlessMysql();

    $columns = $this->getColumns('oda_observation');

    $this->assertSame('double', strtolower($columns['value']->Type));
    $this->assertSame('YES', $columns['value']->Null, 'A missing value is stored as NULL.');
  }

  /**
   * Tests that every required column is NOT NULL in the database.
   *
   * Drupal itself only does this for entity keys. It matters for the unique
   * keys: databases treat each NULL as different from every other NULL, so a
   * row with a NULL period would never count as a duplicate.
   */
  public function testRequiredColumnsAreNotNull(): void {
    $this->skipUnlessMysql();

    $required = [
      'oda_area' => ['code', 'name', 'type'],
      'oda_indicator' => ['provider', 'code', 'name'],
      'oda_observation' => ['indicator', 'area', 'period', 'fetched'],
    ];
    $optional = [
      'oda_indicator' => ['description', 'source'],
      'oda_observation' => ['value', 'obs_status'],
    ];

    foreach ($required as $table => $names) {
      $columns = $this->getColumns($table);
      foreach ($names as $name) {
        $this->assertSame('NO', $columns[$name]->Null, "$table.$name must not be NULL.");
      }
    }
    foreach ($optional as $table => $names) {
      $columns = $this->getColumns($table);
      foreach ($names as $name) {
        $this->assertSame('YES', $columns[$name]->Null, "$table.$name may be NULL.");
      }
    }
  }

  /**
   * Tests that the database refuses a row without a period.
   *
   * This is the guard behind the unique key: code that writes with plain SQL,
   * skipping every check in the entity API, still cannot create an observation
   * that the unique key would fail to recognize as a duplicate.
   */
  public function testDatabaseRefusesObservationWithoutPeriod(): void {
    $failed = FALSE;
    try {
      $this->container->get('database')->insert('oda_observation')
        ->fields(['indicator' => 1, 'area' => 1, 'period' => NULL, 'fetched' => 1700000000])
        ->execute();
    }
    catch (\Throwable) {
      $failed = TRUE;
    }

    $this->assertTrue($failed, 'A NULL period must be rejected by the database.');
    $this->assertSame(0, $this->countObservations());
  }

  /**
   * Tests that a number with more than seven digits survives a round trip.
   */
  public function testLargeValueRoundTrip(): void {
    $area = $this->createArea('BRA', 'Brazil');
    $indicator = $this->createIndicator('NY.GDP.MKTP.CD', 'GDP (current US$)');

    $this->observationStorage()->upsertMultiple([
      [
        'indicator' => $indicator->id(),
        'area' => $area->id(),
        'period' => '2015',
        'value' => 1802212206814.5,
      ],
    ]);

    $observation = $this->loadObservation($indicator->id(), $area->id(), '2015');
    $this->assertSame(1802212206814.5, (float) $observation->get('value')->value);
  }

  /**
   * Returns the indexes of a table, keyed by index name.
   *
   * @return array<string, array{unique: bool, columns: string[]}>
   *   For each index: whether it is unique and its columns in order.
   */
  protected function getIndexes(string $table): array {
    $this->skipUnlessMysql();

    $rows = $this->container->get('database')
      ->query('SHOW INDEX FROM {' . $table . '}')
      ->fetchAll();
    usort($rows, static fn (\stdClass $a, \stdClass $b): int => $a->Seq_in_index <=> $b->Seq_in_index);

    $indexes = [];
    foreach ($rows as $row) {
      $indexes[$row->Key_name]['unique'] = !$row->Non_unique;
      $indexes[$row->Key_name]['columns'][] = $row->Column_name;
    }
    return $indexes;
  }

  /**
   * Returns the column descriptions of a table, keyed by column name.
   *
   * @return array<string, \stdClass>
   *   MySQL's SHOW COLUMNS rows, with Field, Type and Null properties.
   */
  protected function getColumns(string $table): array {
    $this->skipUnlessMysql();

    return $this->container->get('database')
      ->query('SHOW COLUMNS FROM {' . $table . '}')
      ->fetchAllAssoc('Field');
  }

  /**
   * Skips the test unless the database is MySQL or MariaDB.
   */
  protected function skipUnlessMysql(): void {
    if ($this->container->get('database')->driver() !== 'mysql') {
      $this->markTestSkipped('This check reads MySQL/MariaDB index information.');
    }
  }

}
