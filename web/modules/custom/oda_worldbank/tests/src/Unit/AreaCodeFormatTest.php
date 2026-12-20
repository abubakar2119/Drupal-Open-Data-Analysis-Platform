<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\oda_worldbank\Support\LookupTrait;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_worldbank\Lookup\AreaMetadata;
use Drupal\oda_worldbank\Lookup\AreaReference;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the two code formats of an area, against real API responses.
 *
 * The World Bank names one area in three places, and not with the same code:
 *
 * | Where | Example for "High income" | Example for Brazil |
 * |-------|---------------------------|--------------------|
 * | A request path | HIC or XD, both accepted | BRA or BR, both accepted |
 * | The areas list: id / iso2Code | HIC / XD | BRA / BR |
 * | An observation: countryiso3code / country.id | "" / XD | BRA / BR |
 *
 * So the code a caller asks with does not decide the code the answer uses, and
 * the five income groups are the areas whose observations carry no 3-letter
 * code at all. The platform stores the 3-letter code, so something has to join
 * the two, and only the areas list can.
 *
 * Every expectation here was captured from the live API on 2026-12-18 and saved
 * in tests/fixtures (see its README). Nothing is hardcoded in the code tested.
 */
#[Group('oda_worldbank')]
class AreaCodeFormatTest extends UnitTestCase {

  use LookupTrait;

  /**
   * The five income groups: 2-letter code, then 3-letter code and name.
   *
   * What the real responses say. The code under test knows none of it.
   */
  private const INCOME_GROUPS = [
    'XD' => ['HIC', 'High income'],
    'XM' => ['LIC', 'Low income'],
    'XN' => ['LMC', 'Lower middle income'],
    'XT' => ['UMC', 'Upper middle income'],
    'XY' => ['INX', 'Not classified'],
  ];

  /**
   * The income groups, one case for each code that may be used to ask for it.
   *
   * @return array<string, array{string, string, string}>
   *   The code to ask with, the 3-letter code and the name.
   */
  public static function requestCodes(): array {
    $cases = [];
    foreach (self::INCOME_GROUPS as $iso2 => [$code, $name]) {
      $cases["$name by $iso2"] = [$iso2, $code, $name];
      $cases["$name by $code"] = [$code, $code, $name];
    }
    return $cases;
  }

  /**
   * Tests that both codes of an income group are accepted in a request.
   *
   * The live API answers for either (both were tried on 2026-12-18 and gave
   * byte-identical answers), and so the address builder must accept both. It
   * checks the form of a code only: which codes exist is for the API to say.
   */
  #[DataProvider('requestCodes')]
  public function testBothCodesAreAcceptedWhenAsking(string $requested, string $code, string $name): void {
    $builder = new UrlBuilder();
    $request = DataRequest::observations(['SP.POP.TOTL'], [$requested], '2022');

    $this->assertSame([], $builder->validate($request), "$name can be asked for as $requested.");
    $this->assertStringContainsString('/country/' . $requested . '/', $builder->build($request));
    $this->assertNotSame('', $code);
  }

  /**
   * Tests that the areas list gives one area for either of its codes.
   */
  #[DataProvider('requestCodes')]
  public function testTheListGivesOneAreaForEitherCode(string $requested, string $code, string $name): void {
    $directory = self::directoryFrom('areas-all.json');

    $resolution = $directory->resolve(AreaReference::fromCode($requested));

    $this->assertNotNull($resolution->area, "The list knows $requested.");
    $this->assertSame($code, $resolution->area->code, 'It is stored under the 3-letter code.');
    $this->assertSame($name, $resolution->area->name);
    $this->assertSame(AreaMetadata::TYPE_AGGREGATE, $resolution->area->type);
  }

  /**
   * Tests that the real list of five income groups holds exactly those five.
   *
   * The fixture is the real answer to a request for all five at once, by their
   * 3-letter codes. The request by the 2-letter codes gave the same bytes.
   */
  public function testTheRealListOfTheFiveHoldsBothCodesOfEach(): void {
    $areas = (new Normalizer())->areaMetadata(self::rawResponse('areas-income-groups-live.json', DataKind::Areas));

    $found = [];
    foreach ($areas as $area) {
      $found[$area->iso2 ?? ''] = [$area->code, $area->name];
      $this->assertSame(AreaMetadata::TYPE_AGGREGATE, $area->type, "$area->code is an aggregate.");
    }
    ksort($found);
    $expected = self::INCOME_GROUPS;
    ksort($expected);
    $this->assertSame($expected, $found);
  }

  /**
   * Tests that asking for both codes of one area describes it once.
   *
   * The live API itself answers a request for "XD;HIC" with one record, so two
   * names of one area are one area, and not two.
   */
  public function testAskingForBothCodesOfOneAreaGivesOneArea(): void {
    $areas = (new Normalizer())->areaMetadata(self::rawResponse('areas-both-codes-of-one-area.json', DataKind::Areas));

    $this->assertCount(1, $areas, 'The API itself returns one record for XD;HIC.');
    $this->assertSame('HIC', $areas[0]->code);
    $this->assertSame('XD', $areas[0]->iso2);
  }

  /**
   * Tests which codes a real observation response uses to name its areas.
   *
   * This is the fact the importer turns on: every row names its area by the
   * 2-letter code, and the 3-letter code is a separate field that is empty for
   * the income groups and only for them.
   */
  public function testObservationsNameAreasByTheTwoLetterCode(): void {
    $decoded = self::fixtureDecoded('observations-all-areas-2022.json');
    $this->assertIsArray($decoded);
    $rows = $decoded[1];
    $this->assertIsArray($rows);

    $without_three_letters = [];
    foreach ($rows as $row) {
      $this->assertIsArray($row);
      $country = $row['country'];
      $this->assertIsArray($country);
      $id = $country['id'];
      $this->assertIsString($id);
      $this->assertSame(2, strlen($id), "The area of a row is named by a 2-letter code, here $id.");
      if (($row['countryiso3code'] ?? '') === '') {
        $without_three_letters[$id] = $country['value'];
      }
    }

    ksort($without_three_letters);
    $expected = [];
    foreach (self::INCOME_GROUPS as $iso2 => [, $name]) {
      $expected[$iso2] = $name;
    }
    ksort($expected);
    $this->assertSame($expected, $without_three_letters, 'Exactly the five income groups have no 3-letter code.');
  }

  /**
   * Tests that the answer names an income group by its 2-letter code.
   *
   * Even when the request asked for it by its 3-letter code: this fixture is
   * the real answer to a request for "HIC".
   */
  public function testAnswerUsesTheTwoLetterCodeWhateverWasAsked(): void {
    $decoded = self::fixtureDecoded('observations-income-group-single.json');
    $this->assertIsArray($decoded);
    $rows = $decoded[1];
    $this->assertIsArray($rows);
    $this->assertCount(1, $rows);
    $row = $rows[0];
    $this->assertIsArray($row);
    $country = $row['country'];
    $this->assertIsArray($country);

    $this->assertSame('XD', $country['id'], 'The request said HIC and the answer says XD.');
    $this->assertSame('', $row['countryiso3code']);
    $this->assertSame('High income', $country['value']);
  }

  /**
   * Tests that the areas list turns every real row into a storable code.
   *
   * The whole round trip of the mapping, on the real data of all areas: every
   * one of the 266 rows is given the 3-letter code the platform stores, and
   * none is left out.
   */
  public function testEveryRealRowIsGivenTheStoredCode(): void {
    $directory = self::directoryFrom('areas-all.json');
    $response = self::rawResponse('observations-all-areas-2022.json', DataKind::Observations);

    $result = (new Normalizer())->normalize($response, $directory);

    $decoded = self::fixtureDecoded('observations-all-areas-2022.json');
    $this->assertIsArray($decoded);
    $this->assertIsArray($decoded[1]);
    $this->assertCount(count($decoded[1]), $result->observations, 'No row is left out.');
    foreach ($result->observations as $observation) {
      $code = $observation['area'];
      $this->assertNotNull($directory->get($code), "$code is a code of the list.");
    }

    $codes = array_column($result->observations, 'area');
    foreach (self::INCOME_GROUPS as [$code]) {
      $this->assertContains($code, $codes, "The row of $code is there, under its 3-letter code.");
    }
  }

  /**
   * Tests that without the list the same real rows cannot be placed.
   *
   * This is what the plain normalize() of the plugin does, and why the importer
   * has to carry the description. The rows that are kept are the ones whose
   * 3-letter code the response itself gives.
   */
  public function testWithoutTheListTheIncomeGroupRowsAreLeftOut(): void {
    $response = self::rawResponse('observations-all-areas-2022.json', DataKind::Observations);

    $result = (new Normalizer())->normalize($response);

    $decoded = self::fixtureDecoded('observations-all-areas-2022.json');
    $this->assertIsArray($decoded);
    $this->assertIsArray($decoded[1]);
    $this->assertCount(count($decoded[1]) - count(self::INCOME_GROUPS), $result->observations);
    $this->assertNotEmpty($result->warnings, 'The rows that were left out are counted.');
    $codes = array_column($result->observations, 'area');
    foreach (self::INCOME_GROUPS as [$code]) {
      $this->assertNotContains($code, $codes);
    }
  }

  /**
   * Tests a real answer that holds a country and an income group together.
   */
  public function testCountryAndIncomeGroupInOneAnswer(): void {
    $directory = self::directoryFrom('areas-all.json');
    $response = self::rawResponse('observations-country-and-income-group.json', DataKind::Observations);

    $result = (new Normalizer())->normalize($response, $directory);

    $this->assertSame(['BRA', 'HIC'], array_column($result->observations, 'area'));
    $this->assertSame(['2022', '2022'], array_column($result->observations, 'period'));
  }

  /**
   * Tests that the real five-group answer keeps the one that has no value.
   */
  public function testTheRealFiveGroupAnswerKeepsTheMissingValue(): void {
    $directory = self::directoryFrom('areas-all.json');
    $response = self::rawResponse('observations-income-groups-live.json', DataKind::Observations);

    $result = (new Normalizer())->normalize($response, $directory);

    $this->assertCount(5, $result->observations);
    $values = [];
    foreach ($result->observations as $observation) {
      $values[$observation['area']] = $observation['value'];
    }
    ksort($values);
    $this->assertSame(['HIC', 'INX', 'LIC', 'LMC', 'UMC'], array_keys($values));
    $this->assertNull($values['INX'], '"Not classified" has no value, and null is not turned into 0.');
    foreach (['HIC', 'LIC', 'LMC', 'UMC'] as $code) {
      // The number is passed on as the API sent it, which is a JSON integer.
      $this->assertIsNumeric($values[$code]);
      $this->assertGreaterThan(0, $values[$code]);
    }
  }

}
