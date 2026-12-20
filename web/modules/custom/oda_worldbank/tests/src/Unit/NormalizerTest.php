<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\oda_worldbank\Support\FixedTime;
use Drupal\Tests\oda_worldbank\Support\FixtureTrait;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_core\Model\ValidationResult;
use Drupal\oda_worldbank\Lookup\AreaDirectory;
use Drupal\oda_worldbank\Lookup\AreaMetadata;
use Drupal\oda_worldbank\Lookup\LookupDiagnostics;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that responses become the platform's shape without losing or inventing.
 */
#[Group('oda_worldbank')]
class NormalizerTest extends UnitTestCase {

  use FixtureTrait;

  /**
   * The normalizer under test.
   */
  private Normalizer $normalizer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->normalizer = new Normalizer();
  }

  /**
   * Tests the exact rows made from a normal response.
   */
  public function testNormalizesCountryResponse(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-single-country.json', DataKind::Observations));

    $this->assertSame(DataKind::Observations, $result->kind);
    $this->assertSame([], $result->areas);
    $this->assertSame([], $result->indicators);
    $this->assertSame([
      [
        'indicator' => 'SP.POP.TOTL',
        'area' => 'BRA',
        'period' => '2025',
        'value' => 212812405,
        'obs_status' => '',
        'fetched' => FixedTime::NOW,
      ],
      [
        'indicator' => 'SP.POP.TOTL',
        'area' => 'BRA',
        'period' => '2024',
        'value' => 211998573,
        'obs_status' => '',
        'fetched' => FixedTime::NOW,
      ],
      [
        'indicator' => 'SP.POP.TOTL',
        'area' => 'BRA',
        'period' => '2023',
        'value' => 211140729,
        'obs_status' => '',
        'fetched' => FixedTime::NOW,
      ],
    ], $result->observations);
    $this->assertSame([], $result->warnings);
    $this->assertSame(3, $result->count());
  }

  /**
   * Tests several areas in one response.
   */
  public function testNormalizesSeveralCountries(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-multi-country.json', DataKind::Observations));

    $this->assertCount(8, $result->observations);
    $this->assertSame(['BRA', 'IND'], array_values(array_unique(array_column($result->observations, 'area'))));
    $this->assertSame(['NY.GDP.MKTP.CD'], array_values(array_unique(array_column($result->observations, 'indicator'))));
  }

  /**
   * Tests that two indicators in one response stay apart.
   */
  public function testNormalizesSeveralIndicators(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-multi-indicator.json', DataKind::Observations));

    $this->assertCount(4, $result->observations);
    $pairs = array_map(static fn (array $row): string => $row['indicator'] . '/' . $row['area'], $result->observations);
    $this->assertSame(['SP.POP.TOTL/BRA', 'SP.POP.TOTL/IND', 'NY.GDP.MKTP.CD/BRA', 'NY.GDP.MKTP.CD/IND'], $pairs);
    $this->assertNull($result->provenance->sourceId, 'The API sends a null source id for several indicators, and none is invented.');
  }

  /**
   * Tests that every value is passed on exactly as the API sent it.
   *
   * The comparison is strict: a whole number must stay an integer, and a
   * number with decimals must stay the very same float. There is no rounding,
   * scaling or conversion anywhere.
   */
  #[DataProvider('observationFixtures')]
  public function testValuesAreExactlyWhatTheApiSent(string $fixture): void {
    $decoded = self::fixtureDecoded($fixture);
    $result = $this->normalizer->normalize(self::rawResponseFrom($decoded, DataKind::Observations));

    $expected = [];
    foreach ($decoded[1] ?? [] as $record) {
      if ($record['countryiso3code'] !== '') {
        $expected[] = $record['value'];
      }
    }
    $this->assertSame($expected, array_column($result->observations, 'value'));
  }

  /**
   * Provides every observation fixture.
   *
   * @return array<string, array{0: string}>
   *   The fixture names.
   */
  public static function observationFixtures(): array {
    $names = [
      'observations-single-country.json',
      'observations-multi-country.json',
      'observations-aggregate.json',
      'observations-multi-indicator.json',
      'observations-null-value.json',
      'observations-forecast.json',
      'observations-income-groups.json',
      'observations-page-1-of-3.json',
      'observations-page-3-of-3.json',
      'observations-empty.json',
    ];
    return array_combine($names, array_map(static fn (string $name): array => [$name], $names));
  }

  /**
   * Tests that a number with decimals keeps its exact value.
   */
  public function testKeepsDecimalsExactly(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-multi-country.json', DataKind::Observations));

    $values = array_column($result->observations, 'value');
    $this->assertSame(1951923942083.32, $values[0]);
    $this->assertSame(1670647398904.9, $values[1]);
  }

  /**
   * Tests that "no data" stays null and is never turned into zero.
   */
  public function testNullStaysNull(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-null-value.json', DataKind::Observations));

    $values = array_column($result->observations, 'value');
    $this->assertNull($values[1]);
    $this->assertNotSame(0, $values[1]);
    $this->assertNotSame(0.0, $values[1]);
    $this->assertSame(212812405, $values[0], 'The values around it are untouched.');
    $this->assertSame('2024', $result->observations[1]['period'], 'The null belongs to the right period.');
  }

  /**
   * Tests that zero, which is real data, is kept as zero.
   */
  public function testZeroStaysZero(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $decoded[1][0]['value'] = 0;
    $decoded[1][1]['value'] = 0.0;

    $result = $this->normalizer->normalize(self::rawResponseFrom($decoded, DataKind::Observations));

    $this->assertSame(0, $result->observations[0]['value']);
    $this->assertSame(0.0, $result->observations[1]['value']);
  }

  /**
   * Tests that the forecast flag is passed on.
   */
  public function testKeepsTheForecastStatus(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-forecast.json', DataKind::Observations));

    $this->assertSame(['F', '', ''], array_column($result->observations, 'obs_status'));
  }

  /**
   * Tests that a status is cleaned of spaces and that none means empty.
   */
  public function testStatusIsTrimmedAndMissingMeansEmpty(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $decoded[1][0]['obs_status'] = ' F ';
    unset($decoded[1][1]['obs_status']);
    $decoded[1][2]['obs_status'] = NULL;

    $result = $this->normalizer->normalize(self::rawResponseFrom($decoded, DataKind::Observations));

    $this->assertSame(['F', '', ''], array_column($result->observations, 'obs_status'));
  }

  /**
   * Tests that periods stay text, in every frequency.
   */
  public function testPeriodsStayText(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $decoded[1][0]['date'] = '2022Q3';
    $decoded[1][1]['date'] = '2022M01';

    $result = $this->normalizer->normalize(self::rawResponseFrom($decoded, DataKind::Observations));

    $this->assertSame(['2022Q3', '2022M01', '2023'], array_column($result->observations, 'period'));
  }

  /**
   * Tests that areas without a 3-letter code are left out, and reported.
   *
   * The income groups have only a 2-letter code. That is a different code
   * space from the Area codes of oda_core, so it must not be used instead.
   */
  public function testLeavesOutAreasWithoutA3LetterCodeAndSaysSo(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-income-groups.json', DataKind::Observations));

    $this->assertSame(['BRA', 'WLD'], array_column($result->observations, 'area'));
    $this->assertCount(1, $result->warnings);
    $warning = $result->warnings[0];
    $this->assertStringContainsString('3 observations were left out', $warning);
    $this->assertStringContainsString('XD (High income) x1', $warning);
    $this->assertStringContainsString('XY (Not classified) x1', $warning);
    $this->assertStringContainsString('XT (Upper middle income) x1', $warning);
    // The 2-letter codes must not show up as areas.
    $this->assertNotContains('XD', array_column($result->observations, 'area'));
  }

  /**
   * Tests that left-out observations are counted per area.
   */
  public function testCountsLeftOutObservationsPerArea(): void {
    $decoded = self::fixtureDecoded('observations-income-groups.json');
    $extra = $decoded[1][1];
    $decoded[1][] = array_merge($extra, ['date' => '2023']);
    $decoded[1][] = array_merge($extra, ['date' => '2022']);
    $decoded[0]['total'] = count($decoded[1]);

    $result = $this->normalizer->normalize(self::rawResponseFrom($decoded, DataKind::Observations));

    $this->assertStringContainsString('XD (High income) x3', $result->warnings[0]);
  }

  /**
   * Tests that an aggregate keeps its code and its observations.
   */
  public function testKeepsAggregateObservations(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-aggregate.json', DataKind::Observations));

    $this->assertSame(['WLD', 'WLD'], array_column($result->observations, 'area'));
    $this->assertSame([8216360214, 8142081411], array_column($result->observations, 'value'));
  }

  /**
   * Tests that an empty result gives an empty list and no error.
   */
  public function testEmptyResult(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-empty.json', DataKind::Observations));

    $this->assertSame([], $result->observations);
    $this->assertSame(0, $result->count());
    $this->assertSame(0, $result->pagination->total);
    $this->assertFalse($result->pagination->hasNextPage());
  }

  /**
   * Tests that paging information is passed on as whole numbers.
   */
  public function testPaging(): void {
    $first = $this->normalizer->normalize(self::rawResponse('observations-page-1-of-3.json', DataKind::Observations))->pagination;
    $last = $this->normalizer->normalize(self::rawResponse('observations-page-3-of-3.json', DataKind::Observations))->pagination;

    $this->assertSame([1, 3, 2, 5], [$first->page, $first->pages, $first->perPage, $first->total]);
    $this->assertTrue($first->hasNextPage());
    $this->assertSame([3, 3, 2, 5], [$last->page, $last->pages, $last->perPage, $last->total]);
    $this->assertFalse($last->hasNextPage());
  }

  /**
   * Tests that paging numbers the API sends as text become integers.
   */
  public function testPagingSentAsTextBecomesNumbers(): void {
    $result = $this->normalizer->normalize(self::rawResponse('areas-sample.json', DataKind::Areas));

    $this->assertSame([1, 99, 3, 296], [
      $result->pagination->page,
      $result->pagination->pages,
      $result->pagination->perPage,
      $result->pagination->total,
    ]);
    $this->assertTrue($result->pagination->hasNextPage());
  }

  /**
   * Tests that provenance records where, when and under what terms.
   */
  public function testProvenance(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-single-country.json', DataKind::Observations, 1799999999));
    $provenance = $result->provenance;

    $this->assertSame('worldbank', $provenance->provider);
    $this->assertSame('The World Bank', $provenance->attribution);
    $this->assertStringContainsString('CC BY 4.0', (string) $provenance->license);
    $this->assertSame('2', $provenance->sourceId);
    $this->assertSame('2026-12-16', $provenance->sourceLastUpdated);
    $this->assertSame('fixture://test', $provenance->url);
    $this->assertSame(1799999999, $provenance->fetchedAt);
    foreach ($result->observations as $row) {
      $this->assertSame(1799999999, $row['fetched']);
    }
  }

  /**
   * Tests that area records become areas with the right type.
   */
  public function testNormalizesAreasAndTellsCountriesFromAggregates(): void {
    $result = $this->normalizer->normalize(self::rawResponse('areas-sample.json', DataKind::Areas));

    $this->assertSame([], $result->observations);
    $this->assertSame([
      ['code' => 'ABW', 'name' => 'Aruba', 'type' => 'country'],
      ['code' => 'AFE', 'name' => 'Africa Eastern and Southern', 'type' => 'aggregate'],
      ['code' => 'AFG', 'name' => 'Afghanistan', 'type' => 'country'],
    ], $result->areas);
    $this->assertSame([], $result->warnings);
  }

  /**
   * Tests that a missing region leaves the type empty and does not guess.
   */
  public function testDoesNotGuessTheTypeOfAnAreaWithoutRegion(): void {
    $result = $this->normalizer->normalize(self::rawResponse('areas-incomplete.json', DataKind::Areas));

    $this->assertSame([NULL, NULL, 'country'], array_column($result->areas, 'type'));
    $this->assertSame(['Aruba', 'Africa Eastern and Southern', 'Afghanistan'], array_column($result->areas, 'name'), 'The areas are still returned.');
    $this->assertCount(2, $result->warnings, 'The incomplete records are reported, not hidden.');
  }

  /**
   * Tests that spaces around names are removed and nothing else is changed.
   */
  public function testTrimsNamesOnly(): void {
    $decoded = self::fixtureDecoded('areas-sample.json');
    $decoded[1][0]['name'] = "  Aruba \n";
    $decoded[1][1]['name'] = 'Côte d’Ivoire & <Co>';

    $result = $this->normalizer->normalize(self::rawResponseFrom($decoded, DataKind::Areas));

    $this->assertSame('Aruba', $result->areas[0]['name']);
    $this->assertSame('Côte d’Ivoire & <Co>', $result->areas[1]['name']);
  }

  /**
   * Tests the fields of an indicator.
   */
  public function testNormalizesAnIndicator(): void {
    $result = $this->normalizer->normalize(self::rawResponse('indicator-population.json', DataKind::Indicators));

    $this->assertCount(1, $result->indicators);
    $indicator = $result->indicators[0];
    $this->assertSame('worldbank', $indicator['provider']);
    $this->assertSame('SP.POP.TOTL', $indicator['code']);
    $this->assertSame('Population, total', $indicator['name']);
    $this->assertSame('World Development Indicators', $indicator['source']);
    $this->assertStringStartsWith('Total population is based on the de facto definition', (string) $indicator['description']);
    $this->assertSame([], $result->observations);
  }

  /**
   * Tests that a missing description and source stay empty, not invented.
   */
  public function testMissingIndicatorDetailsStayEmpty(): void {
    $result = $this->normalizer->normalize(self::rawResponse('indicator-incomplete.json', DataKind::Indicators));

    $indicator = $result->indicators[0];
    $this->assertSame('SP.POP.TOTL', $indicator['code']);
    $this->assertSame('Population, total', $indicator['name']);
    $this->assertNull($indicator['description']);
    $this->assertNull($indicator['source']);
    $this->assertCount(2, $result->warnings);
  }

  /**
   * Tests that every row has exactly the fields of the matching entity.
   */
  public function testRowsHaveExactlyTheAgreedFields(): void {
    $observations = $this->normalizer->normalize(self::rawResponse('observations-single-country.json', DataKind::Observations))->observations;
    $areas = $this->normalizer->normalize(self::rawResponse('areas-sample.json', DataKind::Areas))->areas;
    $indicators = $this->normalizer->normalize(self::rawResponse('indicator-population.json', DataKind::Indicators))->indicators;

    $this->assertSame(['indicator', 'area', 'period', 'value', 'obs_status', 'fetched'], array_keys($observations[0]));
    $this->assertSame(['code', 'name', 'type'], array_keys($areas[0]));
    $this->assertSame(['provider', 'code', 'name', 'description', 'source'], array_keys($indicators[0]));
  }

  /**
   * Tests that warnings found during validation are passed on.
   */
  public function testPassesValidationWarningsOn(): void {
    $result = $this->normalizer->normalize(self::rawResponse('indicator-incomplete.json', DataKind::Indicators));

    $this->assertStringContainsString('has no source information', $result->warnings[0]);
    $this->assertStringContainsString('has no description', $result->warnings[1]);
  }

  /**
   * Tests that warnings that were not kept are still counted.
   */
  public function testSaysHowManyWarningsWereNotListed(): void {
    $validation = new ValidationResult();
    for ($i = 0; $i < 80; $i++) {
      $validation->addWarning("[1][$i]", 'something missing');
    }
    $base = self::rawResponse('observations-single-country.json', DataKind::Observations);
    $response = new RawResponse($base->kind, $base->url, $base->statusCode, $base->payload, $base->fetchedAt, 0.0, $validation);

    $result = $this->normalizer->normalize($response);

    $this->assertCount(ValidationResult::MAX_KEPT + 1, $result->warnings);
    $this->assertSame('30 more warnings were found but are not listed.', $result->warnings[array_key_last($result->warnings)]);
  }

  /**
   * Tests that normalizing twice gives the same answer and changes nothing.
   */
  public function testNormalizingIsRepeatableAndLeavesTheInputAlone(): void {
    $response = self::rawResponse('observations-multi-country.json', DataKind::Observations);
    $before = serialize($response);

    $first = $this->normalizer->normalize($response);
    $second = $this->normalizer->normalize($response);

    $this->assertEquals($first, $second);
    $this->assertSame($before, serialize($response));
  }

  /**
   * Tests that something that did not pass validation is not normalized.
   */
  public function testRefusesResponseThatWasNotValidated(): void {
    $response = new RawResponse(DataKind::Observations, 'x', 200, 'not a response', 1, 0.0, new ValidationResult());

    $this->expectException(\LogicException::class);
    $this->normalizer->normalize($response);
  }

  /**
   * Tests that a value the validator would have refused is not made to fit.
   *
   * The response is built by hand, with a validation result that has no
   * errors, as if the validator and the normalizer disagreed. The normalizer
   * must stop, not turn "5" into 5 or true into 1.
   *
   * @param string $where
   *   Either "header" or "record".
   * @param string $field
   *   The member to damage.
   * @param mixed $bad
   *   The value to put there.
   */
  #[DataProvider('valuesTheValidatorWouldReject')]
  public function testRefusesValuesTheValidatorWouldReject(string $where, string $field, mixed $bad): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    if ($where === 'header') {
      $decoded[0][$field] = $bad;
    }
    else {
      $decoded[1][0][$field] = $bad;
    }
    $response = new RawResponse(DataKind::Observations, 'x', 200, $decoded, 1, 0.0, new ValidationResult());

    $this->expectException(\LogicException::class);
    $this->normalizer->normalize($response);
  }

  /**
   * Provides values of the wrong kind.
   *
   * @return array<string, array{0: string, 1: string, 2: mixed}>
   *   Where to put the value, the member, and the value.
   */
  public static function valuesTheValidatorWouldReject(): array {
    return [
      'a number as text' => ['record', 'value', '5'],
      'true as a value' => ['record', 'value', TRUE],
      'a list as a value' => ['record', 'value', [5]],
      'a decimal period' => ['record', 'date', 2.5],
      'a list as a period' => ['record', 'date', ['2020']],
      'a list as an area code' => ['record', 'countryiso3code', ['BRA']],
      'text as the page' => ['header', 'page', 'x'],
      'a negative page count' => ['header', 'pages', '-1'],
      'a decimal total' => ['header', 'total', 1.5],
    ];
  }

  /**
   * Returns an areas directory built from a saved areas response.
   */
  private static function directory(string $fixture): AreaDirectory {
    $areas = (new Normalizer())->areaMetadata(self::rawResponse($fixture, DataKind::Areas));
    return new AreaDirectory($areas, new LookupDiagnostics(NULL, 0, count($areas), count($areas), [], []));
  }

  /**
   * Tests that the metadata of areas keeps what the rows leave out.
   */
  public function testAreaMetadataKeepsTheCodesRegionAndIncomeLevel(): void {
    $areas = $this->normalizer->areaMetadata(self::rawResponse('areas-sample.json', DataKind::Areas));

    $this->assertSame(['ABW', 'AFE', 'AFG'], array_map(static fn (AreaMetadata $a): string => $a->code, $areas));
    $this->assertSame(['AW', 'ZH', 'AF'], array_map(static fn (AreaMetadata $a): ?string => $a->iso2, $areas));
    $this->assertSame('LCN', $areas[0]->region?->id);
    $this->assertSame('HIC', $areas[0]->incomeLevel?->id);
    $this->assertSame('XM', $areas[2]->incomeLevel?->iso2);
    $this->assertSame('Low income', $areas[2]->incomeLevel->name);
  }

  /**
   * Tests that the rows and the metadata of areas say the same.
   *
   * There is one place that decides the code, the name and the type of an area,
   * so the rows of the generic contract cannot drift from the richer metadata.
   */
  public function testAreaRowsAndAreaMetadataAgree(): void {
    $response = self::rawResponse('areas-all.json', DataKind::Areas);

    $rows = $this->normalizer->normalize($response)->areas;
    $metadata = $this->normalizer->areaMetadata($response);

    $this->assertSame(
      $rows,
      array_map(static fn (AreaMetadata $a): array => ['code' => $a->code, 'name' => $a->name, 'type' => $a->type], $metadata),
    );
  }

  /**
   * Tests that the metadata of indicators keeps the source ID and attribution.
   */
  public function testIndicatorMetadataKeepsTheSourceIdAndAttribution(): void {
    $response = self::rawResponse('indicator-population.json', DataKind::Indicators);

    $metadata = $this->normalizer->indicatorMetadata($response);

    $this->assertCount(1, $metadata);
    $this->assertSame('2', $metadata[0]->sourceId);
    $this->assertSame('World Development Indicators', $metadata[0]->sourceName);
    $this->assertNotNull($metadata[0]->sourceOrganization);
    // The row of the generic contract is the same indicator.
    $row = $this->normalizer->normalize($response)->indicators[0];
    $this->assertSame([
      'provider' => 'worldbank',
      'code' => 'SP.POP.TOTL',
      'name' => $metadata[0]->name,
      'description' => $metadata[0]->description,
      'source' => 'World Development Indicators',
    ], $row);
  }

  /**
   * Tests that metadata is only read from a response of the right kind.
   */
  public function testMetadataRefusesResponseOfAnotherKind(): void {
    $areas = self::rawResponse('areas-sample.json', DataKind::Areas);
    $indicators = self::rawResponse('indicator-population.json', DataKind::Indicators);

    try {
      $this->normalizer->areaMetadata($indicators);
      $this->fail('Indicators were read as areas.');
    }
    catch (\LogicException $e) {
      $this->assertStringContainsString('Areas', $e->getMessage());
    }
    $this->expectException(\LogicException::class);
    $this->normalizer->indicatorMetadata($areas);
  }

  /**
   * Tests that income groups are kept when the areas list names them.
   *
   * This is the case that used to lose observations: a data response gives
   * these areas a 2-letter code and no 3-letter code.
   */
  public function testKeepsTheObservationsOfIncomeGroupsWhenTheListNamesThem(): void {
    $result = $this->normalizer->normalize(self::rawResponse('observations-income-groups.json', DataKind::Observations), self::directory('areas-all.json'));

    $this->assertSame(['BRA', 'HIC', 'INX', 'UMC', 'WLD'], array_column($result->observations, 'area'), 'All five observations are kept, in order.');
    $this->assertSame([210306415, 1398750706, NULL, 3050399474, 7989371865], array_column($result->observations, 'value'), 'The values are exactly the ones sent, and the null stays null.');
    $this->assertSame([], $result->warnings, 'Nothing was left out, and nothing is odd.');
    $this->assertSame(['indicator', 'area', 'period', 'value', 'obs_status', 'fetched'], array_keys($result->observations[1]));
  }

  /**
   * Tests that the income groups the list does not name are left out and told.
   */
  public function testLeavesOutIncomeGroupsTheListDoesNotName(): void {
    // This list has Aruba, Africa and Afghanistan only.
    $result = $this->normalizer->normalize(self::rawResponse('observations-income-groups.json', DataKind::Observations), self::directory('areas-sample.json'));

    $this->assertSame(['BRA', 'WLD'], array_column($result->observations, 'area'));
    $this->assertCount(1, $result->warnings);
    $this->assertStringContainsString('3 observations were left out', $result->warnings[0]);
    $this->assertStringContainsString('the areas list does not name it', $result->warnings[0]);
    $this->assertStringContainsString('XD (High income) x1: The areas list has no area with the 2-letter code XD.', $result->warnings[0]);
  }

  /**
   * Tests that what is odd about a found income group is passed on, once.
   */
  public function testTellsWhatWasOddAboutFoundArea(): void {
    $decoded = self::fixtureDecoded('observations-income-groups.json');
    $decoded[1][1]['country']['value'] = 'Wealthy';
    $decoded[1][] = array_merge($decoded[1][1], ['date' => '2021']);
    $decoded[0]['total'] = count($decoded[1]);

    $result = $this->normalizer->normalize(self::rawResponseFrom($decoded, DataKind::Observations), self::directory('areas-all.json'));

    $this->assertSame(['BRA', 'HIC', 'INX', 'UMC', 'WLD', 'HIC'], array_column($result->observations, 'area'));
    $this->assertSame(['The data calls the area HIC "Wealthy", but the areas list calls it "High income".'], $result->warnings, 'Said once, though two observations are about it.');
  }

  /**
   * Tests that a list changes nothing for data that has 3-letter codes.
   */
  public function testAreasListChangesNothingWhenEveryAreaHasCode(): void {
    foreach (['observations-single-country.json', 'observations-multi-country.json', 'observations-aggregate.json'] as $fixture) {
      $response = self::rawResponse($fixture, DataKind::Observations);

      $this->assertEquals($this->normalizer->normalize($response), $this->normalizer->normalize($response, self::directory('areas-all.json')), $fixture);
    }
  }

  /**
   * Tests that an areas list is ignored for areas and indicators responses.
   */
  public function testAnAreasListIsIgnoredForOtherKinds(): void {
    $response = self::rawResponse('areas-sample.json', DataKind::Areas);

    $this->assertEquals($this->normalizer->normalize($response), $this->normalizer->normalize($response, self::directory('areas-all.json')));
  }

}
