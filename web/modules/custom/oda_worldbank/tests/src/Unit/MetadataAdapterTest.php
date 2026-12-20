<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\oda_worldbank\Support\CollectingLogger;
use Drupal\Tests\oda_worldbank\Support\FixedTime;
use Drupal\Tests\oda_worldbank\Support\LookupTrait;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Metadata\AreaDescriptor;
use Drupal\oda_core\Metadata\IndicatorDescriptor;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Metadata\MetadataFailure;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_worldbank\Lookup\MetadataLookup;
use Drupal\oda_worldbank\Metadata\MetadataAdapter;
use Drupal\oda_worldbank\WorldBank\Client;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;
use Drupal\oda_worldbank\WorldBank\Validator;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how the World Bank's lists are told to the platform.
 *
 * The real lookup, client and normalizer are used, answered from the saved
 * responses. The adapter must say what the lists say and no more: the income
 * groups are the case it exists for, and none of them may be written into the
 * code, only read from the areas list.
 */
#[Group('oda_worldbank')]
class MetadataAdapterTest extends UnitTestCase {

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
   * Builds the adapter, answered from the given list.
   *
   * @param array<mixed> $queue
   *   Responses, or exceptions to throw.
   */
  private function adapter(array $queue = []): MetadataAdapter {
    $client = new Client($this->mockClient($queue), new Validator(), new FixedTime(), new CollectingLogger());
    $normalizer = new Normalizer();
    return new MetadataAdapter(new MetadataLookup(new UrlBuilder(), $client, $normalizer), $normalizer);
  }

  /**
   * Makes the answers of a description: the areas list, then each indicator.
   *
   * @param string $areas
   *   The areas fixture.
   * @param string ...$indicators
   *   The indicator fixtures, one for each indicator asked for.
   *
   * @return list<\GuzzleHttp\Psr7\Response>
   *   The answers.
   */
  private static function answers(string $areas = 'areas-all.json', string ...$indicators): array {
    return array_values(array_map(
      static fn (string $fixture): Response => self::jsonResponse(self::fixtureBody($fixture)),
      [$areas, ...$indicators],
    ));
  }

  /**
   * Finds the descriptor of an area by the code it is stored under.
   */
  private function area(MetadataDescription $description, string $code): AreaDescriptor {
    foreach ($description->areas as $area) {
      if ($area->code === $code) {
        return $area;
      }
    }
    $this->fail("No descriptor for $code.");
  }

  /**
   * Tests that countries are described with the codes and name of the list.
   */
  public function testDescribesCountriesByEitherCode(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'IN']));

    $this->assertSame('worldbank', $description->provider);
    $this->assertSame([], $description->problems);
    $this->assertCount(2, $description->areas);
    $brazil = $this->area($description, 'BRA');
    $this->assertSame(
      ['Brazil', 'country', ['BR'], 'BRA'],
      [$brazil->name, $brazil->type, $brazil->aliases, $brazil->requested],
    );
    $india = $this->area($description, 'IND');
    $this->assertSame(
      ['India', 'country', ['IN'], 'IN'],
      [$india->name, $india->type, $india->aliases, $india->requested],
      'An area asked for by its 2-letter code is stored under its 3-letter code.',
    );
    $this->assertSame(0, $this->answersLeft());
  }

  /**
   * Tests that an indicator is described with all that the API says.
   */
  public function testDescribesIndicators(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));
    $record = self::fixtureDecoded('indicator-population.json')[1][0];

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['BRA']));

    $this->assertCount(1, $description->indicators);
    $indicator = $description->indicators[0];
    $this->assertSame('SP.POP.TOTL', $indicator->code);
    $this->assertSame('Population, total', $indicator->name);
    $this->assertSame($record['sourceNote'], $indicator->description);
    $this->assertSame('World Development Indicators', $indicator->source);
  }

  /**
   * Tests that all five income groups are described as aggregates.
   *
   * They have no 3-letter code in the data, and are known there by their
   * 2-letter code. Only the areas list connects the two.
   *
   * @param string $asked
   *   The code the request used: the 2-letter or the 3-letter one.
   * @param string $iso2
   *   The 2-letter code.
   * @param string $stored
   *   The 3-letter code, which is the code the area is stored under.
   * @param string $name
   *   The name.
   */
  #[DataProvider('incomeGroups')]
  public function testDescribesIncomeGroupsAsAggregates(string $asked, string $iso2, string $stored, string $name): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], [$asked]));

    $this->assertSame([], $description->problems);
    $this->assertCount(1, $description->areas);
    $group = $description->areas[0];
    $this->assertSame($stored, $group->code, 'The code the area is stored under.');
    $this->assertSame($name, $group->name);
    $this->assertSame('aggregate', $group->type, 'An income group is an aggregate, as the list says.');
    $this->assertSame([$iso2], $group->aliases, 'The 2-letter code the data uses is kept.');
    $this->assertSame($asked, $group->requested);
  }

  /**
   * Provides each income group by each of its two codes.
   *
   * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
   *   The code asked for, the 2-letter code, the 3-letter code, the name.
   */
  public static function incomeGroups(): array {
    $cases = [];
    foreach (self::INCOME_GROUPS as $iso2 => [$iso3, $name]) {
      $cases["$name by $iso2"] = [$iso2, $iso2, $iso3, $name];
      $cases["$name by $iso3"] = [$iso3, $iso2, $iso3, $name];
    }
    return $cases;
  }

  /**
   * Tests that all five income groups are described in one request.
   */
  public function testDescribesAllIncomeGroupsTogether(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], array_keys(self::INCOME_GROUPS)));

    $this->assertSame([], $description->problems);
    $found = [];
    foreach ($description->areas as $area) {
      $found[$area->aliases[0]] = [$area->code, $area->name, $area->type];
    }
    $expected = [];
    foreach (self::INCOME_GROUPS as $iso2 => [$iso3, $name]) {
      $expected[$iso2] = [$iso3, $name, 'aggregate'];
    }
    $this->assertSame($expected, $found);
  }

  /**
   * Tests that nothing about the income groups is written in the code.
   *
   * The pairs come from the areas list, which is the World Bank's own word on
   * them. Code that held them would go wrong the day the list changes.
   */
  public function testNoIncomeGroupIsWrittenIntoTheCode(): void {
    $literals = ['XD', 'XM', 'XN', 'XT', 'XY', 'HIC', 'LIC', 'LMC', 'UMC', 'INX'];
    $root = dirname(__DIR__, 3) . '/src';
    $hits = [];

    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
        continue;
      }
      foreach (\PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
        // Only strings are looked at: comments may explain, and must be free.
        if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && in_array(trim($token->text, '\'"'), $literals, TRUE)) {
          $hits[] = $file->getFilename() . ' has the text ' . $token->text;
        }
      }
    }

    $this->assertSame([], $hits);
  }

  /**
   * Tests that an area that the list does not have is a problem, not a guess.
   */
  public function testUnknownAreaIsReportedAsProblem(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'ZZZ']));

    $this->assertCount(1, $description->areas);
    $this->assertCount(1, $description->problems);
    $problem = $description->problems[0];
    $this->assertSame(
      [DataKind::Areas, 'ZZZ', MetadataFailure::Unknown],
      [$problem->kind, $problem->requested, $problem->failure],
    );
    $this->assertNotSame('', $problem->message);
  }

  /**
   * Tests that two names for one area are described as one area.
   */
  public function testTwoNamesOfOneAreaAreDescribedOnce(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['XD', 'HIC']));

    $this->assertCount(1, $description->areas);
    $this->assertSame('XD', $description->areas[0]->requested, 'The first name is the one that is kept.');
    $this->assertSame([], $description->problems);
    $this->assertCount(1, array_filter($description->warnings, static fn (string $warning): bool => str_contains($warning, 'same area')));
  }

  /**
   * Tests that a request for every area describes every area of the list.
   */
  public function testEveryAreaIsDescribedForAllAreas(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));
    $records = self::fixtureDecoded('areas-all.json')[1];

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['all']));

    $this->assertCount(count($records), $description->areas, 'The whole list.');
    $this->assertSame([], $description->problems);
    foreach ($description->areas as $area) {
      $this->assertNull($area->requested, 'No name from the request: the areas came from the word "all".');
      $this->assertContains($area->type, ['country', 'aggregate']);
    }
    $aggregates = array_filter($description->areas, static fn (AreaDescriptor $area): bool => $area->type === 'aggregate');
    $this->assertCount(79, $aggregates);
    foreach (self::INCOME_GROUPS as $iso2 => [$iso3]) {
      $this->assertSame([$iso2], $this->area($description, $iso3)->aliases);
    }
  }

  /**
   * Tests that codes the list holds in conflicting ways are reported.
   */
  public function testConflictingRecordsAreReportedAsConflicts(): void {
    $adapter = $this->adapter(self::answers('areas-duplicate-codes.json', 'indicator-population.json'));

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['all']));

    $conflicts = [];
    foreach ($description->problemsAbout(DataKind::Areas) as $problem) {
      $this->assertSame(MetadataFailure::Conflict, $problem->failure);
      $conflicts[] = $problem->requested;
    }
    $this->assertContains('AAA', $conflicts, 'Two different areas have the code AAA.');
    $codes = array_map(static fn (AreaDescriptor $area): string => $area->code, $description->areas);
    $this->assertNotContains('AAA', $codes, 'Neither of them is described.');
    $this->assertContains('BRA', $codes, 'The same record twice is one area.');
    $this->assertContains('IND', $codes);
  }

  /**
   * Tests that a name the list holds in conflicting ways is a conflict.
   *
   * @param string $asked
   *   The code asked for.
   */
  #[DataProvider('conflictingNames')]
  public function testNamedAreaWithConflictingRecordsIsConflict(string $asked): void {
    $adapter = $this->adapter(self::answers('areas-duplicate-codes.json', 'indicator-population.json'));

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], [$asked, 'IND']));

    $this->assertCount(1, $description->areas, 'Only India.');
    $this->assertSame(MetadataFailure::Conflict, $description->problems[0]->failure);
    $this->assertSame($asked, $description->problems[0]->requested);
  }

  /**
   * Provides names that the duplicates fixture makes conflicting.
   *
   * @return array<string, array{0: string}>
   *   The code.
   */
  public static function conflictingNames(): array {
    return [
      'a code of two different areas' => ['AAA'],
      'a 2-letter code of two areas' => ['ZZ'],
    ];
  }

  /**
   * Tests that what the list does not say is not made up.
   */
  public function testMissingDetailsStayMissing(): void {
    $adapter = $this->adapter(self::answers('areas-optional-missing.json', 'indicator-population.json'));

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['all']));

    $this->assertNull($this->area($description, 'NOR')->type, 'No region: the type cannot be known, and is not guessed.');
    $this->assertSame([], $this->area($description, 'NOI')->aliases, 'No 2-letter code: no alias.');
    $this->assertSame('aggregate', $this->area($description, 'AGG')->type);
  }

  /**
   * Tests that an indicator the API does not know is a problem.
   */
  public function testUnknownIndicatorIsReportedAsProblem(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'error-invalid-value.json'));

    $description = $adapter->describe(DataRequest::observations(['NOT.AN.INDICATOR'], ['BRA']));

    $this->assertSame([], $description->indicators);
    $this->assertCount(1, $description->problems);
    $problem = $description->problems[0];
    $this->assertSame(
      [DataKind::Indicators, 'NOT.AN.INDICATOR', MetadataFailure::Unknown],
      [$problem->kind, $problem->requested, $problem->failure],
    );
    $this->assertCount(1, $description->areas, 'The area is still described.');
  }

  /**
   * Tests that an indicator the API describes in two ways is a conflict.
   */
  public function testIndicatorWithDifferentDescriptionsIsConflict(): void {
    $records = self::fixtureDecoded('indicator-population.json');
    $changed = $records;
    $changed[1][0]['name'] = 'Population, total (another description)';
    $header = $records[0];
    $header['total'] = 2;
    $both = [$header, [$records[1][0], $changed[1][0]]];
    $adapter = $this->adapter([
      self::jsonResponse(self::fixtureBody('areas-all.json')),
      self::jsonResponse(json_encode($both, JSON_THROW_ON_ERROR)),
    ]);

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['BRA']));

    $this->assertSame([], $description->indicators, 'Neither description is chosen.');
    $this->assertSame(MetadataFailure::Conflict, $description->problems[0]->failure);
  }

  /**
   * Tests that an indicator that was asked for and not sent is unknown.
   */
  public function testIndicatorThatIsNotInTheAnswerIsUnknown(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));

    $other = $adapter->describe(DataRequest::observations(['SP.POP.GROW'], ['BRA']));

    $this->assertSame([], $other->indicators, 'The answer was about another indicator.');
    $this->assertSame(MetadataFailure::Unknown, $other->problems[0]->failure);
    $this->assertSame('SP.POP.GROW', $other->problems[0]->requested);
  }

  /**
   * Tests that an indicator code that is not a code is reported as invalid.
   *
   * Only the areas list is answered: a request for the indicator would fail.
   */
  public function testInvalidIndicatorCodeIsReportedAsInvalid(): void {
    $adapter = $this->adapter(self::answers('areas-all.json'));

    $description = $adapter->describe(DataRequest::observations(['bad code!'], ['BRA']));

    $this->assertSame([], $description->indicators);
    $this->assertSame(MetadataFailure::Invalid, $description->problems[0]->failure);
    $this->assertSame('bad code!', $description->problems[0]->requested);
    $this->assertCount(1, $description->areas, 'The area is still described.');
  }

  /**
   * Tests that too many indicators are refused before anything is fetched.
   */
  public function testTooManyIndicatorsAreRefusedBeforeAnythingIsFetched(): void {
    $adapter = $this->adapter();
    $codes = [];
    for ($i = 0; $i <= MetadataLookup::MAX_INDICATORS; $i++) {
      $codes[] = "IND.$i";
    }

    try {
      $adapter->describe(DataRequest::observations($codes, ['BRA']));
      $this->fail('More indicators than the API lookup allows must be refused.');
    }
    catch (InvalidRequestException $e) {
      $this->assertStringContainsString('At most 60', $e->problems[0]);
    }
    // The list of answers is empty: a request for the areas would have failed
    // with another exception, not with this one.
    $this->assertCount(0, $this->mockHandler);
  }

  /**
   * Tests that a repeated indicator does not count twice towards the limit.
   */
  public function testRepeatedIndicatorsCountOnce(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));
    $codes = array_fill(0, MetadataLookup::MAX_INDICATORS + 5, 'SP.POP.TOTL');

    $description = $adapter->describe(DataRequest::observations($codes, ['BRA']));

    $this->assertCount(1, $description->indicators);
  }

  /**
   * Tests that only a request for observations can be described.
   */
  public function testOnlyObservationsCanBeDescribed(): void {
    $adapter = $this->adapter();

    $this->expectException(InvalidRequestException::class);
    $adapter->describe(DataRequest::areas(['BRA']));
  }

  /**
   * Tests that a failure to read the areas list is not hidden.
   *
   * @param \GuzzleHttp\Psr7\Response $answer
   *   What the API answers to the request for the list.
   * @param class-string<\Throwable> $exception
   *   What must be thrown.
   */
  #[DataProvider('brokenAreaLists')]
  public function testAreaListFailureIsNotHidden(Response $answer, string $exception): void {
    $adapter = $this->adapter([$answer]);

    $this->expectException($exception);
    $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['BRA']));
  }

  /**
   * Provides answers that cannot make a list.
   *
   * @return array<string, array{0: \GuzzleHttp\Psr7\Response, 1: class-string<\Throwable>}>
   *   The answer, and what is thrown for it.
   */
  public static function brokenAreaLists(): array {
    return [
      'the server fails' => [new Response(503, [], 'Down'), TransportException::class],
      'the answer is cut off' => [
        self::jsonResponse(self::fixtureBody('malformed-truncated.json')),
        InvalidResponseException::class,
      ],
      'the API reports an error' => [
        self::jsonResponse(self::fixtureBody('error-invalid-value.json')),
        InvalidResponseException::class,
      ],
    ];
  }

  /**
   * Tests that a failure of the API for the indicators is not hidden.
   */
  public function testIndicatorTransportFailureIsNotHidden(): void {
    $adapter = $this->adapter([
      self::jsonResponse(self::fixtureBody('areas-all.json')),
      new Response(500, [], 'Down'),
    ]);

    $this->expectException(TransportException::class);
    $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['BRA']));
  }

  /**
   * Tests that a description is made of values, with nothing from the lookup.
   */
  public function testDescriptionIsPlainData(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));

    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['XD', 'BRA']));

    $classes = [MetadataDescription::class, AreaDescriptor::class, IndicatorDescriptor::class];
    $kept = unserialize(serialize($description), ['allowed_classes' => $classes]);
    $this->assertEquals($description, $kept);
  }

  /**
   * Tests that income-group observations are kept when the areas are known.
   *
   * Without the areas, they have no 3-letter code and the normalizer drops
   * them. With the description, they are kept under the code the area has.
   */
  public function testNormalizeKeepsTheObservationsOfIncomeGroups(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));
    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'WLD', 'XD', 'XY', 'XT']));
    $raw = self::rawResponse('observations-income-groups.json', DataKind::Observations);
    $without = (new Normalizer())->normalize($raw);

    $with = $adapter->normalize($raw, $description);

    $this->assertSame(['BRA', 'WLD'], array_values(array_unique(array_column($without->observations, 'area'))), 'The generic contract is as it was: the groups are left out.');
    $this->assertSame(['BRA', 'HIC', 'INX', 'UMC', 'WLD'], $this->sorted(array_column($with->observations, 'area')));
    $this->assertCount(5, $with->observations);
    $this->assertSame([], array_filter($with->warnings, static fn (string $warning): bool => str_contains($warning, 'no 3-letter code') || str_contains($warning, 'skipped')), 'Nothing is left out for want of an area.');
    $by_area = array_column($with->observations, 'value', 'area');
    $this->assertSame(1398750706.0, (float) $by_area['HIC']);
    $this->assertNull($by_area['INX'], 'Not classified has no value, which stays no value.');
  }

  /**
   * Tests that every one of the five groups is kept, with a response for all.
   *
   * The response is made in the test from a real record, with the name and
   * code of each group changed to the ones of the areas list, because no saved
   * response holds all five.
   */
  public function testNormalizeKeepsAllFiveIncomeGroups(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));
    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], array_keys(self::INCOME_GROUPS)));
    $decoded = self::fixtureDecoded('observations-income-groups.json');
    $template = $decoded[1][1];
    $records = [];
    $value = 1000;
    foreach (self::INCOME_GROUPS as $iso2 => [, $name]) {
      $record = $template;
      $record['country'] = ['id' => $iso2, 'value' => $name];
      $record['value'] = $value++;
      $records[] = $record;
    }
    $decoded[0]['total'] = 5;
    $decoded[1] = $records;

    $result = $adapter->normalize(self::rawResponseFrom($decoded, DataKind::Observations), $description);

    $this->assertSame(['HIC', 'INX', 'LIC', 'LMC', 'UMC'], $this->sorted(array_column($result->observations, 'area')));
    $this->assertCount(5, $result->observations, 'None of the five is discarded.');
    $by_area = array_column($result->observations, 'value', 'area');
    $this->assertEquals(['HIC' => 1000, 'LIC' => 1001, 'LMC' => 1002, 'UMC' => 1003, 'INX' => 1004], $by_area, 'Each group has its own value: none was taken for another.');
  }

  /**
   * Tests that countries and aggregates normalize as they do without areas.
   *
   * @param string $fixture
   *   The observations fixture.
   * @param list<string> $areas
   *   The areas to describe.
   */
  #[DataProvider('ordinaryResponses')]
  public function testNormalizeLeavesOrdinaryResponsesAsTheyAre(string $fixture, array $areas): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));
    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], $areas));
    $raw = self::rawResponse($fixture, DataKind::Observations);

    $with = $adapter->normalize($raw, $description);
    $without = (new Normalizer())->normalize($raw);

    $this->assertNotEmpty($with->observations);
    $this->assertSame($without->observations, $with->observations);
    $this->assertEquals($without->provenance, $with->provenance);
    $this->assertEquals($without->pagination, $with->pagination);
  }

  /**
   * Provides responses with no income group in them.
   *
   * @return array<string, array{0: string, 1: list<string>}>
   *   The fixture and the areas to describe.
   */
  public static function ordinaryResponses(): array {
    return [
      'one country' => ['observations-single-country.json', ['BRA']],
      'several countries' => ['observations-multi-country.json', ['BRA', 'IND']],
      'an aggregate' => ['observations-aggregate.json', ['WLD']],
      'a missing value' => ['observations-null-value.json', ['BRA']],
    ];
  }

  /**
   * Tests that normalizing uses no network.
   */
  public function testNormalizeUsesNoNetwork(): void {
    $adapter = $this->adapter(self::answers('areas-all.json', 'indicator-population.json'));
    $description = $adapter->describe(DataRequest::observations(['SP.POP.TOTL'], ['BRA']));
    $this->assertSame(0, $this->answersLeft());

    $adapter->normalize(self::rawResponse('observations-single-country.json', DataKind::Observations), $description);

    $this->assertCount(0, $this->mockHandler, 'The list of answers was empty: a request would have failed.');
  }

  /**
   * Tests that a description of another provider is refused.
   */
  public function testNormalizeRefusesDescriptionOfAnotherProvider(): void {
    $adapter = $this->adapter();

    $this->expectException(\LogicException::class);
    $adapter->normalize(self::rawResponse('observations-single-country.json', DataKind::Observations), new MetadataDescription('someone_else'));
  }

  /**
   * Sorts a list of codes.
   *
   * @param array<mixed> $codes
   *   The codes.
   *
   * @return list<string>
   *   The codes, as text, in order.
   */
  private function sorted(array $codes): array {
    $texts = array_map(static fn (mixed $code): string => is_string($code) ? $code : '', $codes);
    sort($texts);
    return array_values(array_unique($texts));
  }

}
