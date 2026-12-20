<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\Tests\oda_worldbank\Support\LookupTrait;
use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Metadata\AreaDescriptor;
use Drupal\oda_core\Metadata\IndicatorDescriptor;
use Drupal\oda_core\Metadata\MetadataAwareProviderInterface;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Metadata\MetadataFailure;
use Drupal\oda_core\Metadata\MetadataProblem;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Plan\ImportPlanner;
use Drupal\oda_import\Plan\ObservationScope;
use Drupal\oda_import\Plan\PlanStatus;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;
use Drupal\oda_worldbank\Lookup\AreaReference;
use Drupal\oda_worldbank\Lookup\MappingStatus;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the planning of an import for the World Bank, from end to end.
 *
 * The real planner, synchronizer, mapper, plugin manager and World Bank
 * provider are used, with the real database. Only the HTTP client is replaced:
 * it answers from the saved responses and fails the test if it is asked for
 * more than it holds. So these tests also show that planning fetches no
 * observation: no answer for it is ever given.
 *
 * The importer knows nothing about the World Bank. These tests are here, and
 * not in the importer's own tests of the planner, because they are the proof
 * that a real provider and the neutral importer work together.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class WorldBankPlanningTest extends KernelTestBase {

  use ImportTestTrait;
  use LookupTrait;

  /**
   * The income groups the World Bank lists, by the code its data uses.
   *
   * This is what the tests expect. The code under test must not hold it.
   */
  private const INCOME_GROUPS = [
    'XD' => ['HIC', 'High income'],
    'XM' => ['LIC', 'Low income'],
    'XN' => ['LMC', 'Lower middle income'],
    'XT' => ['UMC', 'Upper middle income'],
    'XY' => ['INX', 'Not classified'],
  ];

  /**
   * Every class a plan is allowed to be made of.
   *
   * A plan travels in a queue item, which is serialized PHP. These are the
   * classes it may hold, and all of them are plain read-only data.
   */
  private const PLAN_CLASSES = [
    ImportPlan::class,
    PlanStatus::class,
    ObservationScope::class,
    DataRequest::class,
    DataKind::class,
    MetadataEntry::class,
    EntryStatus::class,
    MetadataDescription::class,
    AreaDescriptor::class,
    IndicatorDescriptor::class,
    MetadataProblem::class,
    MetadataFailure::class,
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_import', 'oda_worldbank', 'oda_core_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTables();
  }

  /**
   * Makes the importer's planner, with an API that answers from a list.
   *
   * @param array<mixed> $queue
   *   Responses, or exceptions to throw, in the order they are asked for.
   */
  private function planWith(array $queue): ImportPlanner {
    // Replace the client before anything that depends on it is created.
    $this->container->set('http_client', $this->mockClient($queue));
    return $this->container->get('oda_import.planner');
  }

  /**
   * Makes the answers for a description: the areas list, then each indicator.
   *
   * @param string ...$fixtures
   *   The fixtures, in the order they are fetched.
   *
   * @return list<\GuzzleHttp\Psr7\Response>
   *   The answers.
   */
  private static function answers(string ...$fixtures): array {
    return array_values(array_map(
      static fn (string $fixture): Response => self::jsonResponse(self::fixtureBody($fixture)),
      $fixtures,
    ));
  }

  /**
   * Returns the World Bank provider as Drupal builds it.
   */
  private function provider(): MetadataAwareProviderInterface {
    $provider = $this->container->get('plugin.manager.oda_data_provider')->createInstance('worldbank');
    $this->assertInstanceOf(MetadataAwareProviderInterface::class, $provider);
    return $provider;
  }

  /**
   * Makes a response for the five income groups, from a real record.
   *
   * No saved response holds all five. The record of one group is copied, with
   * the code and the name of each group of the areas list, and a value each.
   */
  private function incomeGroupResponse(): RawResponse {
    $decoded = self::fixtureDecoded('observations-income-groups.json');
    $template = $decoded[1][1];
    $records = [];
    foreach (self::INCOME_GROUPS as $iso2 => [, $name]) {
      $record = $template;
      $record['country'] = ['id' => $iso2, 'value' => $name];
      $record['value'] = 1000 + count($records);
      $records[] = $record;
    }
    $decoded[0]['total'] = 5;
    $decoded[1] = $records;
    return self::rawResponseFrom($decoded, DataKind::Observations);
  }

  /**
   * Tests a plan for countries: what is created, and what is requested.
   */
  public function testPlansAnImportForCountries(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));
    $record = self::fixtureDecoded('indicator-population.json')[1][0];

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'IND'], '2019', '2021'));

    $this->assertSame(PlanStatus::Ready, $plan->status);
    $this->assertSame([
      'BRA' => ['name' => 'Brazil', 'type' => 'country'],
      'IND' => ['name' => 'India', 'type' => 'country'],
    ], $this->storedAreas());
    $this->assertSame(['worldbank:SP.POP.TOTL' => 'Population, total'], $this->storedIndicators());
    $indicator = $this->rows('oda_indicator')[0];
    $this->assertSame('World Development Indicators', $indicator['source']);
    $this->assertSame($record['sourceNote'], $indicator['description']);

    $this->assertCount(1, $plan->requests);
    $this->assertSame(['SP.POP.TOTL'], $plan->requests[0]->indicators);
    $this->assertSame(['BRA', 'IND'], $plan->requests[0]->areas);
    $this->assertSame(6, $plan->expected->maxObservations);
    $this->assertCount(0, $this->mockHandler, 'The areas list and the indicator were fetched, and nothing else.');
    $this->assertSame([], $this->rows('oda_observation'));
  }

  /**
   * Tests that areas asked for by 2-letter code are stored under the 3-letter.
   */
  public function testTwoLetterCodesAreStoredUnderTheThreeLetterCode(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['BR', 'IN'], '2020'));

    $this->assertSame(['BRA', 'IND'], array_keys($this->storedAreas()));
    $this->assertNotNull($plan->areaId('BRA'));
    $this->assertSame(['BR', 'IN'], $plan->requests[0]->areas, 'The request keeps the codes the user gave.');
    $this->assertSame(['BR'], $this->entryFor($plan->areas, 'BR')->aliases, 'The 2-letter code is kept in the plan.');
  }

  /**
   * Tests that all five income groups are planned and stored as aggregates.
   */
  public function testPlansTheFiveIncomeGroupsAsAggregates(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], array_keys(self::INCOME_GROUPS), '2022'));

    $this->assertSame(PlanStatus::Ready, $plan->status);
    $this->assertSame([], $plan->problems(), 'None is left out.');
    $expected = [];
    $ids = [];
    foreach (self::INCOME_GROUPS as $iso2 => [$iso3, $name]) {
      $expected[$iso3] = ['name' => $name, 'type' => 'aggregate'];
      $entry = $this->entryFor($plan->areas, $iso2);
      $this->assertSame(EntryStatus::Created, $entry->status);
      $this->assertSame([$iso3, 'aggregate', [$iso2]], [$entry->code, $entry->type, $entry->aliases]);
      $this->assertNotNull($plan->areaId($iso3), "The ID of $iso3 is known once the plan is made.");
      $ids[] = $plan->areaId($iso3);
    }
    ksort($expected);
    $this->assertSame($expected, $this->storedAreas(), 'The areas are aggregates, not the countries that the entity would make of them by default.');
    $this->assertCount(5, array_unique($ids), 'Each group has its own entity.');
  }

  /**
   * Tests that the plan's IDs are the ones the World Bank mapping gives.
   *
   * The reference mapper of the World Bank module is the other way to find the
   * entity of an area from the code the data uses. The two must agree.
   */
  public function testIncomeGroupIdsAgreeWithTheReferenceMapper(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));
    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], array_keys(self::INCOME_GROUPS), '2022'));
    $references = array_map(AreaReference::fromCode(...), array_keys(self::INCOME_GROUPS));

    $entries = $this->container->get('oda_worldbank.reference_mapper')->mapAreas(self::directoryFrom('areas-all.json'), $references);

    $this->assertCount(5, $entries);
    foreach ($entries as $entry) {
      $this->assertSame(MappingStatus::Mapped, $entry->status, $entry->message);
      $this->assertNotNull($entry->code);
      $this->assertSame($plan->areaId($entry->code), $entry->entityId, "Both find the same entity for {$entry->requested}.");
    }
  }

  /**
   * Tests that income-group observations are kept and can be given entity IDs.
   *
   * This is the step a worker takes after planning: the observations of the
   * income groups have only a 2-letter code, and the description of the plan is
   * what lets the provider say which area each belongs to.
   */
  public function testIncomeGroupObservationsAreKeptAndMapToEntities(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));
    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], array_keys(self::INCOME_GROUPS), '2022'));
    $provider = $this->provider();
    $raw = $this->incomeGroupResponse();

    $result = $provider->normalizeWithMetadata($raw, $plan->metadata);

    $this->assertCount(5, $result->observations, 'None of the five is discarded.');
    foreach ($result->observations as $observation) {
      $area = $observation['area'];
      $indicator = $observation['indicator'];
      $this->assertNotNull($plan->areaId($area), "The observation of $area has an area entity.");
      $this->assertNotNull($plan->indicatorId($indicator), 'And an indicator entity.');
    }
    $codes = array_column($result->observations, 'area');
    sort($codes);
    $this->assertSame(['HIC', 'INX', 'LIC', 'LMC', 'UMC'], $codes);

    // The generic contract is as it was, and still cannot place these rows.
    $generic = $provider->normalize($raw);
    $this->assertSame([], $generic->observations, 'Without the areas list there is no code to give them.');
    $this->assertNotEmpty($generic->warnings, 'And it says so.');
  }

  /**
   * Tests that countries and aggregates are kept as they always were.
   */
  public function testCountryAndAggregateObservationsAreStillNormalized(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));
    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'WLD', 'XD', 'XY', 'XT'], '2022'));
    $provider = $this->provider();
    $raw = self::rawResponse('observations-income-groups.json', DataKind::Observations);

    $with = $provider->normalizeWithMetadata($raw, $plan->metadata);

    $by_area = array_column($with->observations, 'value', 'area');
    $this->assertEquals(
      ['BRA' => 210306415, 'HIC' => 1398750706, 'INX' => NULL, 'UMC' => 3050399474, 'WLD' => 7989371865],
      array_intersect_key($by_area, array_flip(['BRA', 'HIC', 'INX', 'UMC', 'WLD'])),
    );
    $this->assertCount(5, $with->observations);
    foreach (array_keys($by_area) as $area) {
      $this->assertNotNull($plan->areaId((string) $area));
    }
  }

  /**
   * Tests that planning again creates nothing, and changes nothing.
   */
  public function testPlanningAgainCreatesNothing(): void {
    $planner = $this->planWith([
      ...self::answers('areas-all.json', 'indicator-population.json'),
      ...self::answers('areas-all.json', 'indicator-population.json'),
    ]);
    $scope = DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'XD', 'WLD'], '2020', '2022');

    $first = $planner->plan('worldbank', $scope);
    $after_first = $this->snapshot();
    $second = $planner->plan('worldbank', $scope);

    $this->assertSame($after_first, $this->snapshot(), 'The second plan stored nothing.');
    $this->assertSame(4, $first->counts(TRUE)['created'] + $first->counts(FALSE)['created']);
    $this->assertSame(0, $second->counts(TRUE)['created'] + $second->counts(FALSE)['created']);
    $this->assertSame(4, $second->counts(TRUE)['reused'] + $second->counts(FALSE)['reused']);
    foreach (['BRA', 'HIC', 'WLD'] as $code) {
      $this->assertSame($first->areaId($code), $second->areaId($code));
    }
    $this->assertEquals($first->requests, $second->requests);
    $this->assertCount(0, $this->mockHandler);
  }

  /**
   * Tests that an area and an indicator that are not known make a partial plan.
   */
  public function testUnknownAreaAndIndicatorMakePartialPlan(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json', 'error-invalid-value.json'));

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL', 'NOT.AN.INDICATOR'], ['BRA', 'ZZZ'], '2020'));

    $this->assertSame(PlanStatus::Partial, $plan->status);
    $this->assertSame(EntryStatus::Unknown, $this->entryFor($plan->areas, 'ZZZ')->status);
    $this->assertSame(EntryStatus::Unknown, $this->entryFor($plan->indicators, 'NOT.AN.INDICATOR')->status);
    $this->assertCount(1, $plan->requests);
    $this->assertSame(['BRA'], $plan->requests[0]->areas);
    $this->assertSame(['SP.POP.TOTL'], $plan->requests[0]->indicators);
    $this->assertSame(['BRA'], array_keys($this->storedAreas()));
    $this->assertSame(['worldbank:SP.POP.TOTL' => 'Population, total'], $this->storedIndicators());
  }

  /**
   * Tests that an indicator answer that cannot be used is a partial failure.
   */
  public function testUnusableIndicatorAnswerIsPartialFailure(): void {
    $planner = $this->planWith([
      ...self::answers('areas-all.json'),
      self::jsonResponse(self::fixtureBody('malformed-truncated.json')),
    ]);

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2020'));

    $this->assertSame(PlanStatus::Blocked, $plan->status, 'There is nothing to import without an indicator.');
    $this->assertSame(EntryStatus::Unknown, $this->entryFor($plan->indicators, 'SP.POP.TOTL')->status);
    $this->assertSame([], $plan->requests);
    $this->assertSame(['BRA'], array_keys($this->storedAreas()), 'The area was found in the list and is stored.');
    $this->assertSame([], $this->storedIndicators());
  }

  /**
   * Tests that a failure of the API stops the planning with nothing stored.
   *
   * @param string $scenario
   *   What goes wrong: a key of apiFailure().
   * @param class-string<\Throwable> $exception
   *   What must be thrown.
   */
  #[DataProvider('failures')]
  public function testApiFailureStopsPlanningWithNothingStored(string $scenario, string $exception): void {
    $planner = $this->planWith($this->apiFailure($scenario));
    $before = $this->snapshot();

    try {
      $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'IND'], '2020'));
      $this->fail("$exception was expected.");
    }
    catch (\Throwable $e) {
      $this->assertInstanceOf($exception, $e);
    }

    $this->assertSame($before, $this->snapshot(), 'Not even the areas that were found are stored.');
  }

  /**
   * Provides what the API can do wrong.
   *
   * The answers are made inside the test: a test runs in a process of its own,
   * and a response cannot be handed to it.
   *
   * @return array<string, array{0: string, 1: class-string<\Throwable>}>
   *   What goes wrong, and what is thrown for it.
   */
  public static function failures(): array {
    return [
      'the server is down for the areas' => ['areas down', TransportException::class],
      'the connection fails' => ['no connection', TransportException::class],
      'the areas list is cut off' => ['areas cut off', InvalidResponseException::class],
      'the API reports an error for the list' => ['areas error', InvalidResponseException::class],
      'the indicator service fails' => ['indicator down', TransportException::class],
    ];
  }

  /**
   * Makes the answers of an API that goes wrong in a way.
   *
   * @param string $scenario
   *   What goes wrong.
   *
   * @return list<mixed>
   *   Responses, and exceptions to throw.
   */
  private function apiFailure(string $scenario): array {
    return match ($scenario) {
      'areas down' => [new Response(503, [], 'Down')],
      'no connection' => [new ConnectException('No route to host', new Request('GET', 'https://api.worldbank.org/v2/country'))],
      'areas cut off' => [self::jsonResponse(self::fixtureBody('malformed-truncated.json'))],
      'areas error' => [self::jsonResponse(self::fixtureBody('error-invalid-value.json'))],
      'indicator down' => [self::jsonResponse(self::fixtureBody('areas-all.json')), new Response(500, [], 'Down')],
      default => throw new \LogicException("Unknown scenario $scenario."),
    };
  }

  /**
   * Tests that conflicting records of the areas list are not chosen from.
   */
  public function testConflictingAreaRecordsAreNotChosenFrom(): void {
    $planner = $this->planWith(self::answers('areas-duplicate-codes.json', 'indicator-population.json'));

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['AAA', 'IND', 'BRA'], '2020'));

    $conflict = $this->entryFor($plan->areas, 'AAA');
    $this->assertSame(EntryStatus::Ambiguous, $conflict->status);
    $this->assertNull($conflict->entityId);
    $this->assertSame(PlanStatus::Partial, $plan->status);
    $this->assertSame(['BRA', 'IND'], array_keys($this->storedAreas()), 'Brazil twice, the same record, is one area. AAA is not stored.');
    $this->assertSame(['IND', 'BRA'], $plan->requests[0]->areas);
  }

  /**
   * Tests that an indicator the API sends twice, the same, is used once.
   */
  public function testIdenticalIndicatorRecordsAreUsedOnce(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicators-duplicate.json'));

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2020'));

    $this->assertSame(PlanStatus::Ready, $plan->status);
    $this->assertCount(1, $this->rows('oda_indicator'));
    $this->assertNotEmpty($plan->warnings);
  }

  /**
   * Tests a request for every area: all of them are stored once.
   */
  public function testEveryAreaOfTheListIsStoredOnce(): void {
    $planner = $this->planWith([
      ...self::answers('areas-all.json', 'indicator-population.json'),
      ...self::answers('areas-all.json', 'indicator-population.json'),
    ]);
    $scope = DataRequest::observations(['SP.POP.TOTL'], ['all'], '2022');
    $records = self::fixtureDecoded('areas-all.json')[1];

    $plan = $planner->plan('worldbank', $scope);

    $this->assertSame(PlanStatus::Ready, $plan->status);
    $this->assertTrue($plan->expected->everyArea);
    $this->assertSame(['all'], $plan->requests[0]->areas);
    $this->assertSame(count($records), $plan->expected->areas);
    $this->assertCount(count($records), $this->rows('oda_area'));
    $types = array_count_values(array_column($this->storedAreas(), 'type'));
    $this->assertSame(['country' => 217, 'aggregate' => 79], $types);
    foreach (self::INCOME_GROUPS as [$iso3, $name]) {
      $this->assertSame(['name' => $name, 'type' => 'aggregate'], $this->storedAreas()[$iso3]);
    }

    $after_first = $this->snapshot();
    $second = $planner->plan('worldbank', $scope);
    $this->assertSame($after_first, $this->snapshot());
    $this->assertSame(0, $second->counts(TRUE)['created']);
  }

  /**
   * Tests that the requests of a plan are ones the provider accepts.
   *
   * This is what a worker needs: each request is valid, and each has an
   * address, one for each indicator.
   */
  public function testRequestsOfThePlanAreAcceptedByTheProvider(): void {
    $population = self::fixtureDecoded('indicator-population.json');
    $gdp = $population;
    $gdp[1][0]['id'] = 'NY.GDP.MKTP.CD';
    $gdp[1][0]['name'] = 'GDP (current US$)';
    $planner = $this->planWith([
      ...self::answers('areas-all.json', 'indicator-population.json'),
      self::jsonResponse(json_encode($gdp, JSON_THROW_ON_ERROR)),
    ]);

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL', 'NY.GDP.MKTP.CD'], ['BRA', 'IND'], '2019', '2021'));

    $this->assertCount(2, $plan->requests, 'The API takes one indicator for each request: so does the plan.');
    $provider = $this->provider();
    $urls = [];
    foreach ($plan->requests as $request) {
      $provider->validateRequest($request);
      $urls[] = $provider->getRequestUrl($request);
    }
    $this->assertSame([
      'https://api.worldbank.org/v2/country/BRA;IND/indicator/SP.POP.TOTL?format=json&date=2019:2021&page=1',
      'https://api.worldbank.org/v2/country/BRA;IND/indicator/NY.GDP.MKTP.CD?format=json&date=2019:2021&page=1',
    ], $urls);
    $this->assertCount(0, $this->mockHandler, 'The addresses were built and nothing was sent to them.');
  }

  /**
   * Tests that too many indicators are refused before anything is fetched.
   */
  public function testTooManyIndicatorsAreRefusedBeforeAnythingIsFetched(): void {
    $planner = $this->planWith([]);
    $codes = [];
    for ($i = 0; $i < 61; $i++) {
      $codes[] = "IND.$i";
    }
    $before = $this->snapshot();

    try {
      $planner->plan('worldbank', DataRequest::observations($codes, ['BRA'], '2020'));
      $this->fail('More indicators than the lookup allows must be refused.');
    }
    catch (InvalidRequestException $e) {
      $this->assertStringContainsString('At most 60', implode(' ', $e->problems));
    }
    $this->assertSame($before, $this->snapshot());
  }

  /**
   * Tests that a request the World Bank does not accept is refused up front.
   *
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   The request.
   */
  #[DataProvider('refusedRequests')]
  public function testRequestsTheProviderRefusesAreRefusedBeforeAnythingIsFetched(DataRequest $scope): void {
    $planner = $this->planWith([]);
    $before = $this->snapshot();

    try {
      $planner->plan('worldbank', $scope);
      $this->fail('The request must be refused.');
    }
    catch (InvalidRequestException) {
      $this->assertSame($before, $this->snapshot());
    }
    $this->assertCount(0, $this->mockHandler, 'No request was sent.');
  }

  /**
   * Provides requests the World Bank provider refuses.
   *
   * @return array<string, array{0: \Drupal\oda_core\Model\DataRequest}>
   *   The request.
   */
  public static function refusedRequests(): array {
    return [
      'an area code with a slash' => [DataRequest::observations(['SP.POP.TOTL'], ['bra/../etc'], '2020')],
      'an indicator code with a space' => [DataRequest::observations(['SP POP'], ['BRA'], '2020')],
      'a period that is not a period' => [DataRequest::observations(['SP.POP.TOTL'], ['BRA'], 'last year')],
      'every area with another area' => [DataRequest::observations(['SP.POP.TOTL'], ['all', 'BRA'], '2020')],
    ];
  }

  /**
   * Tests that the planner plans for the World Bank and refuses fake_weather.
   *
   * Both providers are enabled. The one that cannot describe its metadata is
   * refused, and it keeps working as a provider.
   */
  public function testPlannerServesWorldBankAndRefusesTheProviderWithoutMetadata(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));

    try {
      $planner->plan('fake_weather', DataRequest::observations(['TEMP'], ['LHR'], '2026M01'));
      $this->fail('A provider that cannot describe its metadata cannot be planned for.');
    }
    catch (InvalidRequestException $e) {
      $this->assertStringContainsString('cannot describe', $e->problems[0]);
    }
    $this->assertSame([], $this->rows('oda_area'));

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2020'));
    $this->assertSame(PlanStatus::Ready, $plan->status);

    $fake = $this->container->get('plugin.manager.oda_data_provider')->createInstance('fake_weather');
    $this->assertInstanceOf(DataProviderInterface::class, $fake);
    $this->assertNotInstanceOf(MetadataAwareProviderInterface::class, $fake);
    $this->assertSame(21.5, $fake->normalize($fake->fetch(DataRequest::observations(['TEMP'], ['LHR'], '2026M01')))->observations[0]['value']);
  }

  /**
   * Tests that planning reads and writes no observation.
   */
  public function testNoObservationIsTouched(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));

    Database::startLog('planning');
    $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], array_keys(self::INCOME_GROUPS), '2022'));
    $log = Database::getLog('planning');

    $this->assertNotEmpty($log);
    foreach ($log as $entry) {
      $this->assertStringNotContainsString('oda_observation', (string) $entry['query']);
    }
    $this->assertSame([], $this->rows('oda_observation'));
  }

  /**
   * Tests that the plan can be shown and kept as plain data.
   */
  public function testPlanIsPlainDataForTheWorldBankToo(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['XD', 'BRA'], '2022'));

    $array = json_decode(json_encode($plan->toArray(), JSON_THROW_ON_ERROR), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('ready', $array['status']);
    $this->assertSame(['aggregate', 'country'], array_column($array['areas'], 'type'));
    $this->assertSame([['XD'], ['BR']], array_column($array['areas'], 'aliases'));
  }

  /**
   * Tests that a plan places every row of the real answer for all areas.
   *
   * The whole job of the plan, on real data: a request for every area, then the
   * real answer for every area of one year (266 rows, 5 of them income groups
   * with no 3-letter code). Every row must come out with the code of a stored
   * entity, and the plan must know that entity's ID.
   */
  public function testPlanPlacesEveryRowOfTheRealAnswerForAllAreas(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));
    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['all'], '2022'));
    $raw = self::rawResponse('observations-all-areas-2022.json', DataKind::Observations);
    $rows = self::fixtureDecoded('observations-all-areas-2022.json')[1];

    $result = $this->provider()->normalizeWithMetadata($raw, $plan->metadata);

    $this->assertCount(count($rows), $result->observations, 'No row of the real answer is left out.');
    foreach ($result->observations as $observation) {
      $code = $observation['area'];
      $this->assertNotNull($plan->areaId($code), "The plan knows the entity of $code.");
      $this->assertNotNull($plan->indicatorId($observation['indicator']));
    }
    foreach (self::INCOME_GROUPS as [$iso3]) {
      $this->assertContains($iso3, array_column($result->observations, 'area'));
    }
  }

  /**
   * Tests that a plan still works after being serialized and restored.
   *
   * A queue item is stored as serialized PHP, so this is how a plan would reach
   * the worker that runs it. Nothing in it may be a service or a connection.
   */
  public function testPlanSurvivesSerializationAndStillPlacesIncomeGroups(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));
    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], array_keys(self::INCOME_GROUPS), '2022'));

    // Only these classes may appear in a plan. Restoring with the list closed
    // proves it holds nothing else: no service, no connection, no entity.
    $restored = unserialize(serialize($plan), ['allowed_classes' => self::PLAN_CLASSES]);

    $this->assertInstanceOf(ImportPlan::class, $restored);
    $this->assertEquals($plan, $restored, 'A plan is plain data, so it comes back as it was.');
    $raw = self::rawResponse('observations-income-groups-live.json', DataKind::Observations);
    $result = $this->provider()->normalizeWithMetadata($raw, $restored->metadata);
    $this->assertCount(5, $result->observations);
    foreach ($result->observations as $observation) {
      $this->assertNotNull($restored->areaId($observation['area']), 'The restored plan still knows the entity.');
    }
  }

  /**
   * Tests that either code of an income group leads to the same entity.
   *
   * The live API accepts both, so the importer must not care which was used.
   */
  public function testEitherCodeOfAnIncomeGroupLeadsToTheSameEntity(): void {
    $planner = $this->planWith([
      ...self::answers('areas-all.json', 'indicator-population.json'),
      ...self::answers('areas-all.json', 'indicator-population.json'),
    ]);

    $by_iso2 = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['XD'], '2022'));
    $by_code = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['HIC'], '2022'));

    $this->assertSame(EntryStatus::Created, $by_iso2->areas[0]->status);
    $this->assertSame(EntryStatus::Reused, $by_code->areas[0]->status, 'The second plan finds the entity of the first.');
    $this->assertSame($by_iso2->areaId('HIC'), $by_code->areaId('HIC'));
    $this->assertSame(['XD'], $by_iso2->requests[0]->areas, 'Each request asks with the name the caller used.');
    $this->assertSame(['HIC'], $by_code->requests[0]->areas);
    // The answer is the same either way, and places the row the same way.
    $raw = self::rawResponse('observations-income-group-single.json', DataKind::Observations);
    foreach ([$by_iso2, $by_code] as $plan) {
      $result = $this->provider()->normalizeWithMetadata($raw, $plan->metadata);
      $this->assertSame(['HIC'], array_column($result->observations, 'area'));
      $this->assertNotNull($plan->areaId('HIC'));
    }
  }

  /**
   * Tests that a plan's request for a country and a group is one the API took.
   *
   * The saved answer is the real one for exactly the request this plan holds.
   */
  public function testRequestForCountryAndGroupMatchesTheRealAnswer(): void {
    $planner = $this->planWith(self::answers('areas-all.json', 'indicator-population.json'));

    $plan = $planner->plan('worldbank', DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'XD'], '2022'));

    $this->assertSame(['BRA', 'XD'], $plan->requests[0]->areas);
    $this->assertSame(
      'https://api.worldbank.org/v2/country/BRA;XD/indicator/SP.POP.TOTL?format=json&date=2022&page=1',
      $this->provider()->getRequestUrl($plan->requests[0]),
      'The saved answer came from this address, with a page size added.',
    );
    $raw = self::rawResponse('observations-country-and-income-group.json', DataKind::Observations);
    $result = $this->provider()->normalizeWithMetadata($raw, $plan->metadata);
    $this->assertSame(['BRA', 'HIC'], array_column($result->observations, 'area'));
    foreach ($result->observations as $observation) {
      $this->assertNotNull($plan->areaId($observation['area']));
    }
  }

}
