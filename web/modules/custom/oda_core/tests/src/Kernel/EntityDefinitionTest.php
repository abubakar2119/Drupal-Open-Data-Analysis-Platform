<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Entity\Indicator;
use Drupal\oda_core\Entity\Observation;
use Drupal\oda_core\ObservationStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the entity type and field definitions of oda_core.
 *
 * These are the "what did we promise" tests: the entity types stay lightweight
 * (no revisions, translations or UUIDs), and every field has the type and the
 * required flag documented in docs/data-model.md.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class EntityDefinitionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options'];

  /**
   * Tests the settings shared by all three entity types.
   */
  #[DataProvider('provideEntityTypes')]
  public function testEntityTypeIsLightweight(string $entity_type_id, string $class): void {
    $type = $this->container->get('entity_type.manager')->getDefinition($entity_type_id);

    $this->assertSame($class, $type->getClass());
    $this->assertSame($entity_type_id, $type->getBaseTable());
    $this->assertFalse($type->isRevisionable(), 'No revisions: there is no requirement for them.');
    $this->assertFalse($type->isTranslatable(), 'No translations: there is no requirement for them.');
    $this->assertNull($type->getDataTable(), 'Without translations there is only one table.');
    $this->assertSame('administer oda data', $type->getAdminPermission());
    $this->assertFalse($type->hasKey('bundle'), 'No bundles.');
    $this->assertFalse($type->hasKey('revision'));
    $this->assertFalse($type->hasKey('langcode'));
  }

  /**
   * Provides the entity types and their classes.
   */
  public static function provideEntityTypes(): \Iterator {
    yield 'area' => ['oda_area', Area::class];
    yield 'indicator' => ['oda_indicator', Indicator::class];
    yield 'observation' => ['oda_observation', Observation::class];
  }

  /**
   * Tests which entity types have a UUID and a label.
   */
  public function testKeys(): void {
    $manager = $this->container->get('entity_type.manager');

    // Areas and indicators are shown by name.
    $this->assertSame('name', $manager->getDefinition('oda_area')->getKey('label'));
    $this->assertSame('name', $manager->getDefinition('oda_indicator')->getKey('label'));

    // An observation is one row of a measurement, not a document: it has only
    // an ID. No UUID is stored for every one of hundreds of thousands of rows.
    $observation = $manager->getDefinition('oda_observation');
    $this->assertSame('id', $observation->getKey('id'));
    $this->assertFalse($observation->hasKey('uuid'));
    $this->assertFalse($observation->hasKey('label'));
  }

  /**
   * Tests that observations avoid entity caches and use the bulk storage.
   */
  public function testObservationHandlersAndCaching(): void {
    $type = $this->container->get('entity_type.manager')->getDefinition('oda_observation');

    $this->assertSame(ObservationStorage::class, $type->getStorageClass());
    $this->assertFalse($type->isStaticallyCacheable());
    $this->assertFalse($type->isPersistentlyCacheable());
    $this->assertFalse($type->isRenderCacheable());
    $this->assertTrue($type->hasHandlerClass('views_data'));
    $this->assertTrue($type->hasHandlerClass('storage_schema'));
  }

  /**
   * Tests the fields of areas.
   */
  public function testAreaFields(): void {
    $fields = $this->baseFields('oda_area');

    $this->assertEqualsCanonicalizing(['id', 'code', 'name', 'type'], array_keys($fields));
    $this->assertSame('string', $fields['code']->getType());
    $this->assertSame(16, $fields['code']->getSetting('max_length'));
    $this->assertTrue($fields['code']->isRequired());
    $this->assertSame('string', $fields['name']->getType());
    $this->assertTrue($fields['name']->isRequired());

    $this->assertSame('list_string', $fields['type']->getType());
    $this->assertSame(
      [Area::TYPE_COUNTRY, Area::TYPE_AGGREGATE],
      array_keys($fields['type']->getSetting('allowed_values')),
    );
    $this->assertSame(Area::TYPE_COUNTRY, $fields['type']->getDefaultValueLiteral()[0]['value']);
  }

  /**
   * Tests the fields of indicators.
   */
  public function testIndicatorFields(): void {
    $fields = $this->baseFields('oda_indicator');

    $this->assertEqualsCanonicalizing(
      ['id', 'provider', 'code', 'name', 'description', 'source'],
      array_keys($fields),
    );
    foreach (['provider', 'code', 'name'] as $required) {
      $this->assertTrue($fields[$required]->isRequired(), "$required is required.");
    }
    $this->assertFalse($fields['description']->isRequired());
    $this->assertFalse($fields['source']->isRequired());
    $this->assertSame('string_long', $fields['description']->getType());
  }

  /**
   * Tests the fields of observations.
   */
  public function testObservationFields(): void {
    $fields = $this->baseFields('oda_observation');

    $this->assertEqualsCanonicalizing(
      ['id', 'indicator', 'area', 'period', 'value', 'obs_status', 'fetched'],
      array_keys($fields),
    );

    $this->assertSame('entity_reference', $fields['indicator']->getType());
    $this->assertSame('oda_indicator', $fields['indicator']->getSetting('target_type'));
    $this->assertTrue($fields['indicator']->isRequired());

    $this->assertSame('entity_reference', $fields['area']->getType());
    $this->assertSame('oda_area', $fields['area']->getSetting('target_type'));
    $this->assertTrue($fields['area']->isRequired());

    $this->assertSame('string', $fields['period']->getType());
    $this->assertSame(16, $fields['period']->getSetting('max_length'));
    $this->assertTrue($fields['period']->isRequired());

    // A missing number is allowed. It means "no data", which is not zero.
    $this->assertSame('float', $fields['value']->getType());
    $this->assertFalse($fields['value']->isRequired());

    $this->assertFalse($fields['obs_status']->isRequired());
    $this->assertSame(32, $fields['obs_status']->getSetting('max_length'));

    $this->assertSame('timestamp', $fields['fetched']->getType());
    $this->assertTrue($fields['fetched']->isRequired());
  }

  /**
   * Tests the permissions declared by the module.
   */
  public function testPermissions(): void {
    $this->enableModules(['user']);
    $permissions = $this->container->get('user.permissions')->getPermissions();

    $this->assertArrayHasKey('administer oda data', $permissions);
    $this->assertArrayHasKey('view oda data', $permissions);
    $this->assertTrue($permissions['administer oda data']['restrict access'], 'Administering data is a risky permission.');
    $this->assertEmpty($permissions['view oda data']['restrict access'] ?? FALSE);
  }

  /**
   * Returns the base field definitions of an entity type.
   *
   * @return \Drupal\Core\Field\FieldDefinitionInterface[]
   *   The definitions, keyed by field name.
   */
  protected function baseFields(string $entity_type_id): array {
    return $this->container->get('entity_field.manager')->getBaseFieldDefinitions($entity_type_id);
  }

}
