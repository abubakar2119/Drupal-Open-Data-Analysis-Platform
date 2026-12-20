<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Traits;

use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Entity\Indicator;
use Drupal\oda_core\Entity\Observation;
use Drupal\oda_core\ObservationStorage;

/**
 * Helpers for tests that need areas, indicators and observations.
 *
 * Use it in a Kernel test that has the oda_core module enabled and the three
 * entity schemas installed.
 */
trait OdaDataTrait {

  use WorldBankFixtureTrait;

  /**
   * Creates and saves an area.
   *
   * @param string $code
   *   The area code, for example "BRA".
   * @param string $name
   *   The display name.
   * @param string $type
   *   The area type: country or aggregate.
   *
   * @return \Drupal\oda_core\Entity\Area
   *   The saved area.
   */
  protected function createArea(string $code, string $name, string $type = Area::TYPE_COUNTRY): Area {
    $area = Area::create(['code' => $code, 'name' => $name, 'type' => $type]);
    $area->save();
    return $area;
  }

  /**
   * Creates and saves an indicator.
   *
   * @param string $code
   *   The indicator code, for example "SP.POP.TOTL".
   * @param string $name
   *   The display name.
   * @param string $provider
   *   The provider that defines the code.
   *
   * @return \Drupal\oda_core\Entity\Indicator
   *   The saved indicator.
   */
  protected function createIndicator(string $code, string $name, string $provider = 'test'): Indicator {
    $indicator = Indicator::create([
      'provider' => $provider,
      'code' => $code,
      'name' => $name,
    ]);
    $indicator->save();
    return $indicator;
  }

  /**
   * Returns the observation storage.
   */
  protected function observationStorage(): ObservationStorage {
    $storage = $this->container->get('entity_type.manager')->getStorage('oda_observation');
    assert($storage instanceof ObservationStorage);
    return $storage;
  }

  /**
   * Counts all stored observations.
   */
  protected function countObservations(): int {
    return (int) $this->observationStorage()
      ->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
  }

  /**
   * Loads the single observation for an indicator, area and period.
   *
   * @return \Drupal\oda_core\Entity\Observation|null
   *   The observation, or NULL if there is none.
   */
  protected function loadObservation(int|string $indicator_id, int|string $area_id, string $period): ?Observation {
    $found = $this->observationStorage()->loadByProperties([
      'indicator' => $indicator_id,
      'area' => $area_id,
      'period' => $period,
    ]);
    $observation = $found ? reset($found) : NULL;
    if ($observation !== NULL && !$observation instanceof Observation) {
      throw new \LogicException('The observation storage returned something other than an observation.');
    }
    return $observation;
  }

}
