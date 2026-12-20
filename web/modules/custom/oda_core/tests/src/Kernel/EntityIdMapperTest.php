<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_core\Traits\OdaDataTrait;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Entity\Indicator;
use Drupal\oda_core\Mapping\EntityIdMapper;
use Drupal\oda_core\Mapping\EntityIdMapperInterface;
use Drupal\oda_core\Mapping\MappingFailure;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the mapping of external codes to the IDs of stored entities.
 *
 * These tests use the real database. What they must show:
 * - a code maps to the ID of the entity that has that code, and never to
 *   another entity;
 * - a code that cannot be mapped is reported with a reason;
 * - mapping reads and writes nothing.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class EntityIdMapperTest extends KernelTestBase {

  use OdaDataTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('oda_area');
    $this->installEntitySchema('oda_indicator');
  }

  /**
   * Returns the mapper as Drupal builds it.
   */
  private function mapper(): EntityIdMapperInterface {
    return $this->container->get('oda_core.entity_id_mapper');
  }

  /**
   * Returns the database connection.
   */
  private function database(): Connection {
    return $this->container->get('database');
  }

  /**
   * Returns every row of the area and indicator tables, as text.
   *
   * Comparing two of these shows whether anything in the tables changed.
   */
  private function snapshot(): string {
    $rows = [];
    foreach (['oda_area', 'oda_indicator'] as $table) {
      $statement = $this->database()->select($table, 't')->fields('t')->orderBy('id')->execute();
      $this->assertNotNull($statement);
      $rows[$table] = $statement->fetchAll();
    }
    return json_encode($rows, JSON_THROW_ON_ERROR);
  }

  /**
   * Tests that the mapper is a registered service.
   */
  public function testMapperIsRegistered(): void {
    $this->assertInstanceOf(EntityIdMapper::class, $this->mapper());
    $this->assertSame($this->mapper(), $this->container->get(EntityIdMapperInterface::class));
  }

  /**
   * Tests that area codes map to the IDs of the areas that have them.
   */
  public function testMapsAreaCodesToEntityIds(): void {
    $brazil = $this->createArea('BRA', 'Brazil');
    $world = $this->createArea('1W', 'World', Area::TYPE_AGGREGATE);
    $high = $this->createArea('HIC', 'High income', Area::TYPE_AGGREGATE);
    $numeric = $this->createArea('123', 'Digits only');

    $result = $this->mapper()->mapAreas(['BRA', '1W', 'HIC', '123']);

    $this->assertTrue($result->isComplete());
    $this->assertSame((int) $brazil->id(), $result->id('BRA'));
    $this->assertSame((int) $world->id(), $result->id('1W'));
    $this->assertSame((int) $high->id(), $result->id('HIC'));
    $this->assertSame((int) $numeric->id(), $result->id('123'));
    $this->assertCount(4, array_unique(array_map(static fn ($r): int => $r->id, $result->resolved())), 'Four codes, four different entities.');
    $this->assertSame(['BRA', '1W', 'HIC', '123'], array_map(static fn ($r): string => $r->requested, $result->resolved()), 'The order of the request is kept.');
  }

  /**
   * Tests that an unknown area code is reported and maps to nothing.
   */
  public function testUnknownAreaCodeIsReported(): void {
    $brazil = $this->createArea('BRA', 'Brazil');
    $this->createArea('IND', 'India');

    $result = $this->mapper()->mapAreas(['BRA', 'ZZZ']);

    $this->assertFalse($result->isComplete());
    $this->assertSame((int) $brazil->id(), $result->id('BRA'));
    $this->assertNull($result->id('ZZZ'), 'An unknown code is never given another entity.');
    $problem = $result->problem('ZZZ');
    $this->assertNotNull($problem);
    $this->assertSame(MappingFailure::NotFound, $problem->reason);
    $this->assertStringContainsString('"ZZZ"', $problem->message);
    $this->assertSame([], $problem->candidates);
  }

  /**
   * Tests that an area code is looked up in capital letters.
   */
  public function testAreaCodesAreCapitalized(): void {
    $brazil = $this->createArea('BRA', 'Brazil');

    $result = $this->mapper()->mapAreas(['bra', 'Bra', 'BRA']);

    $this->assertTrue($result->isComplete());
    foreach (['bra', 'Bra', 'BRA'] as $requested) {
      $this->assertSame((int) $brazil->id(), $result->id($requested), "The code as requested: $requested.");
    }
    $this->assertSame('BRA', $result->resolved()[0]->code, 'The stored code is reported as it is stored.');
    $this->assertSame('bra', $result->resolved()[0]->requested, 'The code as asked for is kept.');
  }

  /**
   * Tests that an area stored with another case is reported, not used.
   *
   * What the database does with "xyz" and "XYZ" depends on its collation: MySQL
   * and MariaDB ignore case by default and find the row, which is then
   * reported as a case mismatch. A database that distinguishes case does not
   * find it, and the code is reported as not found. The one thing that must
   * hold in both is that the code does not map.
   */
  public function testAreaStoredInAnotherCaseIsNeverUsed(): void {
    $stored = $this->createArea('xyz', 'Stored in lower case');

    $result = $this->mapper()->mapAreas(['XYZ']);

    $this->assertNull($result->id('XYZ'));
    $problem = $result->problem('XYZ');
    $this->assertNotNull($problem);
    $this->assertContains($problem->reason, [MappingFailure::CaseMismatch, MappingFailure::NotFound]);
    if ($problem->reason === MappingFailure::CaseMismatch) {
      $this->assertSame([(int) $stored->id() => 'xyz'], $problem->candidates);
    }
  }

  /**
   * Tests that two areas with one code are reported and none is chosen.
   *
   * The unique key makes this impossible, so the test removes it to imitate a
   * table that was changed behind the application's back.
   */
  public function testDuplicateAreaCodesAreAmbiguous(): void {
    $this->database()->schema()->dropUniqueKey('oda_area', 'oda_area__code');
    $first = $this->createArea('BRA', 'Brazil');
    $second = $this->createArea('BRA', 'Brazil again');
    $this->createArea('IND', 'India');

    $result = $this->mapper()->mapAreas(['BRA', 'IND']);

    $this->assertNull($result->id('BRA'), 'No choice is made between two areas.');
    $problem = $result->problem('BRA');
    $this->assertNotNull($problem);
    $this->assertSame(MappingFailure::Ambiguous, $problem->reason);
    $this->assertSame([(int) $first->id(), (int) $second->id()], array_keys($problem->candidates));
    $this->assertStringContainsString('2 areas', $problem->message);
    $this->assertNotNull($result->id('IND'), 'The other codes are not held back.');
  }

  /**
   * Tests that indicator codes map within one provider.
   */
  public function testMapsIndicatorCodesPerProvider(): void {
    $population = $this->createIndicator('SP.POP.TOTL', 'Population', 'worldbank');
    $gdp = $this->createIndicator('NY.GDP.MKTP.CD', 'GDP', 'worldbank');
    $other = $this->createIndicator('SP.POP.TOTL', 'Population (other source)', 'other');

    $worldbank = $this->mapper()->mapIndicators('worldbank', ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);
    $elsewhere = $this->mapper()->mapIndicators('other', ['SP.POP.TOTL', 'NY.GDP.MKTP.CD']);

    $this->assertTrue($worldbank->isComplete());
    $this->assertSame((int) $population->id(), $worldbank->id('SP.POP.TOTL'));
    $this->assertSame((int) $gdp->id(), $worldbank->id('NY.GDP.MKTP.CD'));
    $this->assertSame((int) $other->id(), $elsewhere->id('SP.POP.TOTL'), 'The same code at another provider is another indicator.');
    $this->assertNull($elsewhere->id('NY.GDP.MKTP.CD'), 'A code that exists only at another provider does not map.');
    $this->assertSame(MappingFailure::NotFound, $elsewhere->problem('NY.GDP.MKTP.CD')?->reason);
  }

  /**
   * Tests that an unknown indicator code is reported and maps to nothing.
   */
  public function testUnknownIndicatorCodeIsReported(): void {
    $this->createIndicator('SP.POP.TOTL', 'Population', 'worldbank');

    $result = $this->mapper()->mapIndicators('worldbank', ['SP.POP.TOTL', 'NOT.A.CODE']);

    $this->assertNotNull($result->id('SP.POP.TOTL'));
    $this->assertNull($result->id('NOT.A.CODE'));
    $problem = $result->problem('NOT.A.CODE');
    $this->assertNotNull($problem);
    $this->assertSame(MappingFailure::NotFound, $problem->reason);
    $this->assertStringContainsString('worldbank', $problem->message);
  }

  /**
   * Tests that indicator codes are not given another case.
   */
  public function testIndicatorCodesAreMatchedExactly(): void {
    $population = $this->createIndicator('SP.POP.TOTL', 'Population', 'worldbank');

    $result = $this->mapper()->mapIndicators('worldbank', ['sp.pop.totl', 'SP.POP.TOTL']);

    $this->assertSame((int) $population->id(), $result->id('SP.POP.TOTL'));
    $this->assertNull($result->id('sp.pop.totl'), 'A code in another case is not the same code.');
    $problem = $result->problem('sp.pop.totl');
    $this->assertNotNull($problem);
    $this->assertContains($problem->reason, [MappingFailure::CaseMismatch, MappingFailure::NotFound]);
  }

  /**
   * Tests that the provider ID is matched exactly too.
   */
  public function testProviderIsMatchedExactly(): void {
    $this->createIndicator('SP.POP.TOTL', 'Population', 'worldbank');

    $result = $this->mapper()->mapIndicators('WorldBank', ['SP.POP.TOTL']);

    $this->assertNull($result->id('SP.POP.TOTL'), 'A provider in another case is another provider.');
  }

  /**
   * Tests that two indicators with one code and provider are reported.
   */
  public function testDuplicateIndicatorCodesAreAmbiguous(): void {
    $this->database()->schema()->dropUniqueKey('oda_indicator', 'oda_indicator__provider_code');
    $first = $this->createIndicator('SP.POP.TOTL', 'Population', 'worldbank');
    $second = $this->createIndicator('SP.POP.TOTL', 'Population again', 'worldbank');
    $other = $this->createIndicator('SP.POP.TOTL', 'Population elsewhere', 'other');

    $result = $this->mapper()->mapIndicators('worldbank', ['SP.POP.TOTL']);

    $this->assertNull($result->id('SP.POP.TOTL'));
    $problem = $result->problem('SP.POP.TOTL');
    $this->assertNotNull($problem);
    $this->assertSame(MappingFailure::Ambiguous, $problem->reason);
    $this->assertSame([(int) $first->id(), (int) $second->id()], array_keys($problem->candidates), 'The indicator of the other provider is not a candidate.');
    $this->assertNotContains((int) $other->id(), array_keys($problem->candidates));
  }

  /**
   * Tests that codes that cannot be codes are rejected without a lookup.
   */
  public function testInvalidCodesAreReported(): void {
    $this->createArea('BRA', 'Brazil');

    $bad = ['', ' BRA', "B\nRA", 'BR A', str_repeat('A', EntityIdMapper::MAX_CODE_LENGTH + 1)];
    Database::startLog('mapper_invalid');
    $result = $this->mapper()->mapAreas($bad);
    $log = Database::getLog('mapper_invalid');

    $this->assertCount(5, $result->unresolved());
    foreach ($bad as $code) {
      $this->assertSame(MappingFailure::InvalidCode, $result->problem($code)?->reason, 'Code: ' . json_encode(substr($code, 0, 12)));
    }
    $this->assertSame([], $log, 'No query was needed: nothing valid was asked for.');
  }

  /**
   * Tests that a provider ID that cannot be one is refused.
   */
  public function testRefusesAnUnusableProvider(): void {
    $this->expectException(\InvalidArgumentException::class);

    $this->mapper()->mapIndicators('', ['SP.POP.TOTL']);
  }

  /**
   * Tests that an empty list gives an empty, complete result and no query.
   */
  public function testEmptyRequest(): void {
    Database::startLog('mapper_empty');
    $areas = $this->mapper()->mapAreas([]);
    $indicators = $this->mapper()->mapIndicators('worldbank', []);
    $log = Database::getLog('mapper_empty');

    $this->assertSame(0, $areas->count());
    $this->assertTrue($areas->isComplete());
    $this->assertSame(0, $indicators->count());
    $this->assertSame([], $log);
  }

  /**
   * Tests that a repeated code is looked up and reported once.
   */
  public function testRepeatedCodesAreCombined(): void {
    $this->createArea('BRA', 'Brazil');

    $result = $this->mapper()->mapAreas(['BRA', 'BRA', 'ZZZ', 'ZZZ']);

    $this->assertSame(2, $result->count());
    $this->assertCount(1, $result->resolved());
    $this->assertCount(1, $result->unresolved());
  }

  /**
   * Tests that many codes take a few queries, not one query each.
   */
  public function testManyCodesNeedFewQueries(): void {
    $codes = [];
    for ($i = 0; $i < 410; $i++) {
      $code = sprintf('A%03d', $i);
      $this->createArea($code, "Area $i");
      $codes[] = $code;
    }
    // Some codes that do not exist, in the middle and at the end.
    $codes[] = 'NOPE';
    $codes[] = 'NONE';

    Database::startLog('mapper_batches');
    $result = $this->mapper()->mapAreas($codes);
    $log = Database::getLog('mapper_batches');

    $this->assertSame(412, $result->count());
    $this->assertCount(410, $result->resolved());
    $this->assertCount(2, $result->unresolved());
    $selects = array_filter($log, static fn (array $q): bool => str_contains((string) $q['query'], 'oda_area'));
    $this->assertCount((int) ceil(412 / EntityIdMapper::BATCH_SIZE), $selects, 'One query for each batch of codes.');
    $ids = array_map(static fn ($r): int => $r->id, $result->resolved());
    $this->assertSame($ids, array_values(array_unique($ids)), 'No two codes share an ID.');
  }

  /**
   * Tests that mapping only reads.
   *
   * It maps known, unknown, odd and ambiguous codes of both kinds, and then
   * checks three things: the tables are identical, no query was anything but a
   * SELECT, and no entity was created.
   */
  public function testMappingIsReadOnly(): void {
    $this->createArea('BRA', 'Brazil');
    $this->createArea('xyz', 'Lower case');
    $this->createIndicator('SP.POP.TOTL', 'Population', 'worldbank');
    $before = $this->snapshot();
    $areas_before = Area::loadMultiple();
    $indicators_before = Indicator::loadMultiple();

    Database::startLog('mapper_readonly');
    $this->mapper()->mapAreas(['BRA', 'bra', 'ZZZ', 'XYZ', 'HIC', ' bad']);
    $this->mapper()->mapIndicators('worldbank', ['SP.POP.TOTL', 'sp.pop.totl', 'NOT.A.CODE']);
    $this->mapper()->mapIndicators('unknown_provider', ['SP.POP.TOTL']);
    $log = Database::getLog('mapper_readonly');

    $this->assertNotEmpty($log, 'The test did look at the database.');
    foreach ($log as $entry) {
      $this->assertMatchesRegularExpression('/^\s*SELECT\b/i', (string) $entry['query'], 'Only reads are allowed.');
    }
    $this->assertSame($before, $this->snapshot(), 'No row changed, was added or was removed.');
    $this->assertSame(array_keys($areas_before), array_keys(Area::loadMultiple()), 'No area was created or deleted.');
    $this->assertSame(array_keys($indicators_before), array_keys(Indicator::loadMultiple()), 'No indicator was created or deleted.');
    $this->assertCount(2, Area::loadMultiple());
    $this->assertCount(1, Indicator::loadMultiple());
  }

}
