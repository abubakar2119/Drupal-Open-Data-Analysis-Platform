<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests installing the oda_worldbank skeleton module.
 *
 * The module has no code yet. These tests pin down what it already promises:
 * it installs, it brings oda_core with it, it depends on nothing else, and it
 * does not drag in oda_import.
 *
 * The World Bank code must work without the importer.
 */
#[Group('oda_worldbank')]
#[RunTestsInSeparateProcesses]
class ModuleInstallTest extends KernelTestBase {

  /**
   * Tests that the module installs together with its dependency.
   */
  public function testInstallsWithOdaCore(): void {
    $this->assertTrue($this->container->get('module_installer')->install(['oda_worldbank']));

    $handler = $this->container->get('module_handler');
    $this->assertTrue($handler->moduleExists('oda_worldbank'));
    $this->assertTrue($handler->moduleExists('oda_core'), 'The dependency was installed automatically.');
    $this->assertTrue($this->container->get('entity_type.manager')->hasDefinition('oda_observation'));
    $this->assertFalse($handler->moduleExists('oda_import'), 'The sibling module is not pulled in.');
  }

  /**
   * Tests that the module depends only on oda_core.
   */
  public function testDependsOnlyOnOdaCore(): void {
    $info = $this->container->get('extension.list.module')->getAllAvailableInfo()['oda_worldbank'];

    $this->assertSame(['oda_core:oda_core'], $info['dependencies']);
  }

  /**
   * Tests that the module can be uninstalled again, leaving oda_core.
   */
  public function testUninstalls(): void {
    $installer = $this->container->get('module_installer');
    $installer->install(['oda_worldbank']);

    $this->assertTrue($installer->uninstall(['oda_worldbank']));

    $handler = $this->container->get('module_handler');
    $this->assertFalse($handler->moduleExists('oda_worldbank'));
    $this->assertTrue($handler->moduleExists('oda_core'));
  }

}
