<?php

declare(strict_types=1);

namespace Drupal\oda_core\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\oda_core\ObservationStorage;
use Drupal\oda_core\ObservationViewsData;
use Drupal\oda_core\OdaAccessControlHandler;
use Drupal\oda_core\OdaStorageSchema;

/**
 * One measured value: an indicator, for an area, in a period.
 *
 * This is the high-volume entity (hundreds of thousands of rows), so it is as
 * small as possible: no revisions, translations, UUID or bundles, and no entity
 * caching. Rows are written in bulk through
 * \Drupal\oda_core\ObservationStorage::upsertMultiple() rather than one entity
 * at a time. Each combination of indicator, area and period exists only once.
 */
#[ContentEntityType(
  id: 'oda_observation',
  label: new TranslatableMarkup('Observation'),
  label_collection: new TranslatableMarkup('Observations'),
  label_singular: new TranslatableMarkup('observation'),
  label_plural: new TranslatableMarkup('observations'),
  label_count: [
    'singular' => '@count observation',
    'plural' => '@count observations',
  ],
  entity_keys: [
    'id' => 'id',
  ],
  handlers: [
    'storage' => ObservationStorage::class,
    'access' => OdaAccessControlHandler::class,
    'storage_schema' => OdaStorageSchema::class,
    'views_data' => ObservationViewsData::class,
  ],
  admin_permission: 'administer oda data',
  base_table: 'oda_observation',
  // Keep memory and cache tables small when loading or writing many rows.
  static_cache: FALSE,
  persistent_cache: FALSE,
  render_cache: FALSE,
)]
class Observation extends ContentEntityBase {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['indicator'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Indicator'))
      ->setSetting('target_type', 'oda_indicator')
      ->setRequired(TRUE);

    $fields['area'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Area'))
      ->setSetting('target_type', 'oda_area')
      ->setRequired(TRUE);

    // Text rather than a number or date so that yearly ("2022"), quarterly
    // ("2022Q1") and monthly ("2022M01") data can live side by side, and so
    // that sorting the text sorts the time line within one frequency.
    $fields['period'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Period'))
      ->setDescription(new TranslatableMarkup('The time period, for example 2022, 2022Q1 or 2022M01.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 16);

    // Not required: sources publish "no data" for some area and period
    // combinations, and a missing value is different from a zero.
    $fields['value'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Value'))
      ->setDescription(new TranslatableMarkup('The measured number, or empty when the source has no data for this period.'));

    $fields['obs_status'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Observation status'))
      ->setDescription(new TranslatableMarkup("The provider's quality flag for the value (for example an estimate), or empty."))
      ->setSetting('max_length', 32);

    $fields['fetched'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Fetched'))
      ->setDescription(new TranslatableMarkup('When this value was last retrieved from the provider.'))
      ->setRequired(TRUE);

    return $fields;
  }

}
