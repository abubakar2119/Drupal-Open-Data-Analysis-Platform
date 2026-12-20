<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\SpyMapper;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\Tests\oda_import\Support\RecordingLogger;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Mapping\MappingFailure;
use Drupal\oda_core\Metadata\AreaDescriptor;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Metadata\MetadataFailure;
use Drupal\oda_core\Metadata\MetadataProblem;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_import\Plan\ImportPlanner;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;
use Drupal\oda_import\Sync\MetadataSyncException;
use Drupal\oda_import\Sync\MetadataSynchronizer;
use Drupal\oda_import\Sync\SyncReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the synchronization of areas and indicators with the database.
 *
 * The real database is used. What these tests must show:
 * - what is missing is created, with the type and the provider the source gave;
 * - what exists is reused, never created twice and never changed;
 * - what is odd (unknown, ambiguous, invalid) is reported, and nothing is
 *   created for it, and it does not hold the rest back;
 * - running it again changes nothing;
 * - it writes areas and indicators and nothing else.
 *
 * The provider is a stub: the synchronizer does not know any real source.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class MetadataSynchronizerTest extends KernelTestBase {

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
  }

  /**
   * Tests that the services are registered, and can be fetched by class.
   */
  public function testServicesAreRegistered(): void {
    $this->assertTrue($this->container->has('oda_import.metadata_synchronizer'));
    $this->assertSame($this->synchronizer(), $this->container->get(MetadataSynchronizer::class), 'The class name is an alias.');
    $this->assertTrue($this->container->has('oda_import.planner'));
    $this->assertSame($this->container->get('oda_import.planner'), $this->container->get(ImportPlanner::class));
  }

  /**
   * Tests that missing areas are created with the type the source gave.
   */
  public function testCreatesMissingAreasWithTheTypeTheSourceGave(): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [
      $this->areaOf('BRA', 'Brazil', Area::TYPE_COUNTRY, ['BR']),
      $this->areaOf('HIC', 'High income', Area::TYPE_AGGREGATE, ['XD'], 'XD'),
    ]));

    $this->assertSame(2, $report->createdCount());
    $this->assertSame(0, $report->problemCount());
    $this->assertSame([
      'BRA' => ['name' => 'Brazil', 'type' => 'country'],
      'HIC' => ['name' => 'High income', 'type' => 'aggregate'],
    ], $this->storedAreas(), 'The aggregate is an aggregate. The entity would have made it a country, which is its default.');

    $ids = $this->container->get('oda_core.entity_id_mapper')->mapAreas(['BRA', 'HIC']);
    foreach ($report->areas as $entry) {
      $this->assertSame(EntryStatus::Created, $entry->status);
      $this->assertNotNull($entry->code);
      $this->assertSame($ids->id($entry->code), $entry->entityId, 'The ID of the report is the stored one.');
    }

    $income = $this->entryFor($report->areas, 'XD');
    $this->assertSame('HIC', $income->code, 'The entry is found by what was requested, and holds the code it is stored under.');
    $this->assertSame(['XD'], $income->aliases, 'The 2-letter code is kept in the report. An area has no field for it.');
  }

  /**
   * Tests that an area whose type is not known is not created.
   *
   * @param string|null $type
   *   What the source gave as the type.
   */
  #[DataProvider('unusableTypes')]
  public function testDoesNotCreateAnAreaWhoseTypeIsNotKnown(?string $type): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [
      $this->areaOf('XXX', 'Somewhere', $type),
      $this->areaOf('BRA', 'Brazil'),
    ]));

    $entry = $this->entryFor($report->areas, 'XXX');
    $this->assertSame(EntryStatus::Invalid, $entry->status);
    $this->assertNull($entry->entityId);
    $this->assertStringContainsString('never guessed', $entry->message);
    $this->assertSame(['BRA' => ['name' => 'Brazil', 'type' => 'country']], $this->storedAreas(), 'It was not made a country because that is the default. The other area is not held back.');
  }

  /**
   * Provides types that an area cannot be created with.
   *
   * @return array<string, array{0: string|null}>
   *   The type.
   */
  public static function unusableTypes(): array {
    return [
      'no type' => [NULL],
      'a type that does not exist' => ['region'],
      'the right word in the wrong case' => ['Country'],
      'empty text' => [''],
    ];
  }

  /**
   * Tests that stored areas are reused, and the tables stay as they were.
   */
  public function testReusesStoredAreas(): void {
    $brazil = $this->storeArea('BRA', 'Brazil');
    $world = $this->storeArea('WLD', 'World', Area::TYPE_AGGREGATE);
    $before = $this->snapshot();

    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [
      $this->areaOf('BRA', 'Brazil'),
      $this->areaOf('WLD', 'World', Area::TYPE_AGGREGATE),
    ]));

    $this->assertSame(0, $report->createdCount());
    $this->assertSame(2, $report->count(DataKind::Areas, EntryStatus::Reused));
    $this->assertSame((int) $brazil->id(), $this->entryFor($report->areas, 'BRA')->entityId);
    $this->assertSame((int) $world->id(), $this->entryFor($report->areas, 'WLD')->entityId);
    $this->assertSame($before, $this->snapshot(), 'Nothing was added, changed or removed.');
  }

  /**
   * Tests that missing indicators are created with all that the source gave.
   */
  public function testCreatesMissingIndicators(): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [], [
      $this->indicatorOf('SP.POP.TOTL', 'Population, total', 'Total population counts all residents.', 'World Development Indicators'),
      $this->indicatorOf('NY.GDP.MKTP.CD', 'GDP (current US$)'),
    ]));

    $this->assertSame(2, $report->createdCount());
    $rows = [];
    foreach ($this->rows('oda_indicator') as $row) {
      $rows[(string) $row['code']] = $row;
    }
    $this->assertSame('stub', $rows['SP.POP.TOTL']['provider'], 'The indicator belongs to the provider that described it.');
    $this->assertSame('Population, total', $rows['SP.POP.TOTL']['name']);
    $this->assertSame('Total population counts all residents.', $rows['SP.POP.TOTL']['description']);
    $this->assertSame('World Development Indicators', $rows['SP.POP.TOTL']['source']);
    $this->assertNull($rows['NY.GDP.MKTP.CD']['description'], 'What the source did not say is not made up.');
    $this->assertNull($rows['NY.GDP.MKTP.CD']['source']);
  }

  /**
   * Tests that a stored indicator is reused only for its own provider.
   */
  public function testIndicatorsAreReusedPerProvider(): void {
    $other = $this->storeIndicator('other', 'SP.POP.TOTL', 'Population of the other source');
    $own = $this->storeIndicator('stub', 'NY.GDP.MKTP.CD', 'GDP');

    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [], [
      $this->indicatorOf('SP.POP.TOTL', 'Population, total'),
      $this->indicatorOf('NY.GDP.MKTP.CD', 'GDP'),
    ]));

    $population = $this->entryFor($report->indicators, 'SP.POP.TOTL');
    $this->assertSame(EntryStatus::Created, $population->status, 'The same code at another provider is another indicator.');
    $this->assertNotSame((int) $other->id(), $population->entityId);
    $this->assertSame((int) $own->id(), $this->entryFor($report->indicators, 'NY.GDP.MKTP.CD')->entityId);
    $this->assertSame([
      'other:SP.POP.TOTL' => 'Population of the other source',
      'stub:NY.GDP.MKTP.CD' => 'GDP',
      'stub:SP.POP.TOTL' => 'Population, total',
    ], $this->storedIndicators());
  }

  /**
   * Tests that nothing about a stored area is changed, but differences show.
   */
  public function testStoredAreaIsNotChangedAndDifferencesAreReported(): void {
    $this->storeArea('BRA', 'Brasil (our own name)', Area::TYPE_AGGREGATE);
    $before = $this->snapshot();

    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [
      $this->areaOf('BRA', 'Brazil', Area::TYPE_COUNTRY),
    ]));

    $entry = $this->entryFor($report->areas, 'BRA');
    $this->assertSame(EntryStatus::Reused, $entry->status);
    $this->assertCount(2, $entry->warnings);
    $this->assertStringContainsString('type "aggregate"', $entry->warnings[0]);
    $this->assertStringContainsString('"Brasil (our own name)"', $entry->warnings[1]);
    $this->assertSame($before, $this->snapshot(), 'The type and the name were left as they are.');
  }

  /**
   * Tests that nothing about a stored indicator is changed.
   */
  public function testStoredIndicatorIsNotChangedAndDifferencesAreReported(): void {
    $this->storeIndicator('stub', 'SP.POP.TOTL', 'Our own label');
    $before = $this->snapshot();

    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [], [
      $this->indicatorOf('SP.POP.TOTL', 'Population, total', 'A description that is new to us.', 'A source'),
    ]));

    $entry = $this->entryFor($report->indicators, 'SP.POP.TOTL');
    $this->assertSame(EntryStatus::Reused, $entry->status);
    $this->assertCount(1, $entry->warnings);
    $this->assertStringContainsString('"Our own label"', $entry->warnings[0]);
    $this->assertSame($before, $this->snapshot(), 'The label, and the description and source that are empty, were left as they are.');
  }

  /**
   * Tests that an entity that is the same as the source says gives no warning.
   */
  public function testNoWarningWhenStoredValuesAgree(): void {
    $this->storeArea('BRA', 'Brazil');
    $this->storeIndicator('stub', 'SP.POP.TOTL', 'Population, total');

    $report = $this->synchronizer()->synchronize(new MetadataDescription(
      'stub',
      [$this->areaOf('BRA', ' Brazil ')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total')],
    ));

    $this->assertSame([], $this->entryFor($report->areas, 'BRA')->warnings, 'Spaces around a name are not a difference.');
    $this->assertSame([], $this->entryFor($report->indicators, 'SP.POP.TOTL')->warnings);
  }

  /**
   * Tests that running the synchronization again creates nothing.
   */
  public function testRepeatedSynchronizationIsIdempotent(): void {
    $description = new MetadataDescription(
      'stub',
      [
        $this->areaOf('BRA', 'Brazil'),
        $this->areaOf('IND', 'India'),
        $this->areaOf('HIC', 'High income', Area::TYPE_AGGREGATE, ['XD']),
      ],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total'), $this->indicatorOf('NY.GDP.MKTP.CD', 'GDP')],
    );

    $first = $this->synchronizer()->synchronize($description);
    $after_first = $this->snapshot();
    $second = $this->synchronizer()->synchronize($description);
    $third = $this->synchronizer()->synchronize($description);

    $this->assertSame(5, $first->createdCount());
    $this->assertSame(0, $second->createdCount());
    $this->assertSame(0, $third->createdCount());
    $this->assertSame(3, $second->count(DataKind::Areas, EntryStatus::Reused));
    $this->assertSame(2, $second->count(DataKind::Indicators, EntryStatus::Reused));
    $this->assertSame($after_first, $this->snapshot(), 'The tables are the same after the second and third run.');
    $this->assertCount(3, $this->rows('oda_area'));
    $this->assertCount(2, $this->rows('oda_indicator'));

    $ids = static fn (SyncReport $report): array => array_map(
      static fn (MetadataEntry $entry): ?int => $entry->entityId,
      [...$report->areas, ...$report->indicators],
    );
    $this->assertSame($ids($first), $ids($second), 'Every code has the same ID in every run.');
    $this->assertSame($ids($first), $ids($third));
  }

  /**
   * Tests that a dry run stores nothing, and shows what a real run would do.
   */
  public function testDryRunStoresNothing(): void {
    $this->storeArea('BRA', 'Brazil');
    $description = new MetadataDescription(
      'stub',
      [$this->areaOf('BRA', 'Brazil'), $this->areaOf('IND', 'India')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population, total')],
    );
    $before = $this->snapshot();

    $preview = $this->synchronizer()->synchronize($description, TRUE);

    $this->assertTrue($preview->dryRun);
    $this->assertSame($before, $this->snapshot());
    $this->assertSame(EntryStatus::Reused, $this->entryFor($preview->areas, 'BRA')->status);
    $india = $this->entryFor($preview->areas, 'IND');
    $this->assertSame(EntryStatus::WouldCreate, $india->status);
    $this->assertNull($india->entityId, 'An entity that does not exist has no ID.');
    $this->assertSame(EntryStatus::WouldCreate, $this->entryFor($preview->indicators, 'SP.POP.TOTL')->status);
    $this->assertSame(0, $preview->createdCount());
    $this->assertStringStartsWith('Previewed', $preview->summary());

    $real = $this->synchronizer()->synchronize($description);
    $this->assertSame(2, $real->createdCount(), 'What the preview promised is what the real run stored.');
    $this->assertSame(0, $this->synchronizer()->synchronize($description, TRUE)->count(DataKind::Areas, EntryStatus::WouldCreate));
  }

  /**
   * Tests that area codes that cannot be stored are reported, not created.
   */
  public function testInvalidAreaCodesAreReported(): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [
      $this->areaOf('', 'Empty code'),
      $this->areaOf('B RA', 'A space'),
      $this->areaOf("B\nRA", 'A line break'),
      $this->areaOf('bra', 'Lower case'),
      $this->areaOf('IND', 'India'),
    ]));

    $this->assertSame(1, $report->createdCount());
    $this->assertSame(['IND' => ['name' => 'India', 'type' => 'country']], $this->storedAreas());
    $this->assertSame(4, $report->count(DataKind::Areas, EntryStatus::Invalid));
    foreach ($report->areas as $entry) {
      $this->assertStringNotContainsString("\n", $entry->message, 'A code is never copied into a message as it is.');
    }
    $this->assertStringContainsString('capital letters', $this->entryFor($report->areas, 'bra')->message);
  }

  /**
   * Tests that indicator codes that cannot be stored are reported.
   */
  public function testInvalidIndicatorCodesAreReported(): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [], [
      $this->indicatorOf('', 'Empty code'),
      $this->indicatorOf('SP POP', 'A space'),
      $this->indicatorOf("SP\tPOP", 'A tab'),
      $this->indicatorOf('SP.POP.TOTL', 'Population, total'),
    ]));

    $this->assertSame(1, $report->createdCount());
    $this->assertSame(['stub:SP.POP.TOTL' => 'Population, total'], $this->storedIndicators());
    $this->assertSame(3, $report->count(DataKind::Indicators, EntryStatus::Invalid));
  }

  /**
   * Tests that the same description given twice is used once.
   */
  public function testIdenticalDuplicatesAreUsedOnce(): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription(
      'stub',
      [$this->areaOf('BRA', 'Brazil'), $this->areaOf('BRA', 'Brazil')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population'), $this->indicatorOf('SP.POP.TOTL', 'Population')],
    ));

    $this->assertSame(2, $report->createdCount());
    $this->assertCount(1, $this->rows('oda_area'));
    $this->assertCount(1, $this->rows('oda_indicator'));
    $this->assertCount(1, $report->areas);
    $this->assertCount(1, $report->indicators);
    $this->assertCount(2, $report->warnings);
    $this->assertStringContainsString('2 times', $report->warnings[0]);
  }

  /**
   * Tests that two different descriptions of one code are never chosen from.
   */
  public function testConflictingDuplicatesAreAmbiguous(): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription(
      'stub',
      [$this->areaOf('BRA', 'Brazil'), $this->areaOf('BRA', 'Brasil'), $this->areaOf('IND', 'India')],
      [
        $this->indicatorOf('SP.POP.TOTL', 'Population'),
        $this->indicatorOf('SP.POP.TOTL', 'Population (another)'),
        $this->indicatorOf('NY.GDP.MKTP.CD', 'GDP'),
      ],
    ));

    $this->assertSame(EntryStatus::Ambiguous, $this->entryFor($report->areas, 'BRA')->status);
    $this->assertNull($this->entryFor($report->areas, 'BRA')->entityId);
    $this->assertSame(EntryStatus::Ambiguous, $this->entryFor($report->indicators, 'SP.POP.TOTL')->status);
    $this->assertSame(['IND' => ['name' => 'India', 'type' => 'country']], $this->storedAreas(), 'Neither description of BRA was used.');
    $this->assertSame(['stub:NY.GDP.MKTP.CD' => 'GDP'], $this->storedIndicators());
  }

  /**
   * Tests that indicator codes that differ only in case are not both created.
   */
  public function testIndicatorCodesDifferingOnlyInCaseAreNotCreated(): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [], [
      $this->indicatorOf('SP.POP.TOTL', 'Population'),
      $this->indicatorOf('sp.pop.totl', 'Population in lower case'),
      $this->indicatorOf('NY.GDP.MKTP.CD', 'GDP'),
    ]));

    $this->assertSame(EntryStatus::Ambiguous, $this->entryFor($report->indicators, 'SP.POP.TOTL')->status);
    $this->assertSame(EntryStatus::Ambiguous, $this->entryFor($report->indicators, 'sp.pop.totl')->status);
    $this->assertSame(['stub:NY.GDP.MKTP.CD' => 'GDP'], $this->storedIndicators(), 'A database that ignores case could not hold both, and neither is picked.');
  }

  /**
   * Tests that nothing is created beside a stored code that differs in case.
   */
  public function testNothingIsCreatedBesideStoredCaseVariants(): void {
    $this->storeArea('bra', 'Stored in lower case');
    $this->storeIndicator('stub', 'SP.POP.TOTL', 'Population, total');
    $mapped = $this->container->get('oda_core.entity_id_mapper')->mapIndicators('stub', ['sp.pop.totl'])->problem('sp.pop.totl');
    if ($mapped?->reason !== MappingFailure::CaseMismatch) {
      $this->markTestSkipped('This database tells codes apart by case, so no code differs from a stored one only in case.');
    }
    $before = $this->snapshot();

    $report = $this->synchronizer()->synchronize(new MetadataDescription(
      'stub',
      [$this->areaOf('BRA', 'Brazil')],
      [$this->indicatorOf('sp.pop.totl', 'Population in lower case')],
    ));

    $area = $this->entryFor($report->areas, 'BRA');
    $this->assertSame(EntryStatus::CaseMismatch, $area->status);
    $this->assertNull($area->entityId, 'The stored area is not used.');
    $indicator = $this->entryFor($report->indicators, 'sp.pop.totl');
    $this->assertSame(EntryStatus::CaseMismatch, $indicator->status);
    $this->assertNull($indicator->entityId);
    $this->assertSame($before, $this->snapshot(), 'No entity was created beside the stored one.');
  }

  /**
   * Tests that a code with several stored entities is not given to any.
   */
  public function testStoredDuplicatesAreNeverChosenFrom(): void {
    $this->database()->schema()->dropUniqueKey('oda_area', 'oda_area__code');
    $this->database()->schema()->dropUniqueKey('oda_indicator', 'oda_indicator__provider_code');
    $this->storeArea('BRA', 'Brazil');
    $this->storeArea('BRA', 'Brazil again');
    $this->storeIndicator('stub', 'SP.POP.TOTL', 'Population');
    $this->storeIndicator('stub', 'SP.POP.TOTL', 'Population again');

    $report = $this->synchronizer()->synchronize(new MetadataDescription(
      'stub',
      [$this->areaOf('BRA', 'Brazil'), $this->areaOf('IND', 'India')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population'), $this->indicatorOf('NY.GDP.MKTP.CD', 'GDP')],
    ));

    foreach ([[$report->areas, 'BRA'], [$report->indicators, 'SP.POP.TOTL']] as [$entries, $code]) {
      $entry = $this->entryFor($entries, $code);
      $this->assertSame(EntryStatus::Ambiguous, $entry->status);
      $this->assertNull($entry->entityId, 'No ID is given when there are two to choose from.');
    }
    $this->assertSame(EntryStatus::Created, $this->entryFor($report->areas, 'IND')->status, 'The other codes are not held back.');
    $this->assertSame(EntryStatus::Created, $this->entryFor($report->indicators, 'NY.GDP.MKTP.CD')->status);
    $this->assertCount(3, $this->rows('oda_area'), 'Two stored BRA and the new IND. No third BRA.');
    $this->assertCount(3, $this->rows('oda_indicator'));
  }

  /**
   * Tests that what the provider could not describe becomes entries.
   */
  public function testProblemsOfTheProviderBecomeEntries(): void {
    $description = new MetadataDescription(
      'stub',
      [$this->areaOf('BRA', 'Brazil')],
      [$this->indicatorOf('SP.POP.TOTL', 'Population')],
      [
        new MetadataProblem(DataKind::Areas, 'ZZZ', MetadataFailure::Unknown, 'The source has no area ZZZ.'),
        new MetadataProblem(DataKind::Areas, 'CCC', MetadataFailure::Conflict, 'Two records for CCC.'),
        new MetadataProblem(DataKind::Indicators, 'NOPE', MetadataFailure::Unknown, 'The source has no indicator NOPE.'),
        new MetadataProblem(DataKind::Indicators, 'bad code', MetadataFailure::Invalid, 'Not a code.'),
      ],
    );

    $report = $this->synchronizer()->synchronize($description);

    $this->assertSame(EntryStatus::Unknown, $this->entryFor($report->areas, 'ZZZ')->status);
    $this->assertSame(EntryStatus::Ambiguous, $this->entryFor($report->areas, 'CCC')->status);
    $this->assertSame(EntryStatus::Unknown, $this->entryFor($report->indicators, 'NOPE')->status);
    $this->assertSame(EntryStatus::Invalid, $this->entryFor($report->indicators, 'bad code')->status);
    $this->assertSame('The source has no area ZZZ.', $this->entryFor($report->areas, 'ZZZ')->message, 'The reason of the provider is kept.');
    $this->assertSame(4, $report->problemCount());
    $this->assertSame(['BRA' => ['name' => 'Brazil', 'type' => 'country']], $this->storedAreas(), 'No entity was created for a problem.');
    $this->assertSame(2, $report->createdCount(), 'What could be described was created.');
    foreach ([...$report->areas, ...$report->indicators] as $entry) {
      $this->assertSame($entry->status->hasEntity(), $entry->entityId !== NULL, 'An ID goes with an entity, and with nothing else.');
    }
  }

  /**
   * Tests that an entity that would not be valid is reported, not created.
   */
  public function testEntityThatFailsValidationIsNotCreated(): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription(
      'stub',
      [
        $this->areaOf(str_repeat('A', 17), 'A code that is too long'),
        $this->areaOf('EMP', ''),
        $this->areaOf('BRA', 'Brazil'),
      ],
      [
        $this->indicatorOf('LONG.NAME', str_repeat('n', 513)),
        $this->indicatorOf('SP.POP.TOTL', 'Population'),
      ],
    ));

    $this->assertSame(EntryStatus::Invalid, $this->entryFor($report->areas, str_repeat('A', 17))->status);
    $this->assertSame(EntryStatus::Invalid, $this->entryFor($report->areas, 'EMP')->status);
    $this->assertSame(EntryStatus::Invalid, $this->entryFor($report->indicators, 'LONG.NAME')->status);
    $this->assertStringContainsString('not valid', $this->entryFor($report->indicators, 'LONG.NAME')->message);
    $this->assertSame(['BRA' => ['name' => 'Brazil', 'type' => 'country']], $this->storedAreas());
    $this->assertSame(['stub:SP.POP.TOTL' => 'Population'], $this->storedIndicators());
  }

  /**
   * Tests a mixed description: what can be done is done, the rest is told.
   */
  public function testPartialOutcomeIsReportedInFull(): void {
    $this->storeArea('IND', 'India');

    $report = $this->synchronizer()->synchronize(new MetadataDescription(
      'stub',
      [
        $this->areaOf('BRA', 'Brazil'),
        $this->areaOf('IND', 'India'),
        $this->areaOf('XXX', 'No type', NULL),
        $this->areaOf('bad', 'Lower case'),
      ],
      [$this->indicatorOf('SP.POP.TOTL', 'Population')],
      [new MetadataProblem(DataKind::Areas, 'ZZZ', MetadataFailure::Unknown, 'Unknown.')],
    ));

    $this->assertSame([
      'areas' => [
        'reused' => 1,
        'created' => 1,
        'would_create' => 0,
        'unknown' => 1,
        'invalid' => 2,
        'ambiguous' => 0,
        'case_mismatch' => 0,
      ],
      'indicators' => [
        'reused' => 0,
        'created' => 1,
        'would_create' => 0,
        'unknown' => 0,
        'invalid' => 0,
        'ambiguous' => 0,
        'case_mismatch' => 0,
      ],
    ], $report->counts());
    $this->assertSame(3, $report->problemCount());
    $this->assertSame(2, $report->createdCount());
    $this->assertSame(
      'Synchronized metadata of stub (areas: 1 reused, 1 created, 1 unknown, 2 invalid; indicators: 1 created)',
      $report->summary(),
    );
  }

  /**
   * Tests that a failure while storing leaves nothing behind.
   *
   * The indicator table disappears after the lookups, as a failing database
   * would. The area was saved first, and has to go with the failure.
   */
  public function testFailureWhileStoringLeavesNothingBehind(): void {
    $mapper = new SpyMapper(
      $this->container->get('oda_core.entity_id_mapper'),
      NULL,
      function (string $kind): void {
        // The indicators are the last lookup before the entities are stored.
        if ($kind === 'indicators') {
          $this->database()->schema()->dropTable('oda_indicator');
        }
      },
    );
    $description = new MetadataDescription('stub', [$this->areaOf('AAA', 'First area')], [$this->indicatorOf('SP.POP.TOTL', 'Population')]);

    try {
      $this->synchronizerWith($mapper)->synchronize($description);
      $this->fail('The failure must reach the caller.');
    }
    catch (MetadataSyncException $e) {
      $this->assertStringContainsString('nothing was stored', $e->getMessage());
      $this->assertNotNull($e->getPrevious(), 'The cause is kept.');
    }

    $this->assertSame([], $this->storedAreas(), 'The area that was saved before the failure was rolled back.');
    $storage = $this->container->get('entity_type.manager')->getStorage('oda_area');
    $this->assertNull($storage->load(1), 'It is not left in the memory of the storage either.');
  }

  /**
   * Tests that one line is logged for a run that stored something.
   */
  public function testLogsOneLineForRunThatStoredSomething(): void {
    $logger = new RecordingLogger();
    $synchronizer = $this->synchronizerWith(NULL, $logger);
    $description = new MetadataDescription('stub', [$this->areaOf('BRA', 'Brazil'), $this->areaOf('IND', 'India')]);

    $synchronizer->synchronize($description);

    $this->assertSame([
      ['level' => 'info', 'message' => 'Synchronized metadata of stub (areas: 2 created; indicators: none)'],
    ], $logger->records);
  }

  /**
   * Tests that a run that found a problem is logged as a warning.
   */
  public function testLogsWarningForRunThatFoundProblem(): void {
    $logger = new RecordingLogger();

    $this->synchronizerWith(NULL, $logger)->synchronize(new MetadataDescription(
      'stub',
      [],
      [],
      [new MetadataProblem(DataKind::Areas, 'ZZZ', MetadataFailure::Unknown, 'Unknown.')],
    ));

    $this->assertCount(1, $logger->records);
    $this->assertSame('warning', $logger->records[0]['level']);
    $this->assertStringContainsString('1 unknown', $logger->records[0]['message']);
  }

  /**
   * Tests that a run with nothing to say, and a dry run, log nothing.
   */
  public function testLogsNothingWhenThereIsNothingToSay(): void {
    $this->storeArea('BRA', 'Brazil');
    $logger = new RecordingLogger();
    $synchronizer = $this->synchronizerWith(NULL, $logger);

    $synchronizer->synchronize(new MetadataDescription('stub', [$this->areaOf('BRA', 'Brazil')]));
    $synchronizer->synchronize(new MetadataDescription('stub', [$this->areaOf('IND', 'India')], [], [new MetadataProblem(DataKind::Areas, 'ZZZ', MetadataFailure::Unknown, 'Unknown.')]), TRUE);

    $this->assertSame([], $logger->records);
  }

  /**
   * Tests that the lookups of what exists do not grow with the amount.
   */
  public function testLooksUpWhatExistsInBulk(): void {
    $large = $this->manyEntities(150, 30);
    $small = new MetadataDescription('small', [$this->areaOf('ONE')], [$this->indicatorOf('ONE.ONE')]);
    $this->synchronizer()->synchronize($large);
    $this->synchronizer()->synchronize($small);

    Database::startLog('large');
    $again = $this->synchronizer()->synchronize($large);
    $large_selects = $this->selectsOnOdaTables(Database::getLog('large'));
    Database::startLog('small');
    $this->synchronizer()->synchronize($small);
    $small_selects = $this->selectsOnOdaTables(Database::getLog('small'));

    $this->assertSame(180, $again->count(DataKind::Areas, EntryStatus::Reused) + $again->count(DataKind::Indicators, EntryStatus::Reused));
    $this->assertCount(count($small_selects), $large_selects, 'A hundred and eighty codes take as many queries as two.');
    $this->assertLessThanOrEqual(4, count($large_selects), 'One lookup and one load of the stored entities, for each of the two kinds.');
  }

  /**
   * Tests that creating costs queries for what is created, and not more.
   */
  public function testCreatingCostsQueriesInProportionToWhatIsCreated(): void {
    Database::startLog('creating');
    $report = $this->synchronizer()->synchronize($this->manyEntities(40, 10));
    $log = Database::getLog('creating');

    $this->assertSame(50, $report->createdCount());
    // Two lookups, and one check of validity for each area: the entity checks
    // for itself that its code is not used, which the lookups already know.
    $this->assertLessThanOrEqual(2 + 40, count($this->selectsOnOdaTables($log)));

    $inserts = ['oda_area' => 0, 'oda_indicator' => 0];
    foreach ($log as $entry) {
      if (preg_match('/^INSERT INTO "[^"]*(oda_area|oda_indicator)"/i', (string) $entry['query'], $match) === 1) {
        $inserts[$match[1]]++;
      }
    }
    $this->assertSame(['oda_area' => 40, 'oda_indicator' => 10], $inserts, 'One insert for each new entity, and none twice.');
  }

  /**
   * Tests that a provider ID that cannot be one stops the run before storing.
   */
  public function testInvalidProviderIdStopsBeforeAnythingIsStored(): void {
    $before = $this->snapshot();

    try {
      $this->synchronizer()->synchronize(new MetadataDescription('not a plugin id', [$this->areaOf('BRA', 'Brazil')], [$this->indicatorOf('SP.POP.TOTL', 'Population')]));
      $this->fail('A provider ID with spaces must be refused.');
    }
    catch (\InvalidArgumentException) {
      $this->assertSame($before, $this->snapshot(), 'Not even the area was stored.');
    }
  }

  /**
   * Tests that an empty description is a quiet success.
   */
  public function testEmptyDescription(): void {
    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub'));

    $this->assertSame([], $report->areas);
    $this->assertSame([], $report->indicators);
    $this->assertSame(0, $report->createdCount());
    $this->assertSame(0, $report->problemCount());
    $this->assertSame('Synchronized metadata of stub (areas: none; indicators: none)', $report->summary());
  }

  /**
   * Tests that no observation is read or written by a synchronization.
   */
  public function testObservationTableIsNotTouched(): void {
    $this->synchronizer()->synchronize(new MetadataDescription('stub', [$this->areaOf('BRA', 'Brazil')], [$this->indicatorOf('SP.POP.TOTL', 'Population')]));
    $this->synchronizer()->synchronize(new MetadataDescription('stub', [$this->areaOf('BRA', 'Brazil')], [$this->indicatorOf('SP.POP.TOTL', 'Population')]));

    $this->assertSame([], $this->rows('oda_observation'));
  }

  /**
   * Makes a description of many areas and indicators.
   *
   * @param int $areas
   *   How many areas.
   * @param int $indicators
   *   How many indicators.
   */
  private function manyEntities(int $areas, int $indicators): MetadataDescription {
    $area_descriptors = [];
    for ($i = 0; $i < $areas; $i++) {
      $area_descriptors[] = $this->areaOf(sprintf('A%03d', $i));
    }
    $indicator_descriptors = [];
    for ($i = 0; $i < $indicators; $i++) {
      $indicator_descriptors[] = $this->indicatorOf(sprintf('IND.%03d', $i));
    }
    return new MetadataDescription('stub', $area_descriptors, $indicator_descriptors);
  }

  /**
   * Returns the SELECT queries on the tables of areas and indicators.
   *
   * @param array<int, array<string, mixed>> $log
   *   The queries that were logged.
   *
   * @return list<array<string, mixed>>
   *   The ones that read areas or indicators.
   */
  private function selectsOnOdaTables(array $log): array {
    return array_values(array_filter(
      $log,
      static fn (array $entry): bool => stripos((string) $entry['query'], 'SELECT') === 0
        && (str_contains((string) $entry['query'], 'oda_area') || str_contains((string) $entry['query'], 'oda_indicator')),
    ));
  }

  /**
   * Tests that an area descriptor keeps everything it was given.
   */
  public function testAreaDescriptorIsKeptWhole(): void {
    $descriptor = new AreaDescriptor('HIC', 'High income', Area::TYPE_AGGREGATE, ['XD'], 'XD');

    $report = $this->synchronizer()->synchronize(new MetadataDescription('stub', [$descriptor]));

    $entry = $report->areas[0];
    $this->assertSame(
      ['XD', 'HIC', 'High income', 'aggregate', ['XD']],
      [$entry->requested, $entry->code, $entry->name, $entry->type, $entry->aliases],
    );
  }

}
