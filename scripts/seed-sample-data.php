<?php

/**
 * @file
 * Loads the bundled World Bank sample data into the site.
 *
 * This is a development helper that exists until the real importer (the
 * oda_import module) is built. It reads a small static file of real World Bank
 * values, so it needs no internet connection, and it writes them through the
 * same bulk method the importer will use: ObservationStorage::upsertMultiple().
 * Running it twice therefore changes nothing.
 *
 * Usage:
 *
 * @code
 * ddev dr php:script ../scripts/seed-sample-data.php
 * @endcode
 *
 * The path starts with "../" because "dr php:script" resolves paths from the
 * web root (web/), not from the project root.
 */

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\oda_core\ObservationStorage;

$path = dirname(__DIR__) . '/web/modules/custom/oda_core/tests/fixtures/worldbank-sample.json';
$fixture = json_decode(file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);

$entity_type_manager = \Drupal::entityTypeManager();

/**
 * Finds the entity matching $properties, or creates it, and sets its values.
 *
 * @param \Drupal\Core\Entity\EntityStorageInterface $storage
 *   The storage of the entity type.
 * @param array $keys
 *   Values that identify the entity, for example ['code' => 'BRA'].
 * @param array $values
 *   The other values to set.
 *
 * @return int
 *   The entity ID.
 */
function oda_seed_find_or_create(EntityStorageInterface $storage, array $keys, array $values): int {
  $entities = $storage->loadByProperties($keys);
  $entity = $entities ? reset($entities) : $storage->create($keys);
  assert($entity instanceof ContentEntityInterface);
  foreach ($values as $field => $value) {
    $entity->set($field, $value);
  }
  $entity->save();
  return (int) $entity->id();
}

$area_ids = [];
foreach ($fixture['areas'] as $area) {
  $area_ids[$area['code']] = oda_seed_find_or_create(
    $entity_type_manager->getStorage('oda_area'),
    ['code' => $area['code']],
    ['name' => $area['name'], 'type' => $area['type']],
  );
}

$indicator_ids = [];
foreach ($fixture['indicators'] as $indicator) {
  $indicator_ids[$indicator['code']] = oda_seed_find_or_create(
    $entity_type_manager->getStorage('oda_indicator'),
    ['provider' => $indicator['provider'], 'code' => $indicator['code']],
    [
      'name' => $indicator['name'],
      'description' => $indicator['description'],
      'source' => $indicator['source'],
    ],
  );
}

$rows = [];
foreach ($fixture['observations'] as $observation) {
  $rows[] = [
    'indicator' => $indicator_ids[$observation['indicator']],
    'area' => $area_ids[$observation['area']],
    'period' => $observation['period'],
    'value' => $observation['value'],
    'obs_status' => $observation['obs_status'],
  ];
}

$storage = $entity_type_manager->getStorage('oda_observation');
assert($storage instanceof ObservationStorage);
$processed = $storage->upsertMultiple($rows);

echo sprintf(
  "Processed %d observations. The site now holds %d areas, %d indicators and %d observations.\n",
  $processed,
  $entity_type_manager->getStorage('oda_area')->getQuery()->accessCheck(FALSE)->count()->execute(),
  $entity_type_manager->getStorage('oda_indicator')->getQuery()->accessCheck(FALSE)->count()->execute(),
  $storage->getQuery()->accessCheck(FALSE)->count()->execute(),
);
