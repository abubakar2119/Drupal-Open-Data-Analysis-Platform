<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_worldbank\Support\FixtureTrait;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Entity\Indicator;
use Drupal\oda_core\Entity\Observation;
use Drupal\oda_core\ObservationStorage;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_worldbank\Lookup\AreaDirectory;
use Drupal\oda_worldbank\Lookup\AreaMetadata;
use Drupal\oda_worldbank\Lookup\LookupDiagnostics;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;
use Drupal\oda_worldbank\WorldBank\Validator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that normalized data fits the oda_core entities, and keeps fitting.
 *
 * The normalizer and the entities are in different modules. These tests are the
 * place where the two are held together, so a change on one side that would
 * break the importer later is noticed now. Entities are only validated here.
 * Nothing is saved.
 */
#[Group('oda_worldbank')]
#[RunTestsInSeparateProcesses]
class OdaCoreCompatibilityTest extends KernelTestBase {

  use FixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_worldbank'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The "unique code" rule of an area looks in the table, so it must exist.
    foreach (['oda_area', 'oda_indicator', 'oda_observation'] as $type) {
      $this->installEntitySchema($type);
    }
  }

  /**
   * Returns the field definitions of an entity type.
   *
   * @return array<string, \Drupal\Core\Field\FieldDefinitionInterface>
   *   The definitions, keyed by field name.
   */
  private function fields(string $entity_type): array {
    return $this->container->get('entity_field.manager')->getBaseFieldDefinitions($entity_type);
  }

  /**
   * Tests that the rows have the fields the entities have.
   */
  public function testRowFieldsExistOnTheEntities(): void {
    $normalizer = new Normalizer();
    $observation = $normalizer->normalize(self::rawResponse('observations-single-country.json', DataKind::Observations))->observations[0];
    $area = $normalizer->normalize(self::rawResponse('areas-sample.json', DataKind::Areas))->areas[0];
    $indicator = $normalizer->normalize(self::rawResponse('indicator-population.json', DataKind::Indicators))->indicators[0];

    foreach (['oda_observation' => $observation, 'oda_area' => $area, 'oda_indicator' => $indicator] as $type => $row) {
      $fields = $this->fields($type);
      foreach (array_keys($row) as $name) {
        $this->assertArrayHasKey($name, $fields, "The $type entity has no field \"$name\".");
      }
    }
  }

  /**
   * Tests that an observation row has exactly the keys the importer will use.
   *
   * The bulk write of oda_core reads a fixed list of keys. A row with another
   * set of keys would be refused or silently incomplete.
   */
  public function testObservationRowsHaveTheKeysTheBulkWriteReads(): void {
    $columns = (new \ReflectionClassConstant(ObservationStorage::class, 'COLUMNS'))->getValue();
    $row = (new Normalizer())->normalize(self::rawResponse('observations-single-country.json', DataKind::Observations))->observations[0];

    $this->assertSame($columns, array_keys($row));
  }

  /**
   * Tests that the field types are the ones the normalizer assumes.
   */
  public function testFieldTypes(): void {
    $observation = $this->fields('oda_observation');

    $this->assertSame('float', $observation['value']->getType());
    $this->assertFalse($observation['value']->isRequired(), 'A value may be missing.');
    $this->assertSame('string', $observation['period']->getType());
    $this->assertSame('timestamp', $observation['fetched']->getType());
    $this->assertSame('string', $observation['obs_status']->getType());
    $this->assertSame('entity_reference', $observation['indicator']->getType());
    $this->assertSame('entity_reference', $observation['area']->getType());
    $this->assertTrue($observation['indicator']->isRequired());
    $this->assertTrue($observation['area']->isRequired());
  }

  /**
   * Tests that the size limits of the validator are the limits of the entities.
   */
  public function testLimitsMatchTheEntities(): void {
    $area = $this->fields('oda_area');
    $indicator = $this->fields('oda_indicator');
    $observation = $this->fields('oda_observation');

    $this->assertSame(Validator::MAX_AREA_NAME, $area['name']->getSetting('max_length'));
    $this->assertSame(Validator::MAX_INDICATOR_NAME, $indicator['name']->getSetting('max_length'));
    $this->assertSame(Validator::MAX_INDICATOR_SOURCE, $indicator['source']->getSetting('max_length'));
    $this->assertSame(Validator::MAX_STATUS, $observation['obs_status']->getSetting('max_length'));

    // The longest indicator code that is accepted is the longest that fits.
    $max = (int) $indicator['code']->getSetting('max_length');
    $this->assertSame(1, preg_match(UrlBuilder::INDICATOR_PATTERN, str_repeat('A', $max)));
    $this->assertSame(0, preg_match(UrlBuilder::INDICATOR_PATTERN, str_repeat('A', $max + 1)));

    // Area codes of 2 or 3 characters, and the longest period "2022M01", fit.
    $this->assertGreaterThanOrEqual(3, (int) $area['code']->getSetting('max_length'));
    $this->assertGreaterThanOrEqual(strlen('2022M01'), (int) $observation['period']->getSetting('max_length'));
  }

  /**
   * Tests that the area types the normalizer makes are types the entity knows.
   */
  public function testAreaTypesAreKnownToTheEntity(): void {
    $allowed = array_keys($this->fields('oda_area')['type']->getSetting('allowed_values'));

    $this->assertContains(Area::TYPE_COUNTRY, $allowed);
    $this->assertContains(Area::TYPE_AGGREGATE, $allowed);
    $result = (new Normalizer())->normalize(self::rawResponse('areas-sample.json', DataKind::Areas));
    foreach ($result->areas as $area) {
      $this->assertContains($area['type'], $allowed);
    }
    $this->assertSame(Area::TYPE_AGGREGATE, $result->areas[1]['type']);
    $this->assertSame(Area::TYPE_COUNTRY, $result->areas[0]['type']);
  }

  /**
   * Tests that normalized areas pass the entity's own validation.
   */
  public function testNormalizedAreasAreValidAreas(): void {
    $result = (new Normalizer())->normalize(self::rawResponse('areas-sample.json', DataKind::Areas));

    foreach ($result->areas as $row) {
      $violations = Area::create($row)->validate();
      $this->assertCount(0, $violations, $row['code'] . ': ' . $violations);
    }
  }

  /**
   * Tests that an area whose type is unknown is not valid, and says why.
   *
   * The normalizer does not guess a type. The importer must decide what to do,
   * and this test records that it has to.
   */
  public function testAnAreaOfUnknownTypeNeedsDecision(): void {
    $result = (new Normalizer())->normalize(self::rawResponse('areas-incomplete.json', DataKind::Areas));
    $this->assertNull($result->areas[0]['type']);

    $violations = Area::create($result->areas[0])->validate();

    $this->assertCount(1, $violations);
    $this->assertSame('type', $violations[0]->getPropertyPath());
  }

  /**
   * Tests that normalized indicators pass the entity's own validation.
   */
  public function testNormalizedIndicatorsAreValidIndicators(): void {
    $normalizer = new Normalizer();
    foreach (['indicator-population.json', 'indicator-incomplete.json'] as $fixture) {
      $result = $normalizer->normalize(self::rawResponse($fixture, DataKind::Indicators));

      foreach ($result->indicators as $row) {
        $violations = Indicator::create($row)->validate();
        $this->assertCount(0, $violations, $fixture . ': ' . $violations);
      }
    }
  }

  /**
   * Tests that every normalized observation value passes the entity's rules.
   *
   * Only the fields that belong to the provider's data are checked. The two
   * references are IDs that only the importer can supply.
   */
  public function testNormalizedObservationsAreValidObservationFields(): void {
    $normalizer = new Normalizer();
    $fixtures = [
      'observations-single-country.json',
      'observations-multi-country.json',
      'observations-aggregate.json',
      'observations-multi-indicator.json',
      'observations-null-value.json',
      'observations-forecast.json',
      'observations-income-groups.json',
      'observations-page-1-of-3.json',
    ];

    $checked = 0;
    foreach ($fixtures as $fixture) {
      foreach ($normalizer->normalize(self::rawResponse($fixture, DataKind::Observations))->observations as $row) {
        $entity = Observation::create([
          'period' => $row['period'],
          'value' => $row['value'],
          'obs_status' => $row['obs_status'],
          'fetched' => $row['fetched'],
        ]);
        foreach (['period', 'value', 'obs_status', 'fetched'] as $field) {
          $violations = $entity->get($field)->validate();
          $this->assertCount(0, $violations, "$fixture, $field: $violations");
        }
        $checked++;
      }
    }
    $this->assertGreaterThan(20, $checked);
  }

  /**
   * Tests that the area types of the metadata are the types of the entity.
   *
   * The metadata is made in a module that must not use the entity classes, so
   * it has its own copy of the two values. This keeps the copies honest.
   */
  public function testAreaMetadataTypesAreTheEntityTypes(): void {
    $types = array_keys($this->fields('oda_area')['type']->getSetting('allowed_values'));

    $this->assertSame([AreaMetadata::TYPE_COUNTRY, AreaMetadata::TYPE_AGGREGATE], $types);
  }

  /**
   * Tests that the five income groups fit the Area entity as it is.
   *
   * They are checked as the real areas list gives them: the code of the list
   * (HIC...), the name, and the type "aggregate". This is the proof that no
   * change of the entity is needed for them. Nothing is saved.
   */
  public function testIncomeGroupsFitTheAreaEntityWithoutSchemaChange(): void {
    $response = self::rawResponse('areas-all.json', DataKind::Areas);
    $directory = new AreaDirectory(
      (new Normalizer())->areaMetadata($response),
      new LookupDiagnostics(NULL, 1, 0, 0, [], []),
    );
    $definitions = $this->fields('oda_area');
    $max_code = (int) $definitions['code']->getSetting('max_length');
    $this->assertArrayHasKey(Area::TYPE_AGGREGATE, $definitions['type']->getSetting('allowed_values'));

    foreach (['XD', 'XM', 'XN', 'XT', 'XY'] as $iso2) {
      $group = $directory->getByIso2($iso2);
      $this->assertNotNull($group, "The areas list has an area with the 2-letter code $iso2.");
      $this->assertLessThanOrEqual($max_code, strlen($group->code));
      $this->assertSame(Area::TYPE_AGGREGATE, $group->type);

      $violations = Area::create(['code' => $group->code, 'name' => $group->name, 'type' => $group->type])->validate();

      $this->assertCount(0, $violations, "$iso2 as {$group->code}: $violations");
    }
  }

  /**
   * Tests that checking data against the entities stores nothing.
   */
  public function testNothingWasStored(): void {
    Area::create(['code' => 'BRA', 'name' => 'Brazil', 'type' => 'country'])->validate();

    foreach (['oda_area', 'oda_indicator', 'oda_observation'] as $type) {
      $count = $this->container->get('entity_type.manager')->getStorage($type)->getQuery()->accessCheck(FALSE)->count()->execute();
      $this->assertSame(0, (int) $count, $type);
    }
  }

}
