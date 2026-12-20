<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\oda_core\Entity\Area;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests installing and uninstalling oda_core.
 *
 * The module is installed the way a site administrator would install them,
 * through Drupal's module installer, rather than being preloaded by the test.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class ModuleInstallTest extends KernelTestBase {

  /**
   * The entity types oda_core provides.
   */
  protected const ENTITY_TYPES = ['oda_area', 'oda_indicator', 'oda_observation'];

  /**
   * Tests that installing oda_core creates its entity types and tables.
   */
  public function testInstallCreatesEntityTypesAndTables(): void {
    $this->assertTrue($this->container->get('module_installer')->install(['oda_core']));

    $manager = $this->container->get('entity_type.manager');
    $schema = $this->container->get('database')->schema();
    foreach (self::ENTITY_TYPES as $entity_type_id) {
      $this->assertTrue($manager->hasDefinition($entity_type_id), "$entity_type_id is defined.");
      $this->assertTrue($schema->tableExists($entity_type_id), "Table $entity_type_id exists.");
    }
    $this->assertTrue($this->container->get('module_handler')->moduleExists('oda_core'));
    $this->assertTrue($this->container->get('module_handler')->moduleExists('options'), 'The Options module, which provides the area type list field, was installed automatically.');
  }

  /**
   * Tests that oda_core depends on nothing but a Drupal core module.
   *
   * The area type is a list field, and list fields come from the core Options
   * module, so that dependency has to be declared. A provider such as the
   * World Bank must never appear here.
   */
  public function testDependsOnlyOnTheOptionsModule(): void {
    $info = $this->container->get('extension.list.module')->getAllAvailableInfo()['oda_core'];

    $this->assertSame(['drupal:options'], $info['dependencies']);
  }

  /**
   * Tests that an unused oda_core can be uninstalled cleanly.
   */
  public function testUninstallRemovesEntityTypesAndTables(): void {
    $installer = $this->container->get('module_installer');
    $installer->install(['oda_core']);

    $this->assertSame([], $installer->validateUninstall(['oda_core']));
    $this->assertTrue($installer->uninstall(['oda_core']));

    $this->assertFalse($this->container->get('module_handler')->moduleExists('oda_core'));
    $this->assertFalse($this->container->get('entity_type.manager')->hasDefinition('oda_observation'));
    $schema = $this->container->get('database')->schema();
    foreach (self::ENTITY_TYPES as $entity_type_id) {
      $this->assertFalse($schema->tableExists($entity_type_id), "Table $entity_type_id was dropped.");
    }
  }

  /**
   * Tests that oda_core cannot be uninstalled while it holds data.
   *
   * Uninstalling would delete every area, indicator and observation, so Drupal
   * refuses and says why.
   */
  public function testUninstallIsBlockedWhileDataExists(): void {
    $installer = $this->container->get('module_installer');
    $installer->install(['oda_core']);
    Area::create(['code' => 'BRA', 'name' => 'Brazil'])->save();

    $reasons = $installer->validateUninstall(['oda_core']);

    $this->assertNotEmpty($reasons, 'Drupal explains why oda_core cannot be uninstalled.');
  }

}
