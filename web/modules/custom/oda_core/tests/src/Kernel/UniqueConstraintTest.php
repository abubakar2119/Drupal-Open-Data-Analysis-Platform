<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\Core\Database\IntegrityConstraintViolationException;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_core\Traits\OdaDataTrait;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Entity\Indicator;
use Drupal\oda_core\Entity\Observation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the database refuses duplicates.
 *
 * "Duplicate" means the same indicator, area and period. The rule is enforced
 * by a unique key in the database, so it holds for any code that writes, not
 * only for code that remembers to check.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class UniqueConstraintTest extends KernelTestBase {

  use OdaDataTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options'];

  /**
   * An area used by the tests.
   */
  protected Area $area;

  /**
   * An indicator used by the tests.
   */
  protected Indicator $indicator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('oda_area');
    $this->installEntitySchema('oda_indicator');
    $this->installEntitySchema('oda_observation');

    $this->area = $this->createArea('BRA', 'Brazil');
    $this->indicator = $this->createIndicator('SP.POP.TOTL', 'Population, total');
  }

  /**
   * Builds an unsaved observation for the test area and indicator.
   */
  protected function newObservation(string $period, float $value = 1.0, ?int $area_id = NULL, ?int $indicator_id = NULL): Observation {
    return Observation::create([
      'indicator' => $indicator_id ?? $this->indicator->id(),
      'area' => $area_id ?? $this->area->id(),
      'period' => $period,
      'value' => $value,
      'fetched' => 1700000000,
    ]);
  }

  /**
   * Tests that saving the same indicator, area and period twice fails.
   */
  public function testDuplicateObservationIsRejected(): void {
    $this->newObservation('2022', 1.0)->save();

    try {
      $this->newObservation('2022', 2.0)->save();
      $this->fail('Saving a duplicate observation should have failed.');
    }
    catch (EntityStorageException $e) {
      $this->assertInstanceOf(IntegrityConstraintViolationException::class, $e->getPrevious());
    }

    $this->assertSame(1, $this->countObservations(), 'The duplicate was not stored.');
    $stored = $this->loadObservation($this->indicator->id(), $this->area->id(), '2022');
    $this->assertSame(1.0, (float) $stored->get('value')->value, 'The original value is untouched.');
  }

  /**
   * Tests that changing any one of the three parts makes a new observation.
   */
  public function testDifferentCombinationsAreAllowed(): void {
    $other_area = $this->createArea('IND', 'India');
    $other_indicator = $this->createIndicator('NY.GDP.MKTP.CD', 'GDP (current US$)');

    $this->newObservation('2022')->save();
    $this->newObservation('2023')->save();
    $this->newObservation('2022', 1.0, (int) $other_area->id())->save();
    $this->newObservation('2022', 1.0, NULL, (int) $other_indicator->id())->save();

    $this->assertSame(4, $this->countObservations());
  }

  /**
   * Tests that updating an observation is not mistaken for a duplicate.
   */
  public function testUpdatingAnObservationIsAllowed(): void {
    $observation = $this->newObservation('2022', 1.0);
    $observation->save();

    $observation->set('value', 5.0)->save();

    $this->assertSame(1, $this->countObservations());
    $this->assertSame(5.0, (float) $this->loadObservation($this->indicator->id(), $this->area->id(), '2022')->get('value')->value);
  }

  /**
   * Tests that two areas cannot share a code, even if validation is skipped.
   */
  public function testDuplicateAreaCodeIsRejectedByTheDatabase(): void {
    $this->expectException(EntityStorageException::class);
    // Entity validation would catch this. Saving without it shows the database
    // rule is a second line of defense.
    Area::create(['code' => 'BRA', 'name' => 'Another Brazil'])->save();
  }

  /**
   * Tests that a provider's indicator code can only exist once.
   */
  public function testIndicatorCodeIsUniquePerProvider(): void {
    // The same code from another provider is a different indicator.
    $this->createIndicator('SP.POP.TOTL', 'Population from elsewhere', 'other');
    $this->assertCount(2, Indicator::loadMultiple());

    $this->expectException(EntityStorageException::class);
    $this->createIndicator('SP.POP.TOTL', 'Population again');
  }

}
