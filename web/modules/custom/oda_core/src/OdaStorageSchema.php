<?php

declare(strict_types=1);

namespace Drupal\oda_core;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;
use Drupal\Core\Field\FieldStorageDefinitionInterface;

/**
 * Adds the unique keys, indexes and column types the ODA entities rely on.
 *
 * Drupal creates the table columns from the base field definitions. This class
 * adjusts the result where the defaults are not good enough:
 * - Natural-key uniqueness, so that duplicate rows are impossible even if the
 *   application code has a bug.
 * - Indexes for the read patterns used by charts and tables.
 * - NOT NULL on every required column. Drupal only does this for entity keys
 *   (it has an open @todo for the rest). Without it, a NULL in a unique key
 *   column would never count as a duplicate, because databases treat each NULL
 *   as different from every other NULL, so the guarantee would have a hole for
 *   anything that writes to the table directly.
 * - A double-precision column for observation values. Drupal's default "float"
 *   field maps to a single-precision FLOAT, which keeps only about 7 digits
 *   and would corrupt values such as a 13-digit GDP figure.
 */
class OdaStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * The required columns, per entity type, that must not be NULL.
   *
   * These match the fields marked as required in the entity classes. The
   * optional fields (description, source, value, obs_status) stay nullable: a
   * missing value is meaningful and is not the same as zero.
   */
  protected const NOT_NULL_FIELDS = [
    'oda_area' => ['code', 'name', 'type'],
    'oda_indicator' => ['provider', 'code', 'name'],
    'oda_observation' => ['indicator', 'area', 'period', 'fetched'],
  ];

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The schema, keyed by table.
   */
  protected function getEntitySchema(ContentEntityTypeInterface $entity_type, $reset = FALSE): array {
    $schema = parent::getEntitySchema($entity_type, $reset);
    $table = $this->storage->getBaseTable();

    switch ($entity_type->id()) {
      case 'oda_area':
        // The "type" column already gets an index from its field definition.
        $schema[$table]['unique keys'] += [
          'oda_area__code' => ['code'],
        ];
        break;

      case 'oda_indicator':
        // The same indicator code may exist in two different providers.
        $schema[$table]['unique keys'] += [
          'oda_indicator__provider_code' => ['provider', 'code'],
        ];
        break;

      case 'oda_observation':
        // One value per indicator, area and period. This is also what the bulk
        // upsert uses to decide between inserting and updating a row. Its
        // leftmost columns serve "one indicator for some areas" lookups.
        $schema[$table]['unique keys'] += [
          'oda_observation__natural_key' => ['indicator', 'area', 'period'],
        ];
        $schema[$table]['indexes'] += [
          // "All areas for one indicator in one period" (rankings, maps).
          'oda_observation__indicator_period' => ['indicator', 'period'],
          // "Everything we know about one area over time".
          'oda_observation__area_period' => ['area', 'period'],
        ];
        break;
    }

    return $schema;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The schema of the field's columns.
   */
  protected function getSharedTableFieldSchema(FieldStorageDefinitionInterface $storage_definition, $table_name, array $column_mapping): array {
    $schema = parent::getSharedTableFieldSchema($storage_definition, $table_name, $column_mapping);

    $entity_type_id = $storage_definition->getTargetEntityTypeId();
    $name = $storage_definition->getName();

    if (in_array($name, self::NOT_NULL_FIELDS[$entity_type_id] ?? [], TRUE)) {
      foreach (array_keys($schema['fields']) as $column) {
        $schema['fields'][$column]['not null'] = TRUE;
      }
    }

    if ($entity_type_id !== 'oda_observation') {
      return $schema;
    }

    if ($name === 'value') {
      // 'big' maps to DOUBLE on MySQL and MariaDB (and to double precision on
      // PostgreSQL), instead of the single-precision default.
      $schema['fields']['value']['size'] = 'big';
    }
    elseif ($name === 'indicator' || $name === 'area') {
      // Drupal indexes every entity reference column on its own. Here that
      // index is redundant: the composite indexes in getEntitySchema() already
      // start with these columns, and every extra index slows down bulk
      // writes on the table that will hold the most rows.
      unset($schema['indexes']);
    }

    return $schema;
  }

}
