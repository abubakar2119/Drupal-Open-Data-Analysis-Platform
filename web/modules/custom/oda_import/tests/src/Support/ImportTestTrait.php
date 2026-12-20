<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Support;

use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Core\Database\Connection;
use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\DataProviderManager;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Entity\Indicator;
use Drupal\oda_core\Mapping\EntityIdMapperInterface;
use Drupal\oda_core\Metadata\AreaDescriptor;
use Drupal\oda_core\Metadata\IndicatorDescriptor;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Entity\ImportRun;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Plan\ImportPlanner;
use Drupal\oda_import\Plan\ObservationScope;
use Drupal\oda_import\Plan\PlanStatus;
use Drupal\oda_import\Plugin\QueueWorker\ObservationImportWorker;
use Drupal\oda_import\Queue\ImportQueue;
use Drupal\oda_import\Queue\ImportTask;
use Drupal\oda_import\Queue\RetryPolicy;
use Drupal\oda_import\Run\ObservationImporter;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;
use Drupal\oda_import\Sync\MetadataSynchronizer;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Helpers for the kernel tests of the importer.
 *
 * Use it in a Kernel test that enables oda_core and oda_import and installs the
 * three entity schemas (see installTables()).
 */
trait ImportTestTrait {

  /**
   * Installs the tables the importer reads and writes.
   *
   * The observation table is installed so that tests can show it stays empty.
   */
  protected function installTables(): void {
    $this->installEntitySchema('oda_area');
    $this->installEntitySchema('oda_indicator');
    $this->installEntitySchema('oda_observation');
    // The run of an import, and the record of each request of it. Both only
    // exist where oda_import is enabled, which these tests do.
    if ($this->container->get('module_handler')->moduleExists('oda_import')) {
      $this->installEntitySchema('oda_import_run');
      $this->installSchema('oda_import', ['oda_import_run_request']);
    }
  }

  /**
   * Returns the database connection.
   */
  protected function database(): Connection {
    return $this->container->get('database');
  }

  /**
   * Returns the synchronizer as Drupal builds it.
   */
  protected function synchronizer(): MetadataSynchronizer {
    return $this->container->get('oda_import.metadata_synchronizer');
  }

  /**
   * Makes a synchronizer, optionally with another mapper or logger.
   *
   * @param \Drupal\oda_core\Mapping\EntityIdMapperInterface|null $mapper
   *   The mapper, or NULL for the one of the site.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   The logger, or NULL to log nowhere.
   */
  protected function synchronizerWith(?EntityIdMapperInterface $mapper = NULL, ?LoggerInterface $logger = NULL): MetadataSynchronizer {
    return new MetadataSynchronizer(
      $this->container->get('entity_type.manager'),
      $mapper ?? $this->container->get('oda_core.entity_id_mapper'),
      $this->database(),
      $logger ?? new NullLogger(),
    );
  }

  /**
   * Makes a planner that knows the given providers and no others.
   *
   * The synchronizer and the mapper are the real services, so what the planner
   * stores is stored in the test database.
   */
  protected function plannerFor(StubProvider ...$providers): ImportPlanner {
    return $this->plannerWith($this->container->get('oda_core.entity_id_mapper'), ...$providers);
  }

  /**
   * Makes a planner and a synchronizer that share the given mapper.
   *
   * @param \Drupal\oda_core\Mapping\EntityIdMapperInterface $mapper
   *   The mapper that both of them look codes up with.
   * @param \Drupal\Tests\oda_import\Support\StubProvider ...$providers
   *   The providers the planner knows.
   */
  protected function plannerWith(EntityIdMapperInterface $mapper, StubProvider ...$providers): ImportPlanner {
    $by_id = [];
    foreach ($providers as $provider) {
      $by_id[$provider->getPluginId()] = $provider;
    }
    $manager = $this->createStub(DataProviderManager::class);
    $manager->method('hasDefinition')->willReturnCallback(static fn (string $id): bool => isset($by_id[$id]));
    $manager->method('createInstance')->willReturnCallback(
      static fn (string $id): StubProvider => $by_id[$id] ?? throw new PluginNotFoundException($id),
    );

    return new ImportPlanner($manager, $this->synchronizerWith($mapper), $mapper);
  }

  /**
   * Describes an area, as a provider would.
   *
   * @param string $code
   *   The code the area is stored under.
   * @param string|null $name
   *   The name. By default a name made from the code.
   * @param string|null $type
   *   "country", "aggregate", or NULL for an area of unknown type.
   * @param list<string> $aliases
   *   Other codes of the area.
   * @param string|null $requested
   *   What the request called the area, or NULL for a request for every area.
   *   An entry then takes the code as the name that was requested.
   */
  protected function areaOf(string $code, ?string $name = NULL, ?string $type = Area::TYPE_COUNTRY, array $aliases = [], ?string $requested = NULL): AreaDescriptor {
    return new AreaDescriptor($code, $name ?? "Area $code", $type, $aliases, $requested);
  }

  /**
   * Describes an area that the request asked for by its code.
   *
   * @param string $code
   *   The code the area is stored under, and that the request used.
   * @param string|null $name
   *   The name. By default a name made from the code.
   * @param string|null $type
   *   "country", "aggregate", or NULL for an area of unknown type.
   * @param list<string> $aliases
   *   Other codes of the area.
   * @param string|null $asked
   *   The name the request used, when it is not the code.
   */
  protected function namedArea(string $code, ?string $name = NULL, ?string $type = Area::TYPE_COUNTRY, array $aliases = [], ?string $asked = NULL): AreaDescriptor {
    return $this->areaOf($code, $name, $type, $aliases, $asked ?? $code);
  }

  /**
   * Describes an indicator, as a provider would.
   *
   * @param string $code
   *   The indicator code.
   * @param string|null $name
   *   The name. By default a name made from the code.
   * @param string|null $description
   *   The description.
   * @param string|null $source
   *   The source.
   */
  protected function indicatorOf(string $code, ?string $name = NULL, ?string $description = NULL, ?string $source = NULL): IndicatorDescriptor {
    return new IndicatorDescriptor($code, $name ?? "Indicator $code", $description, $source);
  }

  /**
   * Stores an area that is already there before the importer runs.
   */
  protected function storeArea(string $code, string $name, string $type = Area::TYPE_COUNTRY): Area {
    $area = Area::create(['code' => $code, 'name' => $name, 'type' => $type]);
    $area->save();
    return $area;
  }

  /**
   * Stores an indicator that is already there before the importer runs.
   */
  protected function storeIndicator(string $provider, string $code, string $name): Indicator {
    $indicator = Indicator::create(['provider' => $provider, 'code' => $code, 'name' => $name]);
    $indicator->save();
    return $indicator;
  }

  /**
   * Finds the one entry that has the given requested name.
   *
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $entries
   *   The entries of a report or a plan.
   * @param string $requested
   *   What the request called it.
   */
  protected function entryFor(array $entries, string $requested): MetadataEntry {
    $found = array_values(array_filter($entries, static fn (MetadataEntry $entry): bool => $entry->requested === $requested));
    $this->assertCount(1, $found, sprintf('Exactly one entry for "%s".', $requested));
    return $found[0];
  }

  /**
   * Returns every row of a table, in the order of its ID, as plain arrays.
   *
   * @return list<array<string, mixed>>
   *   The rows.
   */
  protected function rows(string $table): array {
    $statement = $this->database()->select($table, 't')->fields('t')->orderBy('id')->execute();
    $this->assertNotNull($statement);
    $rows = [];
    foreach ($statement->fetchAll() as $row) {
      $record = [];
      foreach ((array) $row as $column => $value) {
        $record[(string) $column] = $value;
      }
      $rows[] = $record;
    }
    return $rows;
  }

  /**
   * Returns the rows of all three tables as one text, to compare two states.
   *
   * Two equal snapshots mean that nothing was added, changed or removed.
   */
  protected function snapshot(): string {
    return json_encode([
      'oda_area' => $this->rows('oda_area'),
      'oda_indicator' => $this->rows('oda_indicator'),
      'oda_observation' => $this->rows('oda_observation'),
    ], JSON_THROW_ON_ERROR);
  }

  /**
   * Returns the stored areas as code => [name, type], sorted by code.
   *
   * @return array<string, array{name: string, type: string}>
   *   The areas.
   */
  protected function storedAreas(): array {
    $areas = [];
    foreach ($this->rows('oda_area') as $row) {
      $areas[(string) $row['code']] = ['name' => (string) $row['name'], 'type' => (string) $row['type']];
    }
    ksort($areas);
    return $areas;
  }

  /**
   * Returns the stored indicators as "provider:code" => name, sorted.
   *
   * @return array<string, string>
   *   The indicators.
   */
  protected function storedIndicators(): array {
    $indicators = [];
    foreach ($this->rows('oda_indicator') as $row) {
      $indicators[$row['provider'] . ':' . $row['code']] = (string) $row['name'];
    }
    ksort($indicators);
    return $indicators;
  }

  /**
   * Returns the stored observations as "indicator/area/period" => value.
   *
   * The codes are used, not the IDs, so a test can say what it means. A value
   * stays exactly what was stored, NULL included.
   *
   * @return array<string, float|null>
   *   The observations, sorted by key.
   */
  protected function storedObservations(): array {
    $select = $this->database()->select('oda_observation', 'o');
    $select->join('oda_indicator', 'i', '[o].[indicator] = [i].[id]');
    $select->join('oda_area', 'a', '[o].[area] = [a].[id]');
    $select->fields('o', ['period', 'value', 'obs_status']);
    $select->addField('i', 'code', 'indicator');
    $select->addField('a', 'code', 'area');
    $found = [];
    foreach ($select->execute() ?? [] as $row) {
      $found[sprintf('%s/%s/%s', $row->indicator, $row->area, $row->period)] = $row->value === NULL ? NULL : (float) $row->value;
    }
    ksort($found);
    return $found;
  }

  /**
   * Returns the quality flags of the stored observations, by the same key.
   *
   * @return array<string, string>
   *   The flags, sorted by key.
   */
  protected function storedStatuses(): array {
    $select = $this->database()->select('oda_observation', 'o');
    $select->join('oda_indicator', 'i', '[o].[indicator] = [i].[id]');
    $select->join('oda_area', 'a', '[o].[area] = [a].[id]');
    $select->fields('o', ['period', 'obs_status']);
    $select->addField('i', 'code', 'indicator');
    $select->addField('a', 'code', 'area');
    $found = [];
    foreach ($select->execute() ?? [] as $row) {
      $found[sprintf('%s/%s/%s', $row->indicator, $row->area, $row->period)] = (string) $row->obs_status;
    }
    ksort($found);
    return $found;
  }

  /**
   * Makes an importer that knows the given providers and no others.
   *
   * The mapper and the storage are the real ones, so what it writes is written
   * in the test database.
   *
   * @param \Drupal\oda_core\DataProviderInterface ...$providers
   *   The providers it can find.
   */
  protected function importerFor(DataProviderInterface ...$providers): ObservationImporter {
    return new ObservationImporter(
      $this->providerManager(...$providers),
      $this->container->get('oda_core.entity_id_mapper'),
      $this->container->get('entity_type.manager'),
      $this->database(),
    );
  }

  /**
   * Makes a plugin manager that knows the given providers and no others.
   *
   * @param \Drupal\oda_core\DataProviderInterface ...$providers
   *   The providers it can find.
   */
  protected function providerManager(DataProviderInterface ...$providers): DataProviderManager {
    $by_id = [];
    foreach ($providers as $provider) {
      $by_id[$provider->getPluginId()] = $provider;
    }
    $manager = $this->createStub(DataProviderManager::class);
    $manager->method('hasDefinition')->willReturnCallback(static fn (string $id): bool => isset($by_id[$id]));
    $manager->method('createInstance')->willReturnCallback(
      static fn (string $id): DataProviderInterface => $by_id[$id] ?? throw new PluginNotFoundException($id),
    );
    return $manager;
  }

  /**
   * Returns the queue of the importer, as Drupal builds it.
   */
  protected function importQueue(): ImportQueue {
    return $this->container->get('oda_import.queue');
  }

  /**
   * Makes a retry policy whose wait is known exactly.
   *
   * The jitter picks the lowest number it may, so a test can say what the wait
   * will be. The policy's own test covers the randomness.
   *
   * @param int $maxAttempts
   *   Attempts in all.
   * @param int $firstDelay
   *   The wait after the first failure.
   */
  protected function retryPolicy(int $maxAttempts = 4, int $firstDelay = 60): RetryPolicy {
    return new RetryPolicy($maxAttempts, $firstDelay, 3600, static fn (int $low, int $high): int => $low);
  }

  /**
   * Makes the queue worker, with the given parts and the real codec.
   *
   * @param \Drupal\oda_import\Run\ObservationImporter $importer
   *   Runs a request.
   * @param \Drupal\oda_import\Queue\RetryPolicy|null $retries
   *   The policy, or NULL for one whose wait is known.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   The logger, or NULL to log nowhere.
   */
  protected function workerFor(ObservationImporter $importer, ?RetryPolicy $retries = NULL, ?LoggerInterface $logger = NULL): ObservationImportWorker {
    return new ObservationImportWorker(
      [],
      ImportQueue::QUEUE_NAME,
      ['id' => ImportQueue::QUEUE_NAME],
      $this->container->get('oda_import.task_codec'),
      $importer,
      $this->importQueue(),
      $retries ?? $this->retryPolicy(),
      $this->container->get('datetime.time'),
      $logger ?? new NullLogger(),
    );
  }

  /**
   * Builds a plan that can be run, and stores the entities it needs.
   *
   * This is the plan a planner would have made, without running one: these
   * tests are about what happens to a plan afterwards.
   *
   * @param string $provider
   *   The provider's ID.
   * @param array<int|string, string|list<string>> $areas
   *   The area codes. A key with a list as its value gives that area's other
   *   codes, as an income group has.
   * @param list<string> $indicators
   *   The indicator codes.
   * @param list<\Drupal\oda_core\Model\DataRequest> $requests
   *   The requests of the plan. By default one for each indicator, for every
   *   area given.
   * @param bool $store
   *   Whether to create the entities. FALSE leaves the plan pointing at
   *   entities that do not exist, as it would after they were deleted.
   */
  protected function planFor(string $provider, array $areas, array $indicators, array $requests = [], bool $store = TRUE): ImportPlan {
    $area_entries = [];
    $area_descriptors = [];
    foreach ($areas as $key => $value) {
      if (is_int($key)) {
        // A plain code, with no other code for the same area.
        $code = is_string($value) ? $value : throw new \InvalidArgumentException('An area is given as a code, or as a code with its other codes.');
        $aliases = [];
      }
      else {
        $code = $key;
        $aliases = is_string($value) ? [$value] : $value;
      }
      $type = $aliases === [] ? Area::TYPE_COUNTRY : Area::TYPE_AGGREGATE;
      $id = $store ? (int) $this->storeArea($code, "Area $code", $type)->id() : NULL;
      $area_entries[] = new MetadataEntry(
        DataKind::Areas,
        $code,
        $id === NULL ? EntryStatus::WouldCreate : EntryStatus::Created,
        sprintf('The area %s was created for this test.', $code),
        $code,
        "Area $code",
        $type,
        $aliases,
        $id,
      );
      $area_descriptors[] = new AreaDescriptor($code, "Area $code", $type, $aliases, $code);
    }

    $indicator_entries = [];
    $indicator_descriptors = [];
    foreach ($indicators as $code) {
      $id = $store ? (int) $this->storeIndicator($provider, $code, "Indicator $code")->id() : NULL;
      $indicator_entries[] = new MetadataEntry(
        DataKind::Indicators,
        $code,
        $id === NULL ? EntryStatus::WouldCreate : EntryStatus::Created,
        sprintf('The indicator %s was created for this test.', $code),
        $code,
        "Indicator $code",
        NULL,
        [],
        $id,
      );
      $indicator_descriptors[] = new IndicatorDescriptor($code, "Indicator $code", NULL, NULL);
    }

    $codes = [];
    foreach ($area_descriptors as $descriptor) {
      $codes[] = $descriptor->code;
    }
    if ($requests === []) {
      foreach ($indicators as $code) {
        $requests[] = DataRequest::observations([$code], $codes, '2022');
      }
    }

    return new ImportPlan(
      $provider,
      DataRequest::observations($indicators, $codes, '2022'),
      PlanStatus::Ready,
      FALSE,
      $area_entries,
      $indicator_entries,
      $requests,
      new ObservationScope(count($indicators), count($codes), FALSE, '2022', '2022', 1, count($requests), count($indicators) * count($codes)),
      new MetadataDescription($provider, $area_descriptors, $indicator_descriptors),
    );
  }

  /**
   * Returns the one task of a plan's request, as the queue would hold it.
   *
   * @param \Drupal\oda_import\Plan\ImportPlan $plan
   *   The plan.
   * @param int $index
   *   Which request.
   * @param int $attempt
   *   Which attempt.
   * @param int $notBefore
   *   When it may run.
   * @param int $runId
   *   The run it belongs to, or 0 for a task that belongs to none.
   */
  protected function taskFor(ImportPlan $plan, int $index = 0, int $attempt = 1, int $notBefore = 0, int $runId = 0): ImportTask {
    return new ImportTask('task-' . $index, $plan, $index, $attempt, $notBefore, $runId);
  }

  /**
   * Returns the tasks that are waiting in the queue, oldest first.
   *
   * @return list<\Drupal\oda_import\Queue\ImportTask>
   *   The tasks.
   */
  protected function waitingTasks(): array {
    $codec = $this->container->get('oda_import.task_codec');
    $queue = $this->importQueue()->queue();
    $claimed = [];
    $tasks = [];
    while (($item = $queue->claimItem(0)) !== FALSE) {
      $this->assertIsObject($item);
      $claimed[] = $item;
      $tasks[] = $codec->decode($this->payloadOf($item));
    }
    foreach ($claimed as $item) {
      $queue->releaseItem($item);
    }
    return $tasks;
  }

  /**
   * Opens a run for a plan, as queuing it would, without queuing anything.
   *
   * @param \Drupal\oda_import\Plan\ImportPlan $plan
   *   The plan.
   */
  protected function openRun(ImportPlan $plan): ImportRun {
    return $this->importQueue()->runStorage()->open($plan, 'A run made for a test', $this->container->get('datetime.time')->getCurrentTime());
  }

  /**
   * Returns a run's row as it stands in the database.
   *
   * @param int $id
   *   The run's ID.
   *
   * @return array<string, mixed>
   *   The columns of the row.
   */
  protected function runRow(int $id): array {
    return (array) $this->database()->select('oda_import_run', 'r')->fields('r')->condition('id', $id)->execute()?->fetchAssoc();
  }

  /**
   * Returns a queue payload rewritten so that it is due now.
   *
   * A task queued as a later attempt carries the time it may run at, and the
   * worker holds it back until then. A test cannot wait for that, so it asks
   * for the same task, due at once.
   *
   * @param string $payload
   *   What the queue holds.
   */
  protected function dueNow(string $payload): string {
    $codec = $this->container->get('oda_import.task_codec');
    $task = $codec->decode($payload);

    return $codec->encode($task->nextAttempt($task->attempt, 0));
  }

  /**
   * Returns the run as it stands in the database now, not as it was loaded.
   *
   * @param int $id
   *   The run's ID.
   */
  protected function freshRun(int $id): ImportRun {
    $storage = $this->importQueue()->runStorage();
    $storage->resetCache([$id]);
    $run = $storage->load($id);
    $this->assertInstanceOf(ImportRun::class, $run);
    return $run;
  }

  /**
   * Claims the next item of the import queue, failing if there is none.
   *
   * @param int|null $lease
   *   How long to claim it for, or NULL for the default.
   */
  protected function claimItem(?int $lease = NULL): object {
    $queue = $this->importQueue()->queue();
    $item = $lease === NULL ? $queue->claimItem() : $queue->claimItem($lease);
    $this->assertIsObject($item, 'The queue has an item.');
    return $item;
  }

  /**
   * Returns the payload of a queue item.
   *
   * @param object $item
   *   An item, as the queue gave it.
   */
  protected function payloadOf(object $item): string {
    $values = get_object_vars($item);
    $this->assertArrayHasKey('data', $values);
    $this->assertIsString($values['data'], 'An item holds text.');
    return $values['data'];
  }

}
