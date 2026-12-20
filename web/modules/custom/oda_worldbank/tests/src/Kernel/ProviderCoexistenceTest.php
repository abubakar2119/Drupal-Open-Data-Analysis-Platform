<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\oda_core\DataProviderManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that providers from different modules live side by side.
 *
 * The weather provider comes from oda_core's test module and the World Bank
 * provider from oda_worldbank. Neither knows the other, and the one manager
 * from oda_core finds both.
 */
#[Group('oda_worldbank')]
#[RunTestsInSeparateProcesses]
class ProviderCoexistenceTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_worldbank', 'oda_core_test'];

  /**
   * Tests that both providers are found, each with its own module.
   */
  public function testBothProvidersAreFound(): void {
    $manager = $this->container->get(DataProviderManager::class);
    $definitions = $manager->getDefinitions();

    $this->assertEqualsCanonicalizing(['fake_weather', 'worldbank'], array_keys($definitions));
    $this->assertSame('oda_core_test', $definitions['fake_weather']['provider']);
    $this->assertSame('oda_worldbank', $definitions['worldbank']['provider']);
  }

}
