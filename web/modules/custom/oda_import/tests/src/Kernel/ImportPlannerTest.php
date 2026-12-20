<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\Tests\oda_import\Support\SpyMapper;
use Drupal\Tests\oda_import\Support\StubProvider;
use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Metadata\AreaDescriptor;
use Drupal\oda_core\Metadata\IndicatorDescriptor;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Metadata\MetadataFailure;
use Drupal\oda_core\Metadata\MetadataProblem;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Plan\ObservationScope;
use Drupal\oda_import\Plan\PlanStatus;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the planning of an import, with a provider that is not the World Bank.
 *
 * The real database, synchronizer and mapper are used. Only the provider is a
 * stub, so these tests show what the planner does with anything that follows
 * the neutral contract. What they must show:
 * - the plan says, for every area and indicator asked for, what became of it;
 * - what cannot be used is told, and does not hold the rest back;
 * - bad input and a failing source stop the planning before anything is stored;
 * - planning twice changes nothing the second time;
 * - nothing is fetched, and no observation is touched.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class ImportPlannerTest extends KernelTestBase {

  use ImportTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_import', 'oda_core_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTables();
  }

  /**
   * Makes the scope of the usual test: population of two countries, 3 years.
   *
   * @param list<string> $indicators
   *   The indicator codes.
   * @param list<string> $areas
   *   The area codes.
   * @param string|null $from
   *   The first period.
   * @param string|null $to
   *   The last period.
   */
  private function scope(array $indicators = ['SP.POP.TOTL'], array $areas = ['BRA', 'IND'], ?string $from = '2019', ?string $to = '2021'): DataRequest {
    return DataRequest::observations($indicators, $areas, $from, $to);
  }

  /**
   * Makes a provider that describes Brazil, India and the population.
   */
  private function usualProvider(string $id = 'stub'): StubProvider {
    return StubProvider::describing($id, new MetadataDescription(
      $id,
      [$this->namedArea('BRA', 'Brazil'), $this->namedArea('IND', 'India')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total')],
    ));
  }

  /**
   * Tests a plan that has everything: nothing is missing or odd.
   */
  public function testPlansAnImportAndStoresTheMetadata(): void {
    $provider = $this->usualProvider();

    $plan = $this->plannerFor($provider)->plan('stub', $this->scope());

    $this->assertSame(PlanStatus::Ready, $plan->status);
    $this->assertTrue($plan->isExecutable());
    $this->assertFalse($plan->dryRun);
    $this->assertSame([], $plan->problems());
    $this->assertSame([], $plan->warnings);
    $this->assertSame(2, $plan->counts(TRUE)['created']);
    $this->assertSame(1, $plan->counts(FALSE)['created']);

    $mapper = $this->container->get('oda_core.entity_id_mapper');
    $areas = $mapper->mapAreas(['BRA', 'IND']);
    $this->assertNotNull($areas->id('BRA'));
    $this->assertSame($areas->id('BRA'), $plan->areaId('BRA'), 'The plan holds the stored ID.');
    $this->assertSame($areas->id('IND'), $plan->areaId('IND'));
    $this->assertSame($mapper->mapIndicators('stub', ['SP.POP.TOTL'])->id('SP.POP.TOTL'), $plan->indicatorId('SP.POP.TOTL'));
    $this->assertNull($plan->areaId('ARG'), 'A code that was not planned has no ID.');

    $this->assertCount(1, $plan->requests);
    $request = $plan->requests[0];
    $this->assertSame(DataKind::Observations, $request->kind);
    $this->assertSame(['SP.POP.TOTL'], $request->indicators);
    $this->assertSame(['BRA', 'IND'], $request->areas);
    $this->assertSame(['2019', '2021', 1], [$request->periodFrom, $request->periodTo, $request->page]);

    $this->assertSame([
      'indicators' => 1,
      'areas' => 2,
      'every_area' => FALSE,
      'period_from' => '2019',
      'period_to' => '2021',
      'periods' => 3,
      'requests' => 1,
      'max_observations' => 6,
    ], $plan->expected->toArray());
    $this->assertSame([], $this->rows('oda_observation'));
  }

  /**
   * Tests what the provider is asked, and that nothing is fetched.
   */
  public function testAsksTheProviderOnlyToValidateAndDescribe(): void {
    $provider = $this->usualProvider();

    $this->plannerFor($provider)->plan('stub', $this->scope(['SP.POP.TOTL', 'NY.GDP.MKTP.CD']));

    $this->assertCount(1, $provider->described, 'The metadata is asked for once, for the whole scope.');
    $this->assertSame(['SP.POP.TOTL', 'NY.GDP.MKTP.CD'], $provider->described[0]->indicators);
    $this->assertCount(2, $provider->validated, 'Each indicator is checked as the request it will become.');
    foreach ($provider->validated as $request) {
      $this->assertCount(1, $request->indicators);
      $this->assertSame(['BRA', 'IND'], $request->areas);
    }
    // fetch() and normalize() of the stub fail the test if they are called.
  }

  /**
   * Tests that the plan is plain data, which a queue could keep.
   */
  public function testPlanIsPlainData(): void {
    $plan = $this->plannerFor($this->usualProvider())->plan('stub', $this->scope());

    // These are all the classes a plan is made of: nothing else is needed to
    // read it back, and no service is among them.
    $classes = [
      ImportPlan::class,
      PlanStatus::class,
      DataRequest::class,
      DataKind::class,
      MetadataEntry::class,
      EntryStatus::class,
      ObservationScope::class,
      MetadataDescription::class,
      AreaDescriptor::class,
      IndicatorDescriptor::class,
    ];
    $kept = unserialize(serialize($plan), ['allowed_classes' => $classes]);
    $this->assertEquals($plan, $kept, 'It survives being stored and read back.');

    $array = json_decode(json_encode($plan->toArray(), JSON_THROW_ON_ERROR), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame([
      'provider',
      'status',
      'dry_run',
      'executable',
      'scope',
      'summary',
      'areas',
      'indicators',
      'requests',
      'expected',
      'warnings',
    ], array_keys($array));
    $this->assertSame('ready', $array['status']);
    $this->assertTrue($array['executable']);
    $this->assertSame('created', $array['areas'][0]['status']);
    $this->assertSame(['SP.POP.TOTL'], $array['requests'][0]['indicators']);
    $this->assertSame(2, $array['summary']['areas']['created']);
    $this->assertCount(2, $plan->metadata->areas, 'It keeps what the provider said, to give back when normalizing.');
  }

  /**
   * Tests that stored entities are reused and left as they are.
   */
  public function testStoredEntitiesAreReused(): void {
    $brazil = $this->storeArea('BRA', 'Brazil');
    $india = $this->storeArea('IND', 'India');
    $population = $this->storeIndicator('stub', 'SP.POP.TOTL', 'Population, total');
    $before = $this->snapshot();

    $plan = $this->plannerFor($this->usualProvider())->plan('stub', $this->scope());

    $this->assertSame(PlanStatus::Ready, $plan->status);
    $this->assertSame(2, $plan->counts(TRUE)['reused']);
    $this->assertSame(1, $plan->counts(FALSE)['reused']);
    $this->assertSame((int) $brazil->id(), $plan->areaId('BRA'));
    $this->assertSame((int) $india->id(), $plan->areaId('IND'));
    $this->assertSame((int) $population->id(), $plan->indicatorId('SP.POP.TOTL'));
    $this->assertSame($before, $this->snapshot());
  }

  /**
   * Tests that planning again creates nothing and gives the same plan.
   */
  public function testPlanningAgainIsIdempotent(): void {
    $planner = $this->plannerFor($this->usualProvider());

    $first = $planner->plan('stub', $this->scope());
    $after_first = $this->snapshot();
    $second = $planner->plan('stub', $this->scope());
    $third = $planner->plan('stub', $this->scope());

    $this->assertSame($after_first, $this->snapshot(), 'The tables are the same after the second and third plan.');
    $this->assertSame(0, $second->counts(TRUE)['created'] + $second->counts(FALSE)['created']);
    $this->assertSame(3, $second->counts(TRUE)['reused'] + $second->counts(FALSE)['reused']);
    foreach ([$second, $third] as $again) {
      $this->assertSame($first->areaId('BRA'), $again->areaId('BRA'));
      $this->assertSame($first->areaId('IND'), $again->areaId('IND'));
      $this->assertSame($first->indicatorId('SP.POP.TOTL'), $again->indicatorId('SP.POP.TOTL'));
      $this->assertEquals($first->requests, $again->requests);
      $this->assertEquals($first->expected, $again->expected);
      $this->assertSame($first->status, $again->status);
    }
  }

  /**
   * Tests that a missing area is told, and the rest of the plan stands.
   */
  public function testMissingAreaIsReportedAndTheRestIsPlanned(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription(
      'stub',
      [$this->namedArea('BRA', 'Brazil')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total')],
      [new MetadataProblem(DataKind::Areas, 'ZZZ', MetadataFailure::Unknown, 'The source has no area ZZZ.')],
    ));

    $plan = $this->plannerFor($provider)->plan('stub', $this->scope(['SP.POP.TOTL'], ['BRA', 'ZZZ']));

    $this->assertSame(PlanStatus::Partial, $plan->status);
    $this->assertTrue($plan->isExecutable(), 'What can be imported is still imported.');
    $missing = $this->entryFor($plan->areas, 'ZZZ');
    $this->assertSame(EntryStatus::Unknown, $missing->status);
    $this->assertNull($missing->entityId);
    $this->assertNull($plan->areaId('ZZZ'));
    $this->assertSame([$missing], $plan->problems());
    $this->assertSame(['BRA'], $plan->requests[0]->areas, 'The area that cannot be stored is not asked for.');
    $this->assertSame(1, $plan->expected->areas);
    $this->assertSame(['BRA' => ['name' => 'Brazil', 'type' => 'country']], $this->storedAreas());
  }

  /**
   * Tests that a missing indicator is told, and the rest of the plan stands.
   */
  public function testMissingIndicatorIsReportedAndTheRestIsPlanned(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription(
      'stub',
      [$this->namedArea('BRA', 'Brazil'), $this->namedArea('IND', 'India')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total')],
      [new MetadataProblem(DataKind::Indicators, 'NOPE', MetadataFailure::Unknown, 'The source has no indicator NOPE.')],
    ));

    $plan = $this->plannerFor($provider)->plan('stub', $this->scope(['SP.POP.TOTL', 'NOPE']));

    $this->assertSame(PlanStatus::Partial, $plan->status);
    $this->assertCount(1, $plan->requests, 'One request for the indicator that can be imported.');
    $this->assertSame(['SP.POP.TOTL'], $plan->requests[0]->indicators);
    $this->assertSame(EntryStatus::Unknown, $this->entryFor($plan->indicators, 'NOPE')->status);
    $this->assertNull($plan->indicatorId('NOPE'));
    $this->assertSame(1, $plan->expected->indicators);
    $this->assertSame(['stub:SP.POP.TOTL' => 'Population, total'], $this->storedIndicators());
  }

  /**
   * Tests that one request is planned for each indicator that can be imported.
   */
  public function testOneRequestForEachIndicator(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription(
      'stub',
      [$this->namedArea('BRA', 'Brazil')],
      [$this->indicatorOf('A.A', 'A'), $this->indicatorOf('B.B', 'B'), $this->indicatorOf('C.C', 'C')],
    ));

    $plan = $this->plannerFor($provider)->plan('stub', $this->scope(['A.A', 'B.B', 'C.C'], ['BRA'], '2020M01', '2020M12'));

    $this->assertSame([['A.A'], ['B.B'], ['C.C']], array_map(static fn (DataRequest $request): array => $request->indicators, $plan->requests));
    $this->assertSame(3 * 1 * 12, $plan->expected->maxObservations, 'Three indicators, one area, twelve months.');
    $this->assertSame(3, $plan->expected->requests);
  }

  /**
   * Tests that a plan that holds no work says so.
   *
   * @param string $unknown
   *   What the provider does not know: "area" or "indicator".
   */
  #[DataProvider('nothingToImport')]
  public function testPlanIsBlockedWhenNothingCanBeImported(string $unknown): void {
    $description = match ($unknown) {
      'area' => new MetadataDescription(
        'stub',
        [],
        [$this->indicatorOf('SP.POP.TOTL', 'Population')],
        [new MetadataProblem(DataKind::Areas, 'BRA', MetadataFailure::Unknown, 'No such area.')],
      ),
      default => new MetadataDescription(
        'stub',
        [$this->namedArea('BRA', 'Brazil')],
        [],
        [new MetadataProblem(DataKind::Indicators, 'SP.POP.TOTL', MetadataFailure::Unknown, 'No such indicator.')],
      ),
    };

    $plan = $this->plannerFor(StubProvider::describing('stub', $description))->plan('stub', $this->scope(['SP.POP.TOTL'], ['BRA']));

    $this->assertSame(PlanStatus::Blocked, $plan->status);
    $this->assertFalse($plan->isExecutable());
    $this->assertSame([], $plan->requests);
    $this->assertSame(0, $plan->expected->requests);
    $this->assertCount(1, $plan->problems());
  }

  /**
   * Provides the two ways to have nothing to import.
   *
   * @return array<string, array{0: string}>
   *   What the provider does not know.
   */
  public static function nothingToImport(): array {
    return [
      'the only area is unknown' => ['area'],
      'the only indicator is unknown' => ['indicator'],
    ];
  }

  /**
   * Tests that a code that the provider did not mention is not lost.
   */
  public function testCodeThatTheProviderDidNotMentionIsNotLost(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription('stub'));

    $plan = $this->plannerFor($provider)->plan('stub', $this->scope());

    $this->assertSame(PlanStatus::Blocked, $plan->status);
    $this->assertCount(3, $plan->problems(), 'Two areas and one indicator, each with an entry.');
    foreach ($plan->problems() as $entry) {
      $this->assertSame(EntryStatus::Unknown, $entry->status);
      $this->assertStringContainsString('neither described', $entry->message);
    }
    $this->assertSame([], $this->rows('oda_area'));
    $this->assertSame([], $this->rows('oda_indicator'));
  }

  /**
   * Tests that two names of one area are one area in the plan.
   */
  public function testTwoNamesOfOneAreaArePlannedOnce(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription(
      'stub',
      [$this->namedArea('HIC', 'High income', Area::TYPE_AGGREGATE, ['XD'], 'XD')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total')],
    ));

    $plan = $this->plannerFor($provider)->plan('stub', $this->scope(['SP.POP.TOTL'], ['XD', 'HIC']));

    $this->assertSame(PlanStatus::Ready, $plan->status, 'Neither name is reported as missing.');
    $this->assertCount(1, $plan->areas);
    $this->assertSame('HIC', $plan->areas[0]->code);
    $this->assertSame(['XD'], $plan->requests[0]->areas, 'The area is asked for once, by the name that described it.');
    $this->assertSame(1, $plan->expected->areas);
    $this->assertFalse($plan->expected->everyArea, 'Two names of one area are not a request for every area.');
    $this->assertNotNull($plan->areaId('HIC'));
  }

  /**
   * Tests that a request for every area keeps the provider's own word for it.
   */
  public function testRequestForEveryAreaIsKept(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription(
      'stub',
      [
        $this->areaOf('BRA', 'Brazil'),
        $this->areaOf('IND', 'India'),
        $this->areaOf('HIC', 'High income', Area::TYPE_AGGREGATE, ['XD']),
      ],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total')],
      [new MetadataProblem(DataKind::Areas, 'CCC', MetadataFailure::Conflict, 'Two records for CCC.')],
    ));

    $plan = $this->plannerFor($provider)->plan('stub', $this->scope(['SP.POP.TOTL'], ['all']));

    $this->assertSame(PlanStatus::Partial, $plan->status, 'One area of the provider cannot be stored.');
    $this->assertTrue($plan->expected->everyArea);
    $this->assertSame(['all'], $plan->requests[0]->areas, 'The word of the provider is sent as it is.');
    $this->assertSame(3, $plan->expected->areas);
    $this->assertCount(4, $plan->areas, 'Every area has an entry, also the one that cannot be stored.');
    $this->assertSame(EntryStatus::Ambiguous, $this->entryFor($plan->areas, 'CCC')->status);
    $this->assertCount(1, array_filter($plan->warnings, static fn (string $warning): bool => str_contains($warning, '1 of the areas')));
    $this->assertSame(
      ['BRA' => 'country', 'HIC' => 'aggregate', 'IND' => 'country'],
      array_map(static fn (array $area): string => $area['type'], $this->storedAreas()),
    );
  }

  /**
   * Tests that a dry run stores nothing, and its plan cannot be run.
   */
  public function testDryRunStoresNothingAndCannotBeRun(): void {
    $this->storeArea('BRA', 'Brazil');
    $before = $this->snapshot();

    $plan = $this->plannerFor($this->usualProvider())->plan('stub', $this->scope(), TRUE);

    $this->assertTrue($plan->dryRun);
    $this->assertFalse($plan->isExecutable(), 'The missing entities do not exist yet.');
    $this->assertSame($before, $this->snapshot());
    $this->assertSame(EntryStatus::Reused, $this->entryFor($plan->areas, 'BRA')->status);
    $this->assertSame(EntryStatus::WouldCreate, $this->entryFor($plan->areas, 'IND')->status);
    $this->assertNull($plan->areaId('IND'), 'There is no ID for what does not exist.');
    $this->assertSame(PlanStatus::Ready, $plan->status);
    $this->assertCount(1, $plan->requests, 'It shows what would be requested.');

    $real = $this->plannerFor($this->usualProvider())->plan('stub', $this->scope());
    $this->assertTrue($real->isExecutable());
    $this->assertNotNull($real->areaId('IND'));
  }

  /**
   * Tests that a request that cannot be accepted stops everything.
   *
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   The request.
   * @param string $problem
   *   Part of what the exception must say.
   */
  #[DataProvider('refusedRequests')]
  public function testInvalidRequestIsRefusedBeforeAnythingHappens(DataRequest $scope, string $problem): void {
    $provider = StubProvider::describing('stub', new MetadataDescription('stub'), ['BAD' => 'The code BAD is not valid.']);
    $before = $this->snapshot();

    try {
      $this->plannerFor($provider)->plan('stub', $scope);
      $this->fail('The request must be refused.');
    }
    catch (InvalidRequestException $e) {
      $this->assertStringContainsString($problem, implode(' ', $e->problems));
    }

    $this->assertSame([], $provider->described, 'The source was not asked anything.');
    $this->assertSame($before, $this->snapshot());
  }

  /**
   * Provides requests that are refused, and why.
   *
   * @return array<string, array{0: \Drupal\oda_core\Model\DataRequest, 1: string}>
   *   The request, and part of the reason.
   */
  public static function refusedRequests(): array {
    return [
      'a request for areas, not observations' => [DataRequest::areas(['BRA']), 'observations'],
      'a request for indicators, not observations' => [DataRequest::indicators(['SP.POP.TOTL']), 'observations'],
      'no indicator' => [DataRequest::observations([], ['BRA']), 'At least one indicator'],
      'no area' => [DataRequest::observations(['SP.POP.TOTL'], []), 'At least one area'],
      'the provider refuses an indicator' => [
        DataRequest::observations(['BAD'], ['BRA']),
        'The code BAD is not valid.',
      ],
      'the provider refuses an area' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BAD']),
        'The code BAD is not valid.',
      ],
    ];
  }

  /**
   * Tests that every problem of a request is told at once.
   */
  public function testEveryProblemOfRequestIsToldTogether(): void {
    $invalid = ['BAD1' => 'one', 'BAD2' => 'two', 'XXX' => 'three'];
    $provider = StubProvider::describing('stub', new MetadataDescription('stub'), $invalid);

    try {
      $this->plannerFor($provider)->plan('stub', $this->scope(['BAD1', 'GOOD', 'BAD2'], ['BRA', 'XXX']));
      $this->fail('The request must be refused.');
    }
    catch (InvalidRequestException $e) {
      $problems = $e->problems;
      sort($problems);
      $this->assertSame(['one', 'three', 'two'], $problems, 'Each problem once, though the area is checked with every indicator.');
    }
  }

  /**
   * Tests that a code repeated in the request is counted once.
   */
  public function testRepeatedCodesAreCountedOnce(): void {
    $provider = $this->usualProvider();

    $scope = $this->scope(['SP.POP.TOTL', 'SP.POP.TOTL'], ['BRA', 'BRA', 'IND']);

    $plan = $this->plannerFor($provider)->plan('stub', $scope);

    $this->assertSame(['SP.POP.TOTL'], $plan->scope->indicators);
    $this->assertSame(['BRA', 'IND'], $plan->scope->areas);
    $this->assertCount(2, $plan->warnings);
    $this->assertCount(1, $plan->requests);
    $this->assertSame(['BRA', 'IND'], $plan->requests[0]->areas);
  }

  /**
   * Tests that the page size and the options go on to the requests.
   */
  public function testPageSizeAndOptionsGoOnToTheRequests(): void {
    $scope = DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'IND'], '2020', NULL, 3, 25, ['source' => 2]);

    $plan = $this->plannerFor($this->usualProvider())->plan('stub', $scope);

    $request = $plan->requests[0];
    $this->assertSame([1, 25, ['source' => 2]], [$request->page, $request->perPage, $request->options], 'A worker starts at the first page.');
    $this->assertSame(1, $plan->expected->periods, 'A single period is one period.');
    $this->assertSame(2, $plan->expected->maxObservations);
  }

  /**
   * Tests that the periods of a request are counted for any frequency.
   *
   * @param string|null $from
   *   The first period.
   * @param string|null $to
   *   The last period.
   * @param int|null $periods
   *   How many that is, or NULL when it cannot be known.
   */
  #[DataProvider('periodRanges')]
  public function testPeriodsAreCounted(?string $from, ?string $to, ?int $periods): void {
    $plan = $this->plannerFor($this->usualProvider())->plan('stub', $this->scope(['SP.POP.TOTL'], ['BRA', 'IND'], $from, $to));

    $this->assertSame($periods, $plan->expected->periods);
    $this->assertSame($periods === NULL ? NULL : $periods * 2, $plan->expected->maxObservations);
  }

  /**
   * Provides period ranges and how many periods they hold.
   *
   * @return array<string, array{0: string|null, 1: string|null, 2: int|null}>
   *   The first period, the last period, and the count.
   */
  public static function periodRanges(): array {
    return [
      'years' => ['2010', '2020', 11],
      'one year' => ['2020', NULL, 1],
      'quarters' => ['2020Q1', '2021Q2', 6],
      'months' => ['2020M11', '2021M02', 4],
      'no period' => [NULL, NULL, NULL],
      'a range that runs backwards' => ['2021', '2019', NULL],
      'two frequencies' => ['2020', '2021Q1', NULL],
    ];
  }

  /**
   * Tests that a provider that is not known is refused.
   *
   * @param string $id
   *   The provider ID.
   */
  #[DataProvider('unknownProviders')]
  public function testUnknownProviderIsRefused(string $id): void {
    $before = $this->snapshot();

    try {
      $this->plannerFor($this->usualProvider())->plan($id, $this->scope());
      $this->fail('An unknown provider must be refused.');
    }
    catch (InvalidRequestException $e) {
      $this->assertStringContainsString('does not exist', $e->problems[0]);
    }
    $this->assertSame($before, $this->snapshot());
  }

  /**
   * Provides provider IDs that do not exist.
   *
   * @return array<string, array{0: string}>
   *   The IDs.
   */
  public static function unknownProviders(): array {
    return [
      'another id' => ['nope'],
      'an empty id' => [''],
      'a path' => ['../stub'],
    ];
  }

  /**
   * Tests that a provider without the capability is refused, and works as ever.
   */
  public function testProviderThatCannotDescribeItsMetadataIsRefused(): void {
    $planner = $this->container->get('oda_import.planner');
    $before = $this->snapshot();

    try {
      $planner->plan('fake_weather', DataRequest::observations(['TEMP'], ['LHR'], '2026M01'));
      $this->fail('A provider that cannot describe its metadata cannot be planned for.');
    }
    catch (InvalidRequestException $e) {
      $this->assertStringContainsString('cannot describe', $e->problems[0]);
    }
    $this->assertSame($before, $this->snapshot());

    // The refusal does not change what the provider can do.
    $provider = $this->container->get('plugin.manager.oda_data_provider')->createInstance('fake_weather');
    $this->assertInstanceOf(DataProviderInterface::class, $provider);
    $request = DataRequest::observations(['TEMP'], ['LHR'], '2026M01');
    $result = $provider->normalize($provider->fetch($request));
    $this->assertSame(21.5, $result->observations[0]['value']);
  }

  /**
   * Tests that a provider that supplies no observations is refused.
   */
  public function testProviderWithoutObservationsIsRefused(): void {
    $provider = new StubProvider('stub', static fn (): MetadataDescription => new MetadataDescription('stub'), [], [DataKind::Areas]);

    try {
      $this->plannerFor($provider)->plan('stub', $this->scope());
      $this->fail('Observations are what is planned for.');
    }
    catch (InvalidRequestException $e) {
      $this->assertStringContainsString('does not supply observations', $e->problems[0]);
    }
  }

  /**
   * Tests that a source that fails stops the planning with nothing stored.
   *
   * @param \Throwable $failure
   *   What the provider throws.
   */
  #[DataProvider('sourceFailures')]
  public function testSourceFailureStopsPlanningWithNothingStored(\Throwable $failure): void {
    $this->storeArea('BRA', 'Brazil');
    $provider = new StubProvider('stub', static fn (): never => throw $failure);
    $before = $this->snapshot();

    try {
      $this->plannerFor($provider)->plan('stub', $this->scope());
      $this->fail('The failure must reach the caller.');
    }
    catch (\Throwable $caught) {
      $this->assertSame($failure, $caught, 'The caller gets what the provider threw, to decide whether to try again.');
    }
    $this->assertSame($before, $this->snapshot());
  }

  /**
   * Provides the failures of a source.
   *
   * @return array<string, array{0: \Throwable}>
   *   The failure.
   */
  public static function sourceFailures(): array {
    return [
      'the source cannot be reached' => [new TransportException('The source is down.', 503, TRUE)],
      'the answer cannot be used' => [new InvalidResponseException('The answer is not what was promised.')],
    ];
  }

  /**
   * Tests that a description made for another provider is not used.
   */
  public function testDescriptionOfAnotherProviderIsRefused(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription('other', [$this->namedArea('BRA', 'Brazil')]));
    $before = $this->snapshot();

    try {
      $this->plannerFor($provider)->plan('stub', $this->scope());
      $this->fail('A description of another provider must be refused.');
    }
    catch (InvalidResponseException $e) {
      $this->assertStringContainsString('"other"', $e->getMessage());
    }
    $this->assertSame($before, $this->snapshot(), 'Nothing was stored for the wrong provider.');
  }

  /**
   * Tests that what the provider describes beyond the request is set aside.
   */
  public function testDescriptionsThatWereNotAskedForAreSetAside(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription(
      'stub',
      [$this->namedArea('BRA', 'Brazil'), $this->namedArea('IND', 'India'), $this->namedArea('ARG', 'Argentina')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total'), $this->indicatorOf('OTHER.ONE', 'Not asked for')],
    ));

    $plan = $this->plannerFor($provider)->plan('stub', $this->scope());

    $this->assertSame(['BRA', 'IND'], array_keys($this->storedAreas()), 'No entity was made for an area nobody asked for.');
    $this->assertSame(['stub:SP.POP.TOTL' => 'Population, total'], $this->storedIndicators());
    $this->assertCount(2, $plan->areas);
    $this->assertCount(1, $plan->indicators);
    $this->assertCount(1, $plan->warnings);
    $this->assertStringContainsString('not asked for (ARG, OTHER.ONE)', $plan->warnings[0]);
  }

  /**
   * Tests that the warnings of the provider are part of the plan.
   */
  public function testWarningsOfTheProviderAreKept(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription(
      'stub',
      [$this->namedArea('BRA', 'Brazil')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total')],
      [],
      ['The source sent the area twice.', 'The source sent the area twice.'],
    ));

    $plan = $this->plannerFor($provider)->plan('stub', $this->scope(['SP.POP.TOTL'], ['BRA']));

    $this->assertSame(['The source sent the area twice.'], $plan->warnings, 'Each warning once.');
  }

  /**
   * Tests that indicators of two providers stay apart.
   */
  public function testTwoProvidersKeepTheirIndicatorsApart(): void {
    $one = StubProvider::describing('one', new MetadataDescription(
      'one',
      [$this->namedArea('BRA', 'Brazil')],
      [$this->indicatorOf('X.Y', 'Measure of the first source')],
    ));
    $two = StubProvider::describing('two', new MetadataDescription(
      'two',
      [$this->namedArea('BRA', 'Brazil')],
      [$this->indicatorOf('X.Y', 'Measure of the second source')],
    ));
    $planner = $this->plannerFor($one, $two);

    $first = $planner->plan('one', $this->scope(['X.Y'], ['BRA']));
    $second = $planner->plan('two', $this->scope(['X.Y'], ['BRA']));

    $this->assertNotNull($first->indicatorId('X.Y'));
    $this->assertNotNull($second->indicatorId('X.Y'));
    $this->assertNotSame($first->indicatorId('X.Y'), $second->indicatorId('X.Y'));
    $this->assertSame($first->areaId('BRA'), $second->areaId('BRA'), 'The area is shared: an area is not a provider\'s.');
    $this->assertSame(['one:X.Y', 'two:X.Y'], array_keys($this->storedIndicators()));
    $this->assertCount(1, $this->rows('oda_area'));
  }

  /**
   * Tests that codes are looked up in bulk, and again after storing.
   */
  public function testLooksCodesUpInBulkAndAgainAfterStoring(): void {
    $areas = [];
    $codes = [];
    for ($i = 0; $i < 60; $i++) {
      $code = sprintf('A%02d', $i);
      $codes[] = $code;
      $areas[] = $this->namedArea($code);
    }
    $provider = StubProvider::describing('stub', new MetadataDescription('stub', $areas, [$this->indicatorOf('SP.POP.TOTL', 'Population, total')]));
    $mapper = new SpyMapper($this->container->get('oda_core.entity_id_mapper'));

    $this->plannerWith($mapper, $provider)->plan('stub', $this->scope(['SP.POP.TOTL'], $codes));

    $this->assertSame(2, $mapper->callCount('areas'), 'Sixty areas: one lookup to find what is missing, one to read the IDs back.');
    $this->assertSame(2, $mapper->callCount('indicators'));
    $this->assertCount(60, $mapper->calls[0]['codes'], 'All the codes are in one lookup.');
    $this->assertCount(60, $mapper->calls[2]['codes'], 'The second lookup is for the entities that now exist.');

    $dry = new SpyMapper($this->container->get('oda_core.entity_id_mapper'));
    $this->plannerWith($dry, $provider)->plan('stub', $this->scope(['SP.POP.TOTL'], $codes), TRUE);
    $this->assertSame(1, $dry->callCount('areas'), 'A dry run stores nothing, so there is nothing to read back.');
  }

  /**
   * Tests that the plan holds the ID the lookup after storing finds.
   */
  public function testPlanHoldsTheIdThatIsStoredAfterTheSynchronization(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription('stub', [$this->namedArea('BRA', 'Brazil')], [$this->indicatorOf('SP.POP.TOTL', 'Population')]));
    $replaced = [];
    $mapper = new SpyMapper(
      $this->container->get('oda_core.entity_id_mapper'),
      function (string $kind, int $number) use (&$replaced): void {
        // The third lookup is the reading back of the areas. Before it, the
        // area that was just stored is replaced by another one with its code.
        if ($number === 3) {
          $storage = $this->container->get('entity_type.manager')->getStorage('oda_area');
          $storage->delete($storage->loadMultiple());
          $replaced[] = $this->storeArea('BRA', 'Brazil, stored again')->id();
        }
      },
    );

    $plan = $this->plannerWith($mapper, $provider)->plan('stub', $this->scope(['SP.POP.TOTL'], ['BRA']));

    $this->assertSame([(int) $replaced[0]], [$plan->areaId('BRA')], 'The ID of the plan is the one that is stored now.');
    $entry = $this->entryFor($plan->areas, 'BRA');
    $this->assertSame(EntryStatus::Created, $entry->status);
    $this->assertCount(1, $entry->warnings);
    $this->assertStringContainsString('is 2 now', $entry->warnings[0]);
  }

  /**
   * Tests that an entity that disappears before the read-back is not planned.
   */
  public function testEntityThatDisappearsBeforeTheReadBackIsNotPlanned(): void {
    $provider = StubProvider::describing('stub', new MetadataDescription(
      'stub',
      [$this->namedArea('BRA', 'Brazil'), $this->namedArea('IND', 'India')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population')],
    ));
    $mapper = new SpyMapper(
      $this->container->get('oda_core.entity_id_mapper'),
      function (string $kind, int $number): void {
        if ($number === 3) {
          $storage = $this->container->get('entity_type.manager')->getStorage('oda_area');
          $storage->delete($storage->loadByProperties(['code' => 'BRA']));
        }
      },
    );

    $plan = $this->plannerWith($mapper, $provider)->plan('stub', $this->scope());

    $lost = $this->entryFor($plan->areas, 'BRA');
    $this->assertSame(EntryStatus::Unknown, $lost->status);
    $this->assertNull($lost->entityId);
    $this->assertNull($plan->areaId('BRA'));
    $this->assertStringContainsString('looking it up afterwards', $lost->message);
    $this->assertSame(['IND'], $plan->requests[0]->areas, 'Only the area that is still there is asked for.');
    $this->assertSame(PlanStatus::Partial, $plan->status);
  }

  /**
   * Tests that planning never reads or writes an observation.
   */
  public function testNoObservationIsTouched(): void {
    $planner = $this->plannerFor($this->usualProvider());

    Database::startLog('planning');
    $planner->plan('stub', $this->scope());
    $planner->plan('stub', $this->scope(), TRUE);
    $planner->plan('stub', $this->scope(['SP.POP.TOTL'], ['BRA', 'ZZZ']));
    $log = Database::getLog('planning');

    $this->assertNotEmpty($log, 'The queries were logged.');
    foreach ($log as $entry) {
      $this->assertStringNotContainsString('oda_observation', (string) $entry['query']);
    }
    $this->assertSame([], $this->rows('oda_observation'));
  }

}
