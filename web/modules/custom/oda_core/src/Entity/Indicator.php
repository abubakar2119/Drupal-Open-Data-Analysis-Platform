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
 * A measured quantity that is tracked over time, such as "Population, total".
 *
 * Deliberately lightweight: no revisions, no translations, no bundles and no
 * UUID. Rows are created by importers, not edited by hand.
 */
#[ContentEntityType(
  id: 'oda_indicator',
  label: new TranslatableMarkup('Indicator'),
  label_collection: new TranslatableMarkup('Indicators'),
  label_singular: new TranslatableMarkup('indicator'),
  label_plural: new TranslatableMarkup('indicators'),
  label_count: [
    'singular' => '@count indicator',
    'plural' => '@count indicators',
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
  base_table: 'oda_indicator',
)]
class Indicator extends ContentEntityBase {

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['provider'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Provider'))
      ->setDescription(new TranslatableMarkup('Machine name of the data provider the indicator comes from, for example "worldbank". The same code may exist at two providers, so the code is only unique per provider.'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 32);

    $fields['code'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Code'))
      ->setDescription(new TranslatableMarkup("The provider's own identifier, for example SP.POP.TOTL."))
      ->setRequired(TRUE)
      ->setSetting('max_length', 128);

    $fields['name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Name'))
      ->setRequired(TRUE)
      ->setSetting('max_length', 512);

    $fields['description'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Description'))
      ->setDescription(new TranslatableMarkup('Plain-text definition of the indicator. Treat as untrusted text: it comes from an external source.'));

    $fields['source'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Source'))
      ->setDescription(new TranslatableMarkup('Name of the dataset the provider publishes this indicator in, for example "World Development Indicators". Used for attribution.'))
      ->setSetting('max_length', 255);

    return $fields;
  }

}
