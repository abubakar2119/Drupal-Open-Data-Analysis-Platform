<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\DataProviderManager;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core_test\Plugin\DataProvider\FakeWeatherProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that data providers are found and created through the plugin manager.
 *
 * This test enables only "oda_core" and a test module with a made-up weather
 * provider. The World Bank module is **not** enabled. If the provider is found
 * and works, the plugin type belongs to oda_core and any module can add one.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class DataProviderManagerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_core_test'];

  /**
   * Returns the plugin manager.
   */
  private function manager(): DataProviderManager {
    return $this->container->get('plugin.manager.oda_data_provider');
  }

  /**
   * Tests that the manager is a service and can be autowired by its class.
   */
  public function testManagerIsRegistered(): void {
    $this->assertTrue($this->container->has('plugin.manager.oda_data_provider'));
    $this->assertSame($this->manager(), $this->container->get(DataProviderManager::class));
  }

  /**
   * Tests that the plugin type works with no provider module enabled.
   */
  public function testNoProviderModuleIsNeeded(): void {
    $handler = $this->container->get('module_handler');

    $this->assertFalse($handler->moduleExists('oda_worldbank'), 'The World Bank module is not enabled.');
    $this->assertFalse($handler->moduleExists('oda_import'), 'Nor is the importer.');
    $this->assertArrayHasKey('fake_weather', $this->manager()->getDefinitions());
  }

  /**
   * Tests that a provider added by a module is found, with its module name.
   */
  public function testDiscoversProviderFromAnotherModule(): void {
    $definitions = $this->manager()->getDefinitions();

    $this->assertSame(['fake_weather'], array_keys($definitions));
    $this->assertSame(FakeWeatherProvider::class, $definitions['fake_weather']['class']);
    $this->assertSame('oda_core_test', $definitions['fake_weather']['provider']);
    $this->assertSame('Fake weather', (string) $definitions['fake_weather']['label']);
  }

  /**
   * Tests that every provider can be created and follows the contract.
   */
  public function testEveryProviderFollowsTheContract(): void {
    foreach (array_keys($this->manager()->getDefinitions()) as $id) {
      $provider = $this->manager()->createInstance($id);

      $this->assertInstanceOf(DataProviderInterface::class, $provider, $id);
      $this->assertSame($id, $provider->getPluginId());
      $this->assertNotSame('', $provider->getAttribution(), "$id must name its source.");
      $this->assertNotEmpty($provider->getSupportedKinds(), $id);
    }
  }

  /**
   * Tests that the provider works through the generic contract only.
   */
  public function testProviderWorksThroughTheContract(): void {
    $provider = $this->manager()->createInstance('fake_weather');
    $this->assertInstanceOf(DataProviderInterface::class, $provider);

    $request = DataRequest::observations(['TEMP'], ['LHR']);
    $result = $provider->normalize($provider->fetch($request));

    $this->assertSame('fake://weather/LHR', $provider->getRequestUrl($request));
    $this->assertSame('fake_weather', $result->provenance->provider);
    $this->assertSame('Fake Weather Service', $result->provenance->attribution);
    $this->assertSame(21.5, $result->observations[0]['value']);
    $this->assertSame([DataKind::Observations], $provider->getSupportedKinds());
  }

  /**
   * Tests that the provider can refuse what it does not support.
   */
  public function testProviderCanRefuseRequest(): void {
    $provider = $this->manager()->createInstance('fake_weather');
    $this->assertInstanceOf(DataProviderInterface::class, $provider);

    $this->expectException(InvalidRequestException::class);
    $provider->validateRequest(DataRequest::areas());
  }

  /**
   * Tests that the list of providers can be changed by other modules.
   */
  public function testDefinitionsCanBeAltered(): void {
    foreach ($this->manager()->getDefinitions() as $definition) {
      $this->assertTrue($definition['altered_by_test_module']);
    }
  }

  /**
   * Tests that a provider that does not exist is an error and not a guess.
   */
  public function testUnknownProviderIsAnError(): void {
    $this->expectException(PluginNotFoundException::class);
    $this->manager()->createInstance('does_not_exist');
  }

  /**
   * Tests that the manager only accepts plugins that follow the contract.
   */
  public function testThePluginTypeIsTiedToTheContract(): void {
    $manager = $this->manager();
    $property = new \ReflectionProperty($manager, 'pluginInterface');

    $this->assertSame(DataProviderInterface::class, $property->getValue($manager));
  }

}
