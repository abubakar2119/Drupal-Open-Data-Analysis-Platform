<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Kernel;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\KernelTests\KernelTestBase;
use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\DataProviderManager;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_worldbank\Plugin\DataProvider\WorldBankProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that the World Bank provider is found through the oda_core manager.
 *
 * The plugin type itself belongs to oda_core and is tested there. This class
 * only checks that the World Bank module plugs into it.
 */
#[Group('oda_worldbank')]
#[RunTestsInSeparateProcesses]
class DataProviderManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_worldbank'];

  /**
   * Returns the plugin manager.
   */
  private function manager(): DataProviderManager {
    return $this->container->get('plugin.manager.oda_data_provider');
  }

  /**
   * Tests that the plugin manager is the one that oda_core provides.
   */
  public function testManagerComesFromOdaCore(): void {
    $manager = $this->manager();

    $this->assertSame('Drupal\\oda_core\\DataProviderManager', $manager::class);
    $this->assertSame($manager, $this->container->get(DataProviderManager::class));
  }

  /**
   * Tests that a provider can be serialized and still works afterwards.
   *
   * Plugins are sometimes kept in a cache or a form's state. Their services are
   * stored by name and fetched again, which only works for protected
   * properties.
   */
  public function testProviderSurvivesSerialization(): void {
    $provider = $this->manager()->createInstance('worldbank');
    $this->assertInstanceOf(DataProviderInterface::class, $provider);
    $request = DataRequest::observations(['SP.POP.TOTL'], ['BRA']);

    // Only the provider itself and its translatable label are allowed back.
    $copy = unserialize(serialize($provider), [
      'allowed_classes' => [WorldBankProvider::class, TranslatableMarkup::class],
    ]);

    $this->assertInstanceOf(WorldBankProvider::class, $copy);
    $this->assertNotSame($provider, $copy);
    $this->assertSame($provider->getRequestUrl($request), $copy->getRequestUrl($request));
  }

  /**
   * Tests that the World Bank provider is discovered from its attribute.
   */
  public function testDiscoversTheWorldBankProvider(): void {
    $definitions = $this->manager()->getDefinitions();

    $this->assertSame(['worldbank'], array_keys($definitions));
    $definition = $definitions['worldbank'];
    $this->assertSame(WorldBankProvider::class, $definition['class']);
    $this->assertSame('oda_worldbank', $definition['provider']);
    $this->assertInstanceOf(TranslatableMarkup::class, $definition['label']);
    $this->assertSame('World Bank', (string) $definition['label']);
    $this->assertNotEmpty((string) $definition['description']);
  }

  /**
   * Tests that the World Bank provider can be created and follows the contract.
   */
  public function testWorldBankProviderFollowsTheContract(): void {
    $provider = $this->manager()->createInstance('worldbank');

    $this->assertInstanceOf(DataProviderInterface::class, $provider);
    $this->assertSame('worldbank', $provider->getPluginId());
    $this->assertSame('The World Bank', $provider->getAttribution());
    $this->assertCount(3, $provider->getSupportedKinds());
  }

}
