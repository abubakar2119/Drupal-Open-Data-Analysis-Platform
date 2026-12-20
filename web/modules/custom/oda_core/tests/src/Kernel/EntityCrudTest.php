<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_core\Traits\OdaDataTrait;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Entity\Indicator;
use Drupal\oda_core\Entity\Observation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests creating, loading, changing, validating and deleting the entities.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class EntityCrudTest extends KernelTestBase {

  use OdaDataTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('oda_area');
    $this->installEntitySchema('oda_indicator');
    $this->installEntitySchema('oda_observation');
  }

  /**
   * Tests the life cycle of an area.
   */
  public function testAreaCrud(): void {
    $area = $this->createArea('BRA', 'Brazil');
    $this->assertNotNull($area->id());

    $loaded = Area::load($area->id());
    $this->assertSame('BRA', $loaded->get('code')->value);
    $this->assertSame('Brazil', $loaded->label());
    $this->assertSame(Area::TYPE_COUNTRY, $loaded->get('type')->value);

    $loaded->set('name', 'Federative Republic of Brazil')->save();
    $this->assertSame('Federative Republic of Brazil', Area::load($area->id())->label());

    $loaded->delete();
    $this->assertNull(Area::load($area->id()));
  }

  /**
   * Tests that an area defaults to a country and can be an aggregate.
   */
  public function testAreaTypeDefaultAndAggregate(): void {
    $default = Area::create(['code' => 'ARG', 'name' => 'Argentina']);
    $this->assertSame(Area::TYPE_COUNTRY, $default->get('type')->value);

    $world = $this->createArea('WLD', 'World', Area::TYPE_AGGREGATE);
    $this->assertSame(Area::TYPE_AGGREGATE, Area::load($world->id())->get('type')->value);
  }

  /**
   * Tests the life cycle of an indicator, including its optional fields.
   */
  public function testIndicatorCrud(): void {
    $indicator = Indicator::create([
      'provider' => 'worldbank',
      'code' => 'SP.POP.TOTL',
      'name' => 'Population, total',
      'description' => "Total population counts all residents.\nSecond line.",
      'source' => 'World Development Indicators',
    ]);
    $indicator->save();

    $loaded = Indicator::load($indicator->id());
    $this->assertSame('worldbank', $loaded->get('provider')->value);
    $this->assertSame('SP.POP.TOTL', $loaded->get('code')->value);
    $this->assertSame('Population, total', $loaded->label());
    $this->assertStringContainsString("\nSecond line.", $loaded->get('description')->value);
    $this->assertSame('World Development Indicators', $loaded->get('source')->value);

    // Description and source are optional.
    $minimal = $this->createIndicator('X.Y', 'Minimal');
    $this->assertTrue(Indicator::load($minimal->id())->get('description')->isEmpty());
    $this->assertTrue(Indicator::load($minimal->id())->get('source')->isEmpty());
  }

  /**
   * Tests that an observation can be created through the entity API and loaded.
   */
  public function testObservationCrud(): void {
    $area = $this->createArea('IND', 'India');
    $indicator = $this->createIndicator('SP.POP.TOTL', 'Population, total');

    $observation = Observation::create([
      'indicator' => $indicator->id(),
      'area' => $area->id(),
      'period' => '2022',
      'value' => 1417173173.0,
      'obs_status' => 'E',
      'fetched' => 1700000000,
    ]);
    $observation->save();

    $loaded = Observation::load($observation->id());
    $this->assertSame((int) $indicator->id(), (int) $loaded->get('indicator')->target_id);
    $this->assertSame((int) $area->id(), (int) $loaded->get('area')->target_id);
    $this->assertSame('India', $loaded->get('area')->entity->label());
    $this->assertSame('Population, total', $loaded->get('indicator')->entity->label());
    $this->assertSame('2022', $loaded->get('period')->value);
    $this->assertSame(1417173173.0, (float) $loaded->get('value')->value);
    $this->assertSame('E', $loaded->get('obs_status')->value);
    $this->assertSame(1700000000, (int) $loaded->get('fetched')->value);

    $loaded->set('value', 1428627663.0)->save();
    $this->assertSame(1428627663.0, (float) Observation::load($observation->id())->get('value')->value);

    $loaded->delete();
    $this->assertNull(Observation::load($observation->id()));
  }

  /**
   * Tests that "no data" is stored as empty, and is different from zero.
   */
  public function testMissingValueIsDifferentFromZero(): void {
    $area = $this->createArea('NGA', 'Nigeria');
    $indicator = $this->createIndicator('SP.POP.TOTL', 'Population, total');

    foreach (['2019' => NULL, '2020' => 0.0] as $period => $value) {
      Observation::create([
        'indicator' => $indicator->id(),
        'area' => $area->id(),
        'period' => $period,
        'value' => $value,
        'fetched' => 1700000000,
      ])->save();
    }

    $missing = $this->loadObservation($indicator->id(), $area->id(), '2019');
    $zero = $this->loadObservation($indicator->id(), $area->id(), '2020');
    $this->assertTrue($missing->get('value')->isEmpty(), 'A missing value stays empty.');
    $this->assertFalse($zero->get('value')->isEmpty(), 'Zero is a real value.');
    $this->assertSame(0.0, (float) $zero->get('value')->value);
  }

  /**
   * Tests that an area code that is already taken is rejected on validation.
   */
  public function testAreaCodeMustBeUnique(): void {
    $this->createArea('BRA', 'Brazil');

    $duplicate = Area::create(['code' => 'BRA', 'name' => 'Another Brazil']);
    $violations = $duplicate->validate();

    $this->assertCount(1, $violations);
    $this->assertStringStartsWith('code', $violations[0]->getPropertyPath());
  }

  /**
   * Tests the validation of required and restricted values.
   */
  public function testAreaValidation(): void {
    $paths = [];
    foreach (Area::create(['code' => 'XXX'])->validate() as $violation) {
      $paths[] = $violation->getPropertyPath();
    }
    $this->assertContains('name', $paths, 'The name is required.');

    $bad_type = Area::create(['code' => 'XXX', 'name' => 'Nowhere', 'type' => 'planet'])->validate();
    $this->assertCount(1, $bad_type);
    $this->assertStringStartsWith('type', $bad_type[0]->getPropertyPath());

    $too_long = Area::create(['code' => str_repeat('A', 17), 'name' => 'Too long'])->validate();
    $this->assertGreaterThanOrEqual(1, $too_long->count());
  }

  /**
   * Tests that the entity API checks references, unlike the bulk method.
   */
  public function testObservationValidation(): void {
    $area = $this->createArea('IND', 'India');
    $indicator = $this->createIndicator('SP.POP.TOTL', 'Population, total');

    $valid = Observation::create([
      'indicator' => $indicator->id(),
      'area' => $area->id(),
      'period' => '2022',
      'value' => 1.0,
      'fetched' => 1700000000,
    ]);
    $this->assertCount(0, $valid->validate());

    $orphan = Observation::create([
      'indicator' => 9999,
      'area' => $area->id(),
      'period' => '2022',
      'fetched' => 1700000000,
    ]);
    $paths = [];
    foreach ($orphan->validate() as $violation) {
      $paths[] = $violation->getPropertyPath();
    }
    $this->assertNotEmpty(preg_grep('/^indicator/', $paths), 'An indicator that does not exist is rejected.');

    $too_long = Observation::create([
      'indicator' => $indicator->id(),
      'area' => $area->id(),
      'period' => str_repeat('1', 17),
      'fetched' => 1700000000,
    ]);
    $this->assertNotEmpty($too_long->validate(), 'A period over 16 characters is rejected.');

    $no_period = Observation::create([
      'indicator' => $indicator->id(),
      'area' => $area->id(),
      'fetched' => 1700000000,
    ]);
    $this->assertNotEmpty($no_period->validate(), 'The period is required.');
  }

}
