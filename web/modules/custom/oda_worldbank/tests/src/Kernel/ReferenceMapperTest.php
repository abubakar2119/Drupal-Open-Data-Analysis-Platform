<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Kernel;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_worldbank\Support\LookupTrait;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Entity\Indicator;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_worldbank\Lookup\AreaDirectory;
use Drupal\oda_worldbank\Lookup\AreaMetadata;
use Drupal\oda_worldbank\Lookup\AreaReference;
use Drupal\oda_worldbank\Lookup\IndicatorMetadata;
use Drupal\oda_worldbank\Lookup\MappingEntry;
use Drupal\oda_worldbank\Lookup\MappingStatus;
use Drupal\oda_worldbank\Lookup\MetadataLookup;
use Drupal\oda_worldbank\Lookup\ReferenceMapper;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the whole lookup and mapping, as Drupal wires it, with real entities.
 *
 * Only the HTTP client is made up. The lookup, the mapper and the entity
 * storage are the real ones. What these tests must show:
 * - what the World Bank names is matched to the stored entity with that code,
 *   and to no other;
 * - the five income groups are found by the 2-letter code that data gives them,
 *   and are aggregates;
 * - everything that cannot be mapped is reported with its reason;
 * - nothing is created or changed.
 */
#[Group('oda_worldbank')]
#[RunTestsInSeparateProcesses]
class ReferenceMapperTest extends KernelTestBase {

  use LookupTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_worldbank'];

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
  private function referenceMapper(): ReferenceMapper {
    return $this->container->get('oda_worldbank.reference_mapper');
  }

  /**
   * Returns the lookup as Drupal builds it, answered from the given list.
   *
   * @param array<mixed> $queue
   *   Responses, or exceptions to throw.
   */
  private function wiredLookup(array $queue): MetadataLookup {
    // Replace the client before anything that depends on it is created.
    $this->container->set('http_client', $this->mockClient($queue));
    return $this->container->get('oda_worldbank.metadata_lookup');
  }

  /**
   * Creates and saves an area, as test data.
   */
  private function createArea(string $code, string $name, string $type = Area::TYPE_COUNTRY): int {
    $area = Area::create(['code' => $code, 'name' => $name, 'type' => $type]);
    $area->save();
    return (int) $area->id();
  }

  /**
   * Creates and saves an indicator, as test data.
   */
  private function createIndicator(string $provider, string $code, string $name): int {
    $indicator = Indicator::create(['provider' => $provider, 'code' => $code, 'name' => $name]);
    $indicator->save();
    return (int) $indicator->id();
  }

  /**
   * Returns the database connection.
   */
  private function database(): Connection {
    return $this->container->get('database');
  }

  /**
   * Returns every row of the area and indicator tables, as text.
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
   * Returns entries by what was requested.
   *
   * @param list<\Drupal\oda_worldbank\Lookup\MappingEntry> $entries
   *   The entries.
   *
   * @return array<string, \Drupal\oda_worldbank\Lookup\MappingEntry>
   *   The entries, keyed by what was requested.
   */
  private static function byRequest(array $entries): array {
    $by_request = [];
    foreach ($entries as $entry) {
      $by_request[$entry->requested] = $entry;
    }
    return $by_request;
  }

  /**
   * Returns the real areas list, fetched through the wired lookup.
   */
  private function realDirectory(): AreaDirectory {
    return $this->wiredLookup([self::jsonResponse(self::fixtureBody('areas-all.json'))])->areas();
  }

  /**
   * Tests that income groups map to the stored area with the group's code.
   *
   * The data says "XD" and gives no 3-letter code. The areas list says XD is
   * "HIC", and the stored area with the code HIC is the one found.
   */
  public function testMapsAnIncomeGroupToTheStoredArea(): void {
    $brazil = $this->createArea('BRA', 'Brazil');
    $high_income = $this->createArea('HIC', 'High income', Area::TYPE_AGGREGATE);
    $world = $this->createArea('WLD', 'World', Area::TYPE_AGGREGATE);
    $directory = $this->realDirectory();
    $references = AreaReference::distinctIn(self::rawResponse('observations-income-groups.json', DataKind::Observations));

    $entries = self::byRequest($this->referenceMapper()->mapAreas($directory, $references));

    $this->assertSame(['BRA', 'XD (High income)', 'XY (Not classified)', 'XT (Upper middle income)', 'WLD'], array_keys($entries));
    $this->assertSame(MappingStatus::Mapped, $entries['BRA']->status);
    $this->assertSame($brazil, $entries['BRA']->entityId);
    $this->assertSame(MappingStatus::Mapped, $entries['XD (High income)']->status);
    $this->assertSame('HIC', $entries['XD (High income)']->code);
    $this->assertSame($high_income, $entries['XD (High income)']->entityId);
    $this->assertSame($world, $entries['WLD']->entityId);

    // The other two groups are known to the World Bank, but not stored. They
    // are reported with what a later step would need to create them.
    foreach (['XY (Not classified)' => 'INX', 'XT (Upper middle income)' => 'UMC'] as $request => $code) {
      $entry = $entries[$request];
      $this->assertSame(MappingStatus::MissingEntity, $entry->status, $request);
      $this->assertSame($code, $entry->code);
      $this->assertNull($entry->entityId, 'No ID is made up for an area that is not stored.');
      $this->assertInstanceOf(AreaMetadata::class, $entry->metadata);
      $this->assertSame(Area::TYPE_AGGREGATE, $entry->metadata->type, 'An income group is an aggregate, not a country.');
      $this->assertStringContainsString($code, $entry->message);
    }
    $this->assertCount(3, Area::loadMultiple(), 'No area was created.');
  }

  /**
   * Tests every income group, from the data to the entity, end to end.
   *
   * The areas are created here from the metadata, as test data, in the way a
   * later step would. Then every observation of the data response is kept by
   * the normalizer and every area it names maps to its own entity.
   */
  public function testNoIncomeGroupObservationIsLostBetweenDataAndEntity(): void {
    $directory = $this->realDirectory();
    $ids = [];
    foreach (['BRA', 'HIC', 'INX', 'UMC', 'WLD'] as $code) {
      $area = $directory->get($code);
      $this->assertNotNull($area, "The areas list has $code.");
      $this->assertNotNull($area->type, "The list says what $code is.");
      $ids[$code] = $this->createArea($area->code, $area->name, $area->type);
    }
    $response = self::rawResponse('observations-income-groups.json', DataKind::Observations);

    $entries = $this->referenceMapper()->mapAreas($directory, AreaReference::distinctIn($response));
    $rows = (new Normalizer())->normalize($response, $directory)->observations;

    $this->assertCount(5, $entries);
    foreach ($entries as $entry) {
      $this->assertSame(MappingStatus::Mapped, $entry->status, $entry->message);
    }
    $this->assertCount(5, $rows, 'No observation was left out.');
    $mapped = array_column($entries, 'entityId', 'code');
    foreach ($rows as $row) {
      $this->assertSame($ids[$row['area']], $mapped[$row['area']], 'The area of every row maps to its own entity.');
    }
    // The five that have no 3-letter code in the data, or none the platform
    // would have used, are aggregates in the store. The country is a country.
    foreach (['HIC', 'INX', 'UMC', 'WLD'] as $code) {
      $this->assertSame(Area::TYPE_AGGREGATE, Area::load($ids[$code])?->get('type')->value, $code);
    }
    $this->assertSame(Area::TYPE_COUNTRY, Area::load($ids['BRA'])?->get('type')->value);
  }

  /**
   * Tests that a code the World Bank does not know is unresolved.
   */
  public function testAnAreaTheWorldBankDoesNotKnowIsUnresolved(): void {
    $this->createArea('BRA', 'Brazil');
    $directory = $this->realDirectory();

    Database::startLog('reference_unknown');
    $entries = $this->referenceMapper()->mapAreas($directory, [
      AreaReference::fromCode('QQQ'),
      AreaReference::fromCode('QQ'),
      new AreaReference('', '', 'Nameless'),
    ]);
    $log = Database::getLog('reference_unknown');

    foreach ($entries as $entry) {
      $this->assertSame(MappingStatus::Unresolved, $entry->status);
      $this->assertNull($entry->entityId);
      $this->assertNull($entry->code, 'No code is made up.');
    }
    $this->assertStringContainsString('no area with the code QQQ', $entries[0]->message);
    $this->assertStringContainsString('2-letter code QQ', $entries[1]->message);
    $this->assertSame([], $log, 'Nothing needed to be looked up in the store.');
  }

  /**
   * Tests that conflicting records in the list are unresolved, not guessed.
   */
  public function testConflictInTheListIsUnresolved(): void {
    $this->createArea('AAA', 'Stored area');
    $directory = $this->wiredLookup([self::jsonResponse(self::fixtureBody('areas-duplicate-codes.json'))])->areas();

    $entries = $this->referenceMapper()->mapAreas($directory, [
      AreaReference::fromCode('AAA'),
      new AreaReference('', 'ZZ'),
    ]);

    $this->assertSame(MappingStatus::Unresolved, $entries[0]->status, 'A stored area with that code does not settle which record is right.');
    $this->assertNull($entries[0]->entityId);
    $this->assertSame(MappingStatus::Unresolved, $entries[1]->status);
    $this->assertStringContainsString('XX1, XX2', $entries[1]->message);
  }

  /**
   * Tests that two stored areas with one code are reported as ambiguous.
   */
  public function testStoredDuplicatesAreAmbiguous(): void {
    $this->database()->schema()->dropUniqueKey('oda_area', 'oda_area__code');
    $this->createArea('BRA', 'Brazil');
    $this->createArea('BRA', 'Brazil again');

    $entries = $this->referenceMapper()->mapAreas($this->realDirectory(), [AreaReference::fromCode('BRA')]);

    $this->assertSame(MappingStatus::Ambiguous, $entries[0]->status);
    $this->assertNull($entries[0]->entityId, 'No choice is made between the two.');
    $this->assertSame('BRA', $entries[0]->code);
    $this->assertStringContainsString('2 areas', $entries[0]->message);
  }

  /**
   * Tests that an area stored with another case never maps.
   */
  public function testAnAreaStoredInAnotherCaseNeverMaps(): void {
    $this->createArea('hic', 'Stored in lower case', Area::TYPE_AGGREGATE);

    $entries = $this->referenceMapper()->mapAreas($this->realDirectory(), [new AreaReference('', 'XD')]);

    $this->assertNotSame(MappingStatus::Mapped, $entries[0]->status);
    $this->assertContains($entries[0]->status, [MappingStatus::Rejected, MappingStatus::MissingEntity], 'Depending on whether the database ignores case.');
    $this->assertNull($entries[0]->entityId);
  }

  /**
   * Tests that indicators map when stored, and the rest is reported.
   */
  public function testMapsIndicators(): void {
    $population = $this->createIndicator('worldbank', 'SP.POP.TOTL', 'Population, total');
    $this->createIndicator('other', 'NY.GDP.MKTP.CD', 'GDP at another provider');
    $gdp = self::populationRecord();
    $gdp['id'] = 'NY.GDP.MKTP.CD';
    $gdp['name'] = 'GDP (current US$)';
    $lookup = $this->wiredLookup([
      self::jsonResponse(self::fixtureBody('indicator-population.json')),
      self::jsonResponse(self::fixtureBody('error-invalid-value.json')),
      self::jsonResponse(json_encode([['page' => 1, 'pages' => 1, 'per_page' => '50', 'total' => 1], [$gdp]], JSON_THROW_ON_ERROR)),
    ]);

    $result = $lookup->indicators(['SP.POP.TOTL', 'NOT.A.CODE', 'NY.GDP.MKTP.CD']);
    $entries = self::byRequest($this->referenceMapper()->mapIndicators($result));

    $this->assertSame(['SP.POP.TOTL', 'NOT.A.CODE', 'NY.GDP.MKTP.CD'], array_keys($entries));
    $this->assertSame(MappingStatus::Mapped, $entries['SP.POP.TOTL']->status);
    $this->assertSame($population, $entries['SP.POP.TOTL']->entityId);
    $this->assertInstanceOf(IndicatorMetadata::class, $entries['SP.POP.TOTL']->metadata);
    $this->assertSame(MappingStatus::Unresolved, $entries['NOT.A.CODE']->status);
    $this->assertNull($entries['NOT.A.CODE']->entityId);
    $this->assertStringContainsString('120', $entries['NOT.A.CODE']->message, 'The API\'s own message is kept.');
    // The code exists at another provider, which is not this one.
    $this->assertSame(MappingStatus::MissingEntity, $entries['NY.GDP.MKTP.CD']->status);
    $this->assertNull($entries['NY.GDP.MKTP.CD']->entityId);
    $this->assertSame('GDP (current US$)', $entries['NY.GDP.MKTP.CD']->metadata?->name);
  }

  /**
   * Tests that two stored indicators with one code are reported as ambiguous.
   */
  public function testStoredDuplicateIndicatorsAreAmbiguous(): void {
    $this->database()->schema()->dropUniqueKey('oda_indicator', 'oda_indicator__provider_code');
    $this->createIndicator('worldbank', 'SP.POP.TOTL', 'Population, total');
    $this->createIndicator('worldbank', 'SP.POP.TOTL', 'Population, total again');
    $lookup = $this->wiredLookup([self::jsonResponse(self::fixtureBody('indicator-population.json'))]);

    $entries = $this->referenceMapper()->mapIndicators($lookup->indicators(['SP.POP.TOTL']));

    $this->assertSame(MappingStatus::Ambiguous, $entries[0]->status);
    $this->assertNull($entries[0]->entityId);
  }

  /**
   * Tests that the whole chain only reads.
   *
   * It fetches the list and indicators (made-up answers), resolves and maps
   * areas of every kind of outcome, and maps indicators. Then it checks the
   * tables, the entities and the queries.
   */
  public function testLookupAndMappingCreateAndChangeNothing(): void {
    $this->createArea('BRA', 'Brazil');
    $this->createArea('HIC', 'High income', Area::TYPE_AGGREGATE);
    $this->createIndicator('worldbank', 'SP.POP.TOTL', 'Population, total');
    $before = $this->snapshot();
    $areas_before = array_keys(Area::loadMultiple());
    $indicators_before = array_keys(Indicator::loadMultiple());

    $lookup = $this->wiredLookup([
      self::jsonResponse(self::fixtureBody('areas-all.json')),
      self::jsonResponse(self::fixtureBody('indicator-population.json')),
      self::jsonResponse(self::fixtureBody('error-invalid-value.json')),
    ]);
    Database::startLog('reference_readonly');
    $directory = $lookup->areas();
    $areas = $this->referenceMapper()->mapAreas($directory, [
      AreaReference::fromCode('BRA'),
      new AreaReference('', 'XD', 'High income'),
      new AreaReference('', 'XM', 'Low income'),
      AreaReference::fromCode('QQQ'),
    ]);
    $indicators = $this->referenceMapper()->mapIndicators($lookup->indicators(['SP.POP.TOTL', 'NOT.A.CODE']));
    $log = Database::getLog('reference_readonly');

    $this->assertSame(
      [MappingStatus::Mapped, MappingStatus::Mapped, MappingStatus::MissingEntity, MappingStatus::Unresolved],
      array_map(static fn (MappingEntry $e): MappingStatus => $e->status, $areas),
    );
    $this->assertSame(
      [MappingStatus::Mapped, MappingStatus::Unresolved],
      array_map(static fn (MappingEntry $e): MappingStatus => $e->status, $indicators),
    );
    $this->assertNotEmpty($log);
    foreach ($log as $entry) {
      $this->assertMatchesRegularExpression('/^\s*SELECT\b/i', (string) $entry['query'], 'Only reads are allowed.');
    }
    $this->assertSame($before, $this->snapshot(), 'No row of the area and indicator tables changed.');
    $this->assertSame($areas_before, array_keys(Area::loadMultiple()), 'No area was created.');
    $this->assertSame($indicators_before, array_keys(Indicator::loadMultiple()), 'No indicator was created.');
    $this->assertSame(0, $this->answersLeft());
  }

  /**
   * Returns the record of SP.POP.TOTL from the saved response.
   *
   * @return array<string, mixed>
   *   The record.
   */
  private static function populationRecord(): array {
    return self::fixtureDecoded('indicator-population.json')[1][0];
  }

}
