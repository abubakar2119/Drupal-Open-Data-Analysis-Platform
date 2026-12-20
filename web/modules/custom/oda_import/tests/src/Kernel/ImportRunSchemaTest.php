<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\oda_import\Entity\ImportRun;
use Drupal\oda_import\Run\DuplicateRunException;
use Drupal\oda_import\Run\RequestStatus;
use Drupal\oda_import\Run\RunStatus;
use Drupal\oda_import\Run\ScopeKey;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the tables behind an import run, and what their keys promise.
 *
 * The keys are the point. "Only one open run for one piece of work" and "a
 * request is recorded once" are not rules that code follows: they are rules the
 * database enforces, so that two processes cannot both break them. These tests
 * show the keys are there and that they refuse what they should.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class ImportRunSchemaTest extends KernelTestBase {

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
   * Returns the indexes of a table: whether each is unique, and its columns.
   *
   * @return array<string, array{unique: bool, columns: list<string>}>
   *   For each index, in the order of its columns.
   */
  private function indexesOf(string $table): array {
    $rows = $this->database()->query('SHOW INDEX FROM {' . $table . '}')->fetchAll();
    usort($rows, static fn (\stdClass $a, \stdClass $b): int => $a->Seq_in_index <=> $b->Seq_in_index);

    $indexes = [];
    foreach ($rows as $row) {
      $indexes[$row->Key_name]['unique'] = !$row->Non_unique;
      $indexes[$row->Key_name]['columns'][] = $row->Column_name;
    }
    return $indexes;
  }

  /**
   * Returns the column descriptions of a table, by column name.
   *
   * @return array<string, \stdClass>
   *   The rows of SHOW COLUMNS.
   */
  private function columnsOf(string $table): array {
    return $this->database()->query('SHOW COLUMNS FROM {' . $table . '}')->fetchAllAssoc('Field');
  }

  /**
   * Tests that both tables exist, with the columns the design calls for.
   */
  public function testTablesAndColumnsExist(): void {
    $schema = $this->database()->schema();
    $expected = [
      'oda_import_run' => [
        'id', 'provider', 'status', 'scope', 'open_key', 'started', 'changed',
        'finished', 'requests_total', 'requests_done', 'requests_failed',
        'rows_written', 'rows_unresolved', 'last_error',
      ],
      'oda_import_run_request' => [
        'id', 'run_id', 'request_index', 'status', 'attempts', 'finished',
        'rows_written', 'rows_unresolved', 'last_error',
      ],
    ];

    foreach ($expected as $table => $columns) {
      $this->assertTrue($schema->tableExists($table), "Table $table exists.");
      foreach ($columns as $column) {
        $this->assertTrue($schema->fieldExists($table, $column), "Column $table.$column exists.");
      }
    }
    $this->assertFalse($schema->tableExists('oda_import_run_field_data'), 'One table for the run: no revisions, no translations.');
    $this->assertFalse($schema->tableExists('oda_import_run_revision'));
  }

  /**
   * Tests the keys of the run table.
   */
  public function testRunTableKeys(): void {
    $indexes = $this->indexesOf('oda_import_run');

    $this->assertSame(['unique' => TRUE, 'columns' => ['open_key']], $indexes['oda_import_run__open_key'], 'The rule that stops the same work being imported twice at once.');
    $this->assertSame(['unique' => FALSE, 'columns' => ['status', 'changed']], $indexes['oda_import_run__status_changed'], 'What is running, and what has sat still.');
    $this->assertSame(['unique' => FALSE, 'columns' => ['provider', 'started']], $indexes['oda_import_run__provider_started']);
    $this->assertEqualsCanonicalizing(
      ['PRIMARY', 'oda_import_run__open_key', 'oda_import_run__status_changed', 'oda_import_run__provider_started'],
      array_keys($indexes),
      'Nothing else: every index slows a write.',
    );
  }

  /**
   * Tests the keys of the table that holds each request's record.
   */
  public function testRequestTableKeys(): void {
    $indexes = $this->indexesOf('oda_import_run_request');

    $this->assertSame(
      ['unique' => TRUE, 'columns' => ['run_id', 'request_index']],
      $indexes['oda_import_run_request__once'],
      'The rule that makes a request recordable once: the database refuses the second.',
    );
    $this->assertSame(['unique' => FALSE, 'columns' => ['run_id', 'status']], $indexes['oda_import_run_request__run_status']);
    $this->assertEqualsCanonicalizing(['PRIMARY', 'oda_import_run_request__once', 'oda_import_run_request__run_status'], array_keys($indexes));
  }

  /**
   * Tests that the columns that must hold a value cannot be empty.
   */
  public function testRequiredColumnsAreNotNull(): void {
    $run = $this->columnsOf('oda_import_run');
    $required = [
      'provider', 'status', 'scope', 'started', 'changed', 'requests_total',
      'requests_done', 'requests_failed', 'rows_written', 'rows_unresolved',
    ];
    foreach ($required as $column) {
      $this->assertSame('NO', $run[$column]->Null, "oda_import_run.$column cannot be empty.");
    }
    foreach (['open_key', 'finished', 'last_error'] as $column) {
      $this->assertSame('YES', $run[$column]->Null, "oda_import_run.$column may be empty: that is what open and closed mean.");
    }

    $request = $this->columnsOf('oda_import_run_request');
    foreach (['run_id', 'request_index', 'status', 'attempts', 'finished', 'rows_written', 'rows_unresolved'] as $column) {
      $this->assertSame('NO', $request[$column]->Null, "oda_import_run_request.$column cannot be empty.");
    }
    $this->assertSame('YES', $request['last_error']->Null);
  }

  /**
   * Tests that a run is opened with everything the plan says, and no plan.
   */
  public function testRunIsOpenedFromPlan(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);

    $run = $this->importQueue()->enqueue($plan);

    $fresh = $this->freshRun((int) $run->id());
    $this->assertSame('stub', $fresh->get('provider')->value);
    $this->assertSame(RunStatus::Running, $fresh->status());
    $this->assertSame(2, (int) $fresh->get('requests_total')->value);
    $this->assertSame(0, (int) $fresh->get('requests_done')->value);
    $this->assertNull($fresh->get('finished')->value, 'It is open.');
    $this->assertSame(ScopeKey::of($plan), $fresh->get('open_key')->value);
    $this->assertSame((int) $fresh->get('started')->value, (int) $fresh->get('changed')->value);
    $this->assertStringContainsString('SP.POP.TOTL', (string) $fresh->get('scope')->value, 'The summary is for a person to read.');
  }

  /**
   * Tests that the run row holds a summary and nothing like the plan.
   *
   * The plan stays in each queue item, which needs it. A run that kept a copy
   * would carry the same hundred kilobytes for as long as it is kept.
   */
  public function testRunHoldsNoCopyOfThePlan(): void {
    $areas = [];
    for ($i = 0; $i < 60; $i++) {
      $areas[] = sprintf('A%02d', $i);
    }
    $plan = $this->planFor('stub', $areas, ['SP.POP.TOTL']);

    $run = $this->importQueue()->enqueue($plan);

    $row = (array) $this->database()->select('oda_import_run', 'r')->fields('r')->condition('id', $run->id())->execute()?->fetchObject();
    $largest = max([0, ...array_map(static fn (mixed $value): int => strlen((string) $value), $row)]);
    $this->assertLessThanOrEqual(255, $largest, 'No column holds more than a short line.');
    $this->assertStringNotContainsString('MetadataDescription', implode(' ', array_map(strval(...), $row)));
    $this->assertLessThan(600, strlen(implode('', array_map(strval(...), $row))), 'A run is a few hundred bytes, whatever the plan.');
  }

  /**
   * Tests that the readable summary is not what tells runs apart.
   */
  public function testSummaryIsNotTheKey(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->importQueue()->enqueue($plan);
    $fresh = $this->freshRun((int) $run->id());

    $this->assertNotSame($fresh->get('scope')->value, $fresh->get('open_key')->value);
    $this->assertSame(64, strlen((string) $fresh->get('open_key')->value));
  }

  /**
   * Tests that the same work cannot have two open runs.
   */
  public function testSameWorkCannotHaveTwoOpenRuns(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $this->importQueue()->enqueue($plan);

    try {
      $this->importQueue()->enqueue($plan);
      $this->fail('The same work was started twice.');
    }
    catch (DuplicateRunException $e) {
      $this->assertStringContainsString('already being imported', $e->getMessage());
    }

    $this->assertSame(1, (int) $this->database()->query('SELECT COUNT(*) FROM {oda_import_run}')->fetchField());
    $this->assertSame(1, $this->importQueue()->count(), 'And the refused one queued nothing.');
  }

  /**
   * Tests that the database refuses it, not only the code that asks first.
   */
  public function testDatabaseItselfRefusesSecondOpenRun(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $this->importQueue()->enqueue($plan);

    $this->expectException(\Exception::class);
    // Plain SQL, as a process that skipped every check of ours would write it.
    $this->database()->insert('oda_import_run')->fields([
      'provider' => 'stub',
      'status' => 'running',
      'scope' => 'Sneaked in',
      'open_key' => ScopeKey::of($plan),
      'started' => 1,
      'changed' => 1,
      'requests_total' => 1,
    ])->execute();
  }

  /**
   * Tests that different work may run at the same time.
   */
  public function testDifferentWorkMayRunAtTheSameTime(): void {
    $this->importQueue()->enqueue($this->planFor('stub', ['BRA'], ['SP.POP.TOTL']));

    // The same codes at another source: its own entities, its own run.
    $second = $this->importQueue()->enqueue($this->planFor('stub2', ['IND'], ['SP.POP.TOTL']));

    $this->assertNotNull($second->id());
    $this->assertSame(2, (int) $this->database()->query('SELECT COUNT(*) FROM {oda_import_run} WHERE finished IS NULL')->fetchField());
  }

  /**
   * Tests that any number of closed runs may share the empty key.
   */
  public function testManyClosedRunsMayShareTheEmptyKey(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $storage = $this->importQueue()->runStorage();
    $now = 1797600000;

    for ($round = 0; $round < 3; $round++) {
      $run = $this->importQueue()->enqueue($plan);
      $id = (int) $run->id();
      $storage->recordRequest($id, 0, RequestStatus::Imported, 1, 1, 0, NULL, $now + $round);
      $this->assertSame(RunStatus::Completed, $storage->closeIfFinished($id, $now + $round));
    }

    $this->assertSame(3, (int) $this->database()->query('SELECT COUNT(*) FROM {oda_import_run} WHERE open_key IS NULL')->fetchField(), 'The same work, run three times.');
  }

  /**
   * Tests that a run being deleted takes the record of its requests with it.
   */
  public function testDeletingRunDeletesItsRequestRecords(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $other = $this->importQueue()->enqueue($this->planFor('other', ['IND'], ['SP.POP.TOTL']));
    $run = $this->importQueue()->enqueue($plan);
    $storage = $this->importQueue()->runStorage();
    $storage->recordRequest((int) $run->id(), 0, RequestStatus::Imported, 1, 1, 0, NULL, 1797600000);
    $storage->recordRequest((int) $run->id(), 1, RequestStatus::Imported, 1, 1, 0, NULL, 1797600000);
    $storage->recordRequest((int) $other->id(), 0, RequestStatus::Imported, 1, 1, 0, NULL, 1797600000);

    $storage->delete([$run]);

    $this->assertSame([], $storage->requestRecords((int) $run->id()), 'Nothing is left behind: Drupal makes no foreign keys.');
    $this->assertCount(1, $storage->requestRecords((int) $other->id()), 'Another run is not touched.');
  }

  /**
   * Tests that the run entity is lightweight, like the others of the project.
   */
  public function testRunEntityIsLightweight(): void {
    $definition = $this->container->get('entity_type.manager')->getDefinition('oda_import_run');

    $this->assertFalse($definition->isRevisionable());
    $this->assertFalse($definition->isTranslatable());
    $this->assertFalse($definition->hasKey('uuid'), 'No UUID.');
    $this->assertFalse($definition->hasKey('bundle'), 'No bundles.');
    $this->assertSame('oda_import_run', $definition->getBaseTable());
    $this->assertSame(ImportRun::class, $definition->getClass());
  }

  /**
   * Tests that the entities of the data model were not touched.
   */
  public function testDataModelIsUntouched(): void {
    $this->assertSame(['id', 'code', 'name', 'type'], array_keys($this->columnsOf('oda_area')));
    $this->assertFalse($this->database()->schema()->fieldExists('oda_area', 'iso2'), 'No field for the 2-letter code.');
    $this->assertFalse($this->database()->schema()->fieldExists('oda_observation', 'run_id'), 'An observation does not point at a run.');
  }

}
