<?php

declare(strict_types=1);

namespace Drupal\oda_import\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\oda_import\ImportRunStorage;
use Drupal\oda_import\ImportRunStorageSchema;
use Drupal\oda_import\Run\RunStatus;

/**
 * One import of observations: when it ran, for what, and how it ended.
 *
 * A run is made when a plan is queued, and one queue item is made for each of
 * the plan's requests. The run row holds no copy of the plan: an item carries
 * the plan, because placing a row needs it, and the run only needs to know how
 * many requests there are and what became of them.
 *
 * What became of each request is kept in its own table (oda_import_run_request,
 * one row per request, unique by run and request number), and the run's status
 * is worked out from those rows when the last one arrives. That is what makes a
 * crash harmless: a queue item that is run a second time writes the same record
 * again, the unique key refuses it, and nothing is counted twice.
 *
 * The counters on the run are the numbers as they stood when it closed, taken
 * from those records. While a run is open they are zero, and
 * ImportRunStorage::progress() answers how far it has got.
 *
 * Deliberately lightweight, like the entities of oda_core: no revisions, no
 * translations, no bundles and no UUID. Rows are written by the importer, not
 * edited by hand.
 */
#[ContentEntityType(
  id: 'oda_import_run',
  label: new TranslatableMarkup('Import run'),
  label_collection: new TranslatableMarkup('Import runs'),
  label_singular: new TranslatableMarkup('import run'),
  label_plural: new TranslatableMarkup('import runs'),
  label_count: [
    'singular' => '@count import run',
    'plural' => '@count import runs',
  ],
  entity_keys: [
    'id' => 'id',
    'label' => 'scope',
  ],
  handlers: [
    'storage' => ImportRunStorage::class,
    'storage_schema' => ImportRunStorageSchema::class,
  ],
  admin_permission: 'administer oda data',
  base_table: 'oda_import_run',
)]
class ImportRun extends ContentEntityBase {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['provider'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Provider'))
      ->setDescription(new TranslatableMarkup('The ID of the data provider plugin the run imported from.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 32);

    $fields['status'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Status'))
      ->setDescription(new TranslatableMarkup('Whether the run is still going, and how it ended. Worked out from the record of each request, never counted up as the run goes.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 32)
      ->setSetting('allowed_values', self::statusLabels())
      ->setDefaultValue(RunStatus::Running->value);

    $fields['scope'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Scope'))
      ->setDescription(new TranslatableMarkup('What the run covers, written for a person to read. It is not the plan, and it is not what tells two runs apart.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255);

    $fields['open_key'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Open key'))
      ->setDescription(new TranslatableMarkup('Names the work this run covers while it is open, so that the same work cannot be imported twice at once. It is a digest of the provider and of every request, and it is emptied when the run closes. The database allows any number of empty ones, so only one open run per piece of work can exist.'))
      ->setRequired(FALSE)
      ->setSetting('max_length', 64);

    $fields['started'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Started'))
      ->setDescription(new TranslatableMarkup('When the run was made and its requests were queued.'))
      ->setRequired(TRUE);

    $fields['changed'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Last progress'))
      ->setDescription(new TranslatableMarkup('When one of the run’s requests last reported back. A run that sits still for longer than its retries could take has been abandoned.'))
      ->setRequired(TRUE);

    $fields['finished'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Finished'))
      ->setDescription(new TranslatableMarkup('When the run closed, and empty while it is open. Every change to a run requires it to be empty, which is what stops a closed run from being changed.'))
      ->setRequired(FALSE);

    $fields['requests_total'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Requests'))
      ->setDescription(new TranslatableMarkup('How many requests the plan held. Written once, when the run was made.'))
      ->setRequired(TRUE)
      ->setSetting('unsigned', TRUE)
      ->setDefaultValue(0);

    $counters = [
      'requests_done' => new TranslatableMarkup('Requests finished'),
      'requests_failed' => new TranslatableMarkup('Requests failed'),
      'rows_written' => new TranslatableMarkup('Observations written'),
      'rows_unresolved' => new TranslatableMarkup('Rows that could not be placed'),
    ];
    foreach ($counters as $name => $label) {
      $fields[$name] = BaseFieldDefinition::create('integer')
        ->setLabel($label)
        ->setDescription(new TranslatableMarkup('Counted from the record of each request when the run closed. Zero while the run is open: ask the storage for the progress of an open run.'))
        ->setRequired(TRUE)
        ->setSetting('unsigned', TRUE)
        ->setDefaultValue(0);
    }

    $fields['last_error'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Last failure'))
      ->setDescription(new TranslatableMarkup('Why the last request that failed could not be imported, so that a failure can be understood without reading the log.'))
      ->setRequired(FALSE)
      ->setSetting('max_length', 255);

    return $fields;
  }

  /**
   * Returns the status of the run.
   */
  public function status(): RunStatus {
    $value = $this->get('status')->value;

    return RunStatus::from(is_string($value) ? $value : RunStatus::Running->value);
  }

  /**
   * Returns the statuses a run may have, for the field definition.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   The label of each status, keyed by its stored value.
   */
  private static function statusLabels(): array {
    return [
      RunStatus::Running->value => new TranslatableMarkup('Running'),
      RunStatus::Completed->value => new TranslatableMarkup('Completed'),
      RunStatus::Partial->value => new TranslatableMarkup('Partly imported'),
      RunStatus::Failed->value => new TranslatableMarkup('Failed'),
      RunStatus::Abandoned->value => new TranslatableMarkup('Abandoned'),
    ];
  }

}
