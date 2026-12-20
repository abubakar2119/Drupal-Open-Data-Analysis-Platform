<?php

declare(strict_types=1);

namespace Drupal\oda_import\Run;

use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\oda_core\DataProviderManager;
use Drupal\oda_core\Exception\DataProviderException;
use Drupal\oda_core\Mapping\EntityIdMapperInterface;
use Drupal\oda_core\Mapping\MappingResult;
use Drupal\oda_core\Metadata\MetadataAwareProviderInterface;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\ObservationStorage;
use Drupal\oda_import\Queue\ImportTask;

/**
 * Runs one request of an import plan: fetches, places and stores the rows.
 *
 * It knows no provider. A provider is found by the ID the plan names, asked for
 * its data through the neutral contract, and asked to put that data in the
 * platform's shape with the plan's own metadata description. Which codes a
 * source uses, and how a row of it is read, stay inside that provider's module.
 *
 * What it is careful about:
 * - **The entity IDs are looked up again, in bulk, just before writing.** The
 *   plan's IDs were true when it was made. Nothing stops an area from being
 *   deleted in between, and the database has no foreign keys, so writing a
 *   stale ID would make an observation that points at nothing. Two queries per
 *   request answer it for every code at once.
 * - **A row that cannot be placed is reported, never dropped quietly.**
 * - **Writing goes through ObservationStorage::upsertMultiple()**, with its
 *   validation, its one transaction and its cache invalidation untouched. So
 *   running the same request twice stores the same thing twice and changes
 *   nothing.
 * - **Nothing is written unless every page was fetched.** A request that fails
 *   half way is retried whole, which costs a fetch and keeps the write in one
 *   piece.
 */
final class ObservationImporter {

  /**
   * The most pages one request may read, so a run cannot go on for ever.
   */
  public const MAX_PAGES = 50;

  /**
   * Constructs the importer.
   *
   * @param \Drupal\oda_core\DataProviderManager $providers
   *   Finds a provider by ID.
   * @param \Drupal\oda_core\Mapping\EntityIdMapperInterface $mapper
   *   Says which stored entity a code means. It only reads.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Gives the observation storage.
   * @param \Drupal\Core\Database\Connection $database
   *   Used to count the rows before and after a write, so that new rows can be
   *   told from updated ones.
   */
  public function __construct(
    private readonly DataProviderManager $providers,
    private readonly EntityIdMapperInterface $mapper,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly Connection $database,
  ) {}

  /**
   * Runs one task and says what it did.
   *
   * It throws nothing for a failure of the source or of the data: the outcome
   * says whether the request may be tried again. That is what lets the caller
   * decide what the queue should do with the item.
   *
   * @param \Drupal\oda_import\Queue\ImportTask $task
   *   The task, as the codec restored it.
   *
   * @return \Drupal\oda_import\Run\ImportOutcome
   *   What happened, in numbers.
   */
  public function run(ImportTask $task): ImportOutcome {
    $plan = $task->plan;
    $provider_id = $plan->provider;
    $request = $task->request();
    if ($request === NULL) {
      return ImportOutcome::failure(OutcomeStatus::Failed, $provider_id, $task->taskId, $task->attempt, sprintf('The plan has no request %d.', $task->requestIndex));
    }

    try {
      $provider = $this->providers->createInstance($provider_id);
    }
    catch (PluginException $e) {
      return ImportOutcome::failure(OutcomeStatus::Failed, $provider_id, $task->taskId, $task->attempt, sprintf('The provider "%s" does not exist: %s', $provider_id, $e->getMessage()));
    }
    if (!$provider instanceof MetadataAwareProviderInterface) {
      return ImportOutcome::failure(OutcomeStatus::Failed, $provider_id, $task->taskId, $task->attempt, sprintf('The provider "%s" cannot place observations with a metadata description.', $provider_id));
    }

    // Fetch every page first. Nothing is stored before all of it is in hand.
    $rows = [];
    $warnings = [];
    $pages = 0;
    $announced = 0;
    $page = max(1, $request->page);
    while (TRUE) {
      try {
        $response = $provider->fetch($this->pageOf($request, $page));
      }
      catch (DataProviderException $e) {
        $status = $e->isRetryable() ? OutcomeStatus::Retry : OutcomeStatus::Failed;
        return ImportOutcome::failure($status, $provider_id, $task->taskId, $task->attempt, sprintf('Page %d could not be fetched: %s', $page, $e->getMessage()));
      }

      try {
        $result = $provider->normalizeWithMetadata($response, $plan->metadata);
      }
      catch (\LogicException $e) {
        // The provider refused the description, which is a fault in the plan
        // or in the provider, not something a second try would mend.
        return ImportOutcome::failure(OutcomeStatus::Failed, $provider_id, $task->taskId, $task->attempt, sprintf('The provider could not use the plan: %s', $e->getMessage()));
      }
      if ($result->kind !== DataKind::Observations) {
        return ImportOutcome::failure(OutcomeStatus::Failed, $provider_id, $task->taskId, $task->attempt, sprintf('The provider answered with %s instead of observations.', $result->kind->value));
      }

      $pages++;
      if ($pages === 1) {
        // What the source says the whole request holds. Counting the rows of
        // the payload itself would mean reading the provider's own format.
        $announced = $result->pagination->total;
      }
      foreach ($result->observations as $row) {
        $rows[] = $row;
      }
      foreach ($result->warnings as $warning) {
        $warnings[] = $warning;
      }

      if (!$result->pagination->hasNextPage()) {
        break;
      }
      if ($pages >= self::MAX_PAGES) {
        return ImportOutcome::failure(OutcomeStatus::Failed, $provider_id, $task->taskId, $task->attempt, sprintf('The answer has more than the %d pages that one request may read.', self::MAX_PAGES));
      }
      $page++;
    }

    return $this->store($task, $rows, $pages, $announced, array_values(array_unique($warnings)));
  }

  /**
   * Places the rows on entities and writes them.
   *
   * @param \Drupal\oda_import\Queue\ImportTask $task
   *   The task.
   * @param list<array{indicator: string, area: string, period: string, value: int|float|null, obs_status: string, fetched: int}> $rows
   *   The rows the provider produced, over all pages.
   * @param int $pages
   *   How many pages were read.
   * @param int $announced
   *   How many rows the source said the request holds.
   * @param list<string> $warnings
   *   What the provider found odd.
   */
  private function store(ImportTask $task, array $rows, int $pages, int $announced, array $warnings): ImportOutcome {
    $provider_id = $task->plan->provider;
    $normalized = count($rows);
    if ($rows === []) {
      // A request a source has no data for is a good answer, not a fault.
      return new ImportOutcome(
        OutcomeStatus::NothingToImport,
        $provider_id,
        $task->taskId,
        $task->attempt,
        $pages,
        $announced,
        0,
        warnings: $warnings,
      );
    }

    // Two queries, whatever the number of rows: one for the areas and one for
    // the indicators of this batch.
    $areas = $this->mapper->mapAreas($this->codesOf($rows, 'area'));
    $indicators = $this->mapper->mapIndicators($provider_id, $this->codesOf($rows, 'indicator'));

    $records = [];
    $unresolved = 0;
    $problems = [];
    $reported = [];
    foreach ($rows as $row) {
      $area = $areas->id($row['area']);
      $indicator = $indicators->id($row['indicator']);
      if ($area === NULL || $indicator === NULL) {
        $unresolved++;
        $both = [
          ['area', $row['area'], $areas, $area],
          ['indicator', $row['indicator'], $indicators, $indicator],
        ];
        foreach ($both as [$kind, $code, $map, $id]) {
          if ($id === NULL && !isset($reported["$kind:$code"])) {
            $reported["$kind:$code"] = TRUE;
            $problems[] = $this->whyUnresolved($kind, $code, $map);
          }
        }
        continue;
      }
      $records[] = [
        'indicator' => $indicator,
        'area' => $area,
        'period' => $row['period'],
        'value' => $row['value'],
        'obs_status' => $row['obs_status'],
        'fetched' => $row['fetched'],
      ];
    }

    if ($records === []) {
      return new ImportOutcome(
        OutcomeStatus::PartiallyImported,
        $provider_id,
        $task->taskId,
        $task->attempt,
        $pages,
        $announced,
        $normalized,
        0,
        0,
        0,
        $unresolved,
        $problems,
        $warnings,
      );
    }

    $storage = $this->entityTypeManager->getStorage('oda_observation');
    if (!$storage instanceof ObservationStorage) {
      throw new \LogicException('Observations are stored by ObservationStorage, which bulk writes need.');
    }

    // Counting before and after is how a new row is told from one that was
    // already stored, and it is two queries whatever the number of rows. The
    // counts are inside the same guard as the write: a database that cannot be
    // counted cannot be written either, and neither may escape as an exception,
    // because an exception out of a worker leaves the item in the queue to be
    // run again without end.
    try {
      $before = $this->storedRows();
      $written = $storage->upsertMultiple($records);
      $inserted = max(0, $this->storedRows() - $before);
    }
    catch (\InvalidArgumentException $e) {
      // A row the storage refuses is a fault in the data, and nothing was
      // written. Asking the source again would bring the same row back.
      return ImportOutcome::failure(OutcomeStatus::Failed, $provider_id, $task->taskId, $task->attempt, sprintf('A row cannot be stored, so none was: %s', $e->getMessage()));
    }
    catch (\Throwable $e) {
      // The write itself failed and was rolled back. A database may be busy or
      // locked for a moment, so this is worth another go; the write is
      // repeatable, so nothing is counted twice.
      return ImportOutcome::failure(OutcomeStatus::Retry, $provider_id, $task->taskId, $task->attempt, sprintf('The rows could not be written, and none was: %s', $e->getMessage()));
    }

    return new ImportOutcome(
      $unresolved > 0 ? OutcomeStatus::PartiallyImported : OutcomeStatus::Imported,
      $provider_id,
      $task->taskId,
      $task->attempt,
      $pages,
      $announced,
      $normalized,
      $written,
      $inserted,
      max(0, $written - $inserted),
      $unresolved,
      $problems,
      $warnings,
    );
  }

  /**
   * Returns the request for one page of the same scope.
   */
  private function pageOf(DataRequest $request, int $page): DataRequest {
    if ($page === $request->page) {
      return $request;
    }
    return new DataRequest(
      $request->kind,
      $request->areas,
      $request->indicators,
      $request->periodFrom,
      $request->periodTo,
      $page,
      $request->perPage,
      $request->options,
    );
  }

  /**
   * Returns the codes the rows use for areas or for indicators, each once.
   *
   * @param list<array{indicator: string, area: string, period: string, value: int|float|null, obs_status: string, fetched: int}> $rows
   *   The rows.
   * @param 'area'|'indicator' $key
   *   Which code to collect.
   *
   * @return list<string>
   *   The codes.
   */
  private function codesOf(array $rows, string $key): array {
    $codes = [];
    foreach ($rows as $row) {
      $codes[$row[$key]] = TRUE;
    }
    return array_keys($codes);
  }

  /**
   * Says why a code has no entity, in a sentence fit for a log.
   *
   * @param string $kind
   *   Either the word area or the word indicator.
   * @param string $code
   *   The code of the row.
   * @param \Drupal\oda_core\Mapping\MappingResult $map
   *   What the lookup found.
   */
  private function whyUnresolved(string $kind, string $code, MappingResult $map): string {
    $problem = $map->problem($code);
    $printable = preg_replace('/[^\x20-\x7E]/', '?', $code) ?? '';
    return sprintf(
      'The %s %s has no entity, so its rows were not stored: %s',
      $kind,
      strlen($printable) > 40 ? substr($printable, 0, 40) . '...' : $printable,
      $problem->message ?? 'the lookup found nothing for it.',
    );
  }

  /**
   * Returns how many observations are stored.
   */
  private function storedRows(): int {
    $result = $this->database->select('oda_observation', 'o')->countQuery()->execute();
    $count = $result === NULL ? 0 : $result->fetchField();
    return is_numeric($count) ? (int) $count : 0;
  }

}
