<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_core\Traits\OdaDataTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\oda_core\Entity\Observation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who may see and change areas, indicators and observations.
 *
 * Two permissions exist: "view oda data" lets someone read, and "administer
 * oda data" lets someone do everything. Nothing else grants access.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class AccessTest extends KernelTestBase {

  use OdaDataTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('oda_area');
    $this->installEntitySchema('oda_indicator');
    $this->installEntitySchema('oda_observation');

    // Drupal gives user 1 every permission, and the first user created in a
    // test becomes user 1. Create a throwaway one so the accounts used in the
    // tests have only the permissions the tests give them.
    $this->createUser();
  }

  /**
   * Tests the access of someone with no data permissions.
   */
  #[DataProvider('provideEntityTypes')]
  public function testNoPermissionsMeansNoAccess(string $entity_type_id): void {
    $entity = $this->createSampleEntity($entity_type_id);
    $account = $this->createUser();

    foreach (['view', 'update', 'delete'] as $operation) {
      $this->assertFalse($entity->access($operation, $account), "No $operation access.");
    }
    $this->assertFalse($this->createAccess($entity_type_id, $account));
  }

  /**
   * Tests that the view permission only lets someone read.
   */
  #[DataProvider('provideEntityTypes')]
  public function testViewPermissionAllowsReadingOnly(string $entity_type_id): void {
    $entity = $this->createSampleEntity($entity_type_id);
    $account = $this->createUser(['view oda data']);

    $this->assertTrue($entity->access('view', $account), 'Can view.');
    $this->assertFalse($entity->access('update', $account), 'Cannot update.');
    $this->assertFalse($entity->access('delete', $account), 'Cannot delete.');
    $this->assertFalse($this->createAccess($entity_type_id, $account), 'Cannot create.');
  }

  /**
   * Tests that the administer permission allows everything.
   */
  #[DataProvider('provideEntityTypes')]
  public function testAdministerPermissionAllowsEverything(string $entity_type_id): void {
    $entity = $this->createSampleEntity($entity_type_id);
    $account = $this->createUser(['administer oda data']);

    foreach (['view', 'update', 'delete'] as $operation) {
      $this->assertTrue($entity->access($operation, $account), "Can $operation.");
    }
    $this->assertTrue($this->createAccess($entity_type_id, $account), 'Can create.');
  }

  /**
   * Provides the three entity type IDs.
   */
  public static function provideEntityTypes(): \Iterator {
    yield 'area' => ['oda_area'];
    yield 'indicator' => ['oda_indicator'];
    yield 'observation' => ['oda_observation'];
  }

  /**
   * Creates one saved entity of the given type.
   */
  protected function createSampleEntity(string $entity_type_id): mixed {
    $area = $this->createArea('BRA', 'Brazil');
    $indicator = $this->createIndicator('SP.POP.TOTL', 'Population, total');

    return match ($entity_type_id) {
      'oda_area' => $area,
      'oda_indicator' => $indicator,
      'oda_observation' => $this->saveObservation($indicator->id(), $area->id()),
      default => throw new \InvalidArgumentException("Unknown entity type $entity_type_id."),
    };
  }

  /**
   * Saves an observation and returns it.
   */
  protected function saveObservation(int|string $indicator_id, int|string $area_id): Observation {
    $observation = Observation::create([
      'indicator' => $indicator_id,
      'area' => $area_id,
      'period' => '2022',
      'value' => 1.0,
      'fetched' => 1700000000,
    ]);
    $observation->save();
    return $observation;
  }

  /**
   * Checks whether an account may create an entity of the given type.
   */
  protected function createAccess(string $entity_type_id, mixed $account): bool {
    return $this->container->get('entity_type.manager')
      ->getAccessControlHandler($entity_type_id)
      ->createAccess(NULL, $account);
  }

}
