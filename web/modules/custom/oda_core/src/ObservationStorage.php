<?php

declare(strict_types=1);

namespace Drupal\oda_core;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Storage for observations, with efficient and repeatable bulk writes.
 *
 * Saving observations one entity at a time costs several queries and several
 * hooks per row, which is far too slow for an import of tens of thousands of
 * rows. upsertMultiple() writes many rows with one query per chunk instead.
 * "Upsert" means: insert the row if it is new, otherwise update the existing
 * row. Running the same import twice therefore changes nothing and never
 * creates a duplicate.
 */
class ObservationStorage extends SqlContentEntityStorage {

  /**
   * Rows written per database query.
   *
   * Six columns per row, so a chunk stays far below the database limit on
   * placeholders per statement.
   */
  public const DEFAULT_CHUNK_SIZE = 1000;

  /**
   * The columns that identify an observation: one value per combination.
   */
  protected const NATURAL_KEY = ['indicator', 'area', 'period'];

  /**
   * The columns written by an upsert, in the order values are supplied.
   */
  protected const COLUMNS = ['indicator', 'area', 'period', 'value', 'obs_status', 'fetched'];

  /**
   * The time service.
   */
  protected TimeInterface $time;

  /**
   * The cache tags invalidator.
   */
  protected CacheTagsInvalidatorInterface $cacheTagsInvalidator;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->time = $container->get('datetime.time');
    $instance->cacheTagsInvalidator = $container->get('cache_tags.invalidator');
    return $instance;
  }

  /**
   * Inserts or updates many observations in one go.
   *
   * Each row is an array with these keys:
   * - indicator: ID of an existing oda_indicator entity.
   * - area: ID of an existing oda_area entity.
   * - period: The period text, for example "2022", at most 16 characters.
   * - value: A finite number, or NULL when the source has no data.
   * - obs_status: (optional) The provider's quality flag, at most 32
   *   characters. Defaults to an empty string.
   * - fetched: (optional) Unix timestamp of retrieval. Defaults to now.
   *
   * A row whose indicator, area and period already exist updates that row.
   * If the same combination appears twice in $rows, the later row wins. All
   * rows are written in one database transaction: either all of them are
   * stored or, if anything fails, none are.
   *
   * The caller must pass IDs of entities that exist. Drupal does not create
   * database foreign keys, so this method does not check them (checking each
   * row would defeat the purpose of a bulk write).
   *
   * @param array<int, array<string, mixed>> $rows
   *   The rows to write.
   * @param int $chunk_size
   *   Rows per database query.
   *
   * @return int
   *   The number of rows processed (inserted or updated).
   *
   * @throws \InvalidArgumentException
   *   If a row is invalid. Nothing is written in that case.
   */
  public function upsertMultiple(array $rows, int $chunk_size = self::DEFAULT_CHUNK_SIZE): int {
    if ($chunk_size < 1) {
      throw new \InvalidArgumentException('The chunk size must be at least 1.');
    }
    if ($rows === []) {
      return 0;
    }

    // Validate everything first so a bad row cannot cause a partial write.
    $now = $this->time->getRequestTime();
    $records = [];
    foreach (array_values($rows) as $index => $row) {
      $records[] = $this->prepareRecord($row, $index, $now);
    }

    $transaction = $this->database->startTransaction();
    try {
      foreach (array_chunk($records, $chunk_size) as $chunk) {
        $query = $this->database->upsert($this->getBaseTable())
          ->key(self::NATURAL_KEY)
          ->fields(self::COLUMNS);
        foreach ($chunk as $record) {
          $query->values($record);
        }
        $query->execute();
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    $transaction->commitOrRelease();

    // Bulk writes bypass entity save hooks, so tell Drupal's caches ourselves
    // that lists of observations (views, charts) are out of date.
    $this->resetCache();
    $this->cacheTagsInvalidator->invalidateTags($this->entityType->getListCacheTags());

    return count($records);
  }

  /**
   * Validates one row and converts it to the column order used for writing.
   *
   * @param mixed $row
   *   The row as supplied by the caller.
   * @param int $index
   *   The position of the row, used in error messages.
   * @param int $now
   *   The default fetch timestamp.
   *
   * @return array<int, int|float|string|null>
   *   The values, in the order of self::COLUMNS.
   */
  protected function prepareRecord(mixed $row, int $index, int $now): array {
    if (!is_array($row)) {
      throw new \InvalidArgumentException("Row $index must be an array.");
    }

    $ids = [];
    foreach (['indicator', 'area'] as $key) {
      $id = $row[$key] ?? NULL;
      if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int) $id < 1) {
        throw new \InvalidArgumentException("Row $index: '$key' must be the ID of an existing entity.");
      }
      $ids[$key] = (int) $id;
    }

    $period = $row['period'] ?? NULL;
    if (!is_string($period) || $period === '' || mb_strlen($period) > 16) {
      throw new \InvalidArgumentException("Row $index: 'period' must be a non-empty string of at most 16 characters.");
    }

    $value = $row['value'] ?? NULL;
    if ($value !== NULL) {
      if (!is_numeric($value) || !is_finite((float) $value)) {
        throw new \InvalidArgumentException("Row $index: 'value' must be a finite number or NULL.");
      }
      $value = (float) $value;
    }

    $status = $row['obs_status'] ?? '';
    if (!is_string($status) || mb_strlen($status) > 32) {
      throw new \InvalidArgumentException("Row $index: 'obs_status' must be a string of at most 32 characters.");
    }

    $fetched = $row['fetched'] ?? $now;
    if (!is_int($fetched)) {
      throw new \InvalidArgumentException("Row $index: 'fetched' must be a Unix timestamp.");
    }

    return [$ids['indicator'], $ids['area'], $period, $value, $status, $fetched];
  }

}
