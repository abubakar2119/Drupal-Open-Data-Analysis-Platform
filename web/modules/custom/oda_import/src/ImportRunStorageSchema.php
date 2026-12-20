<?php

declare(strict_types=1);

namespace Drupal\oda_import;

use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\Sql\SqlContentEntityStorageSchema;

/**
 * Adds the keys and indexes an import run relies on.
 *
 * Drupal makes the columns from the base field definitions. Three things it
 * does not do are needed here:
 *
 * - A unique key on "open_key", which is what stops the same work from being
 *   imported twice at once. The column is empty for a run that has closed, and
 *   every database Drupal supports allows any number of empty values in a
 *   unique key, so the rule only binds runs that are open.
 * - An index for finding what is running and what has been left behind.
 * - NOT NULL on the columns the entity marks as required, which Drupal only
 *   does for entity keys. Without it a required column could hold nothing, and
 *   a run with no status or no total could not be reasoned about.
 */
class ImportRunStorageSchema extends SqlContentEntityStorageSchema {

  /**
   * The required columns that must not be empty.
   */
  protected const NOT_NULL_FIELDS = [
    'provider',
    'status',
    'scope',
    'started',
    'changed',
    'requests_total',
    'requests_done',
    'requests_failed',
    'rows_written',
    'rows_unresolved',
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

    // Only one open run for one piece of work.
    $schema[$table]['unique keys'] += [
      'oda_import_run__open_key' => ['open_key'],
    ];
    $schema[$table]['indexes'] += [
      // "What is running, and what has sat still for too long".
      'oda_import_run__status_changed' => ['status', 'changed'],
      // "What has this provider imported, most recent first".
      'oda_import_run__provider_started' => ['provider', 'started'],
    ];

    // Drupal gives a list field an index of its own. The index on status and
    // time above has status as its first column and does the same job, so this
    // one only slows every write, as the extra indexes of observations did.
    unset($schema[$table]['indexes']['oda_import_run_field__status__value']);

    foreach (self::NOT_NULL_FIELDS as $field) {
      if (isset($schema[$table]['fields'][$field])) {
        $schema[$table]['fields'][$field]['not null'] = TRUE;
      }
    }

    return $schema;
  }

}
