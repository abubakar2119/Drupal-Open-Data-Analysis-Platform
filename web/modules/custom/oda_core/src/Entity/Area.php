<?php

declare(strict_types=1);

namespace Drupal\oda_core\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\oda_core\OdaAccessControlHandler;
use Drupal\oda_core\OdaStorageSchema;
use Drupal\views\EntityViewsData;

/**
 * A place that data describes: a country or an aggregate such as a region.
 *
 * Deliberately lightweight: no revisions, no translations, no bundles and no
 * UUID. Rows are created by importers, not edited by hand.
 */
#[ContentEntityType(
  id: 'oda_area',
  label: new TranslatableMarkup('Area'),
  label_collection: new TranslatableMarkup('Areas'),
  label_singular: new TranslatableMarkup('area'),
  label_plural: new TranslatableMarkup('areas'),
  label_count: [
    'singular' => '@count area',
    'plural' => '@count areas',
  ],
  entity_keys: [
    'id' => 'id',
    'label' => 'name',
  ],
  handlers: [
    'access' => OdaAccessControlHandler::class,
    'storage_schema' => OdaStorageSchema::class,
    'views_data' => EntityViewsData::class,
  ],
  admin_permission: 'administer oda data',
  base_table: 'oda_area',
)]
class Area extends ContentEntityBase {

  /**
   * Value of the "type" field for a single country or territory.
   */
  public const TYPE_COUNTRY = 'country';

  /**
   * Value of the "type" field for a group of countries (World, Euro area...).
   */
  public const TYPE_AGGREGATE = 'aggregate';

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['code'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Code'))
      ->setDescription(new TranslatableMarkup('Stable machine code of the area, for example an ISO 3166-1 alpha-3 country code such as BRA.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 16)
      ->addConstraint('UniqueField');

    $fields['name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Name'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 255);

    $fields['type'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('Type'))
      ->setDescription(new TranslatableMarkup('A country, or an aggregate region that groups several countries. Charts should not mix the two by accident.'))
      ->setRequired(TRUE)
      ->setDefaultValue(self::TYPE_COUNTRY)
      ->setSetting('allowed_values', [
        self::TYPE_COUNTRY => 'Country',
        self::TYPE_AGGREGATE => 'Aggregate region',
      ]);

    return $fields;
  }

}
