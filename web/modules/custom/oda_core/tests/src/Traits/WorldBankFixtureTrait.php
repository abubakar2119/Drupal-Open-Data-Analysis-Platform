<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Traits;

/**
 * Reads the saved World Bank sample.
 *
 * Separate from OdaDataTrait so that plain unit tests can use it without the
 * Kernel test helpers.
 */
trait WorldBankFixtureTrait {

  /**
   * Reads the saved World Bank sample.
   *
   * @return array<string, mixed>
   *   The decoded fixture: source, areas, indicators and observations.
   */
  protected static function loadFixture(): array {
    $path = dirname(__DIR__, 2) . '/fixtures/worldbank-sample.json';
    $json = file_get_contents($path);
    if ($json === FALSE) {
      throw new \RuntimeException("The fixture $path cannot be read.");
    }
    return json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
