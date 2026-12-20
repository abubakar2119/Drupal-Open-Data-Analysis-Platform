<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\oda_import\Run\RequestStatus;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the update that gives an older site the record of import runs.
 *
 * A site that enabled this module before runs existed has neither the run
 * entity nor the table of each request's record, and enabling a module again is
 * not something an update can rely on. The update makes both, and is written so
 * that running it twice, or on a site that already has them, does no harm.
 *
 * Such a site is acted out by taking both away, as they would be missing.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class ImportRunUpdateTest extends KernelTestBase {

  use ImportTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_import'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTables();
    $this->container->get('module_handler')->loadInclude('oda_import', 'install');
  }

  /**
   * Takes away what a site from before runs existed would not have.
   */
  private function becomeAnOlderSite(): void {
    $this->database()->schema()->dropTable('oda_import_run_request');
    $manager = $this->container->get('entity.definition_update_manager');
    $type = $manager->getEntityType('oda_import_run');
    $this->assertNotNull($type, 'The site had the type, to begin with.');
    $manager->uninstallEntityType($type);

    $this->assertFalse($this->database()->schema()->tableExists('oda_import_run'));
    $this->assertFalse($this->database()->schema()->tableExists('oda_import_run_request'));
    $this->assertNull($this->container->get('entity.definition_update_manager')->getEntityType('oda_import_run'));
  }

  /**
   * Tests that the update gives an older site both tables.
   */
  public function testUpdateGivesAnOlderSiteTheRunAndItsRequests(): void {
    $this->becomeAnOlderSite();

    $message = oda_import_update_10001();

    $this->assertStringContainsString('Import runs are now recorded', $message);
    $this->assertTrue($this->database()->schema()->tableExists('oda_import_run'));
    $this->assertTrue($this->database()->schema()->tableExists('oda_import_run_request'));
    $this->assertNotNull($this->container->get('entity.definition_update_manager')->getEntityType('oda_import_run'));
  }

  /**
   * Tests that what the update makes works, keys and all.
   */
  public function testUpdatedTablesWork(): void {
    $this->becomeAnOlderSite();
    oda_import_update_10001();

    // The run storage is rebuilt from the entity type the update installed.
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->container->get('oda_import.queue')->enqueue($plan);

    $this->assertNotNull($run->id());
    $storage = $this->container->get('oda_import.queue')->runStorage();
    $this->assertTrue($storage->recordRequest((int) $run->id(), 0, RequestStatus::Imported, 1, 1, 0, NULL, 1797600000));
    $this->assertFalse($storage->recordRequest((int) $run->id(), 0, RequestStatus::Imported, 1, 1, 0, NULL, 1797600000), 'The unique key came with the table.');
  }

  /**
   * Tests that the update can be run twice, and on a site that has it all.
   */
  public function testUpdateIsRepeatable(): void {
    $this->becomeAnOlderSite();
    oda_import_update_10001();

    oda_import_update_10001();

    $this->assertTrue($this->database()->schema()->tableExists('oda_import_run_request'));
    $this->assertNotNull($this->container->get('entity.definition_update_manager')->getEntityType('oda_import_run'));
  }

  /**
   * Tests that repeating the update leaves an existing type and its data alone.
   *
   * Drupal records, for each entity type, the schema it was last installed
   * with. A schema change that has not been run yet shows up as a difference
   * between that record and the code. Installing a type that already exists
   * would write the code's schema over the record. That would make a pending
   * change look as if it had been applied, without its update ever running.
   * The update therefore must not reinstall a type that is there.
   *
   * The pending change is made here by taking one field out of the record, as
   * an older release would have left it. After the update, the record must
   * still lack that field, and the run, its requests and the tables must be
   * unchanged.
   */
  public function testRepeatingUpdateDoesNotReinstallAnExistingType(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->container->get('oda_import.queue')->enqueue($plan);
    $id = (int) $run->id();
    $this->importQueue()->runStorage()->recordRequest($id, 0, RequestStatus::Imported, 1, 3, 0, NULL, 1797600000);
    $repository = $this->container->get('entity.last_installed_schema.repository');
    $recorded = $repository->getLastInstalledFieldStorageDefinitions('oda_import_run');
    $this->assertArrayHasKey('scope', $recorded, 'The record starts with every field.');
    unset($recorded['scope']);
    $repository->setLastInstalledFieldStorageDefinitions('oda_import_run', $recorded);
    $runBefore = $this->runRow($id);
    $requestsBefore = $this->importQueue()->runStorage()->requestRecords($id);
    $tablesBefore = $this->database()->schema()->findTables('%oda_import%');

    oda_import_update_10001();

    $this->assertArrayNotHasKey('scope', $repository->getLastInstalledFieldStorageDefinitions('oda_import_run'), 'The pending change is still pending: the record was not overwritten.');
    $this->assertSame($runBefore, $this->runRow($id), 'The run is exactly as it was.');
    $this->assertSame($requestsBefore, $this->importQueue()->runStorage()->requestRecords($id), 'And so are its requests.');
    $this->assertSame($tablesBefore, $this->database()->schema()->findTables('%oda_import%'), 'No table was made or dropped.');
  }

  /**
   * Tests that the update changes nothing on a site that already has the runs.
   */
  public function testUpdateLeavesCurrentSiteAlone(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $run = $this->container->get('oda_import.queue')->enqueue($plan);
    $before = $this->runRow((int) $run->id());

    oda_import_update_10001();

    $this->assertSame($before, $this->runRow((int) $run->id()), 'A run that exists is not touched.');
  }

}
