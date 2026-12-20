<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\oda_worldbank\Support\LookupTrait;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_worldbank\Lookup\AreaDirectory;
use Drupal\oda_worldbank\Lookup\AreaMetadata;
use Drupal\oda_worldbank\Lookup\AreaReference;
use Drupal\oda_worldbank\Lookup\Classification;
use Drupal\oda_worldbank\Lookup\LookupDiagnostics;
use Drupal\oda_worldbank\Lookup\ResolutionFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the areas list: what it keeps, what it refuses and how it matches.
 *
 * The facts about the income groups come from a real response of the World Bank
 * (areas-all.json) and from the real list of income levels (incomelevels.json).
 * Nothing here is hardcoded in the code under test.
 */
#[Group('oda_worldbank')]
class AreaDirectoryTest extends UnitTestCase {

  use LookupTrait;

  /**
   * The five income groups by 2-letter code, as the real areas list has them.
   *
   * These are what the real response says. They are expectations of the test,
   * and the code under test knows none of them.
   */
  private const INCOME_GROUPS = [
    'XD' => ['HIC', 'High income'],
    'XM' => ['LIC', 'Low income'],
    'XN' => ['LMC', 'Lower middle income'],
    'XT' => ['UMC', 'Upper middle income'],
    'XY' => ['INX', 'Not classified'],
  ];

  /**
   * Tests the metadata of a normal country.
   */
  public function testKeepsTheMetadataOfOneCountry(): void {
    $aruba = self::directoryFrom('areas-sample.json')->get('ABW');

    $this->assertNotNull($aruba);
    $this->assertSame('ABW', $aruba->code);
    $this->assertSame('AW', $aruba->iso2);
    $this->assertSame('ABW', $aruba->threeLetterCode());
    $this->assertSame('Aruba', $aruba->name);
    $this->assertSame(AreaMetadata::TYPE_COUNTRY, $aruba->type);
    $this->assertEquals(new Classification('LCN', 'ZJ', 'Latin America & Caribbean'), $aruba->region, 'The trailing space the API sends is removed.');
    $this->assertEquals(new Classification('HIC', 'XD', 'High income'), $aruba->incomeLevel);
  }

  /**
   * Tests the metadata of an aggregate.
   */
  public function testKeepsTheMetadataOfAnAggregate(): void {
    $africa = self::directoryFrom('areas-sample.json')->get('AFE');

    $this->assertNotNull($africa);
    $this->assertSame(AreaMetadata::TYPE_AGGREGATE, $africa->type);
    $this->assertSame('ZH', $africa->iso2);
    $this->assertEquals(new Classification('NA', 'NA', 'Aggregates'), $africa->region, 'The API\'s own "NA" is kept as it was sent.');
    $this->assertEquals(new Classification('NA', 'NA', 'Aggregates'), $africa->incomeLevel);
  }

  /**
   * Tests that the areas keep the order of the response.
   */
  public function testKeepsTheOrderOfTheResponse(): void {
    $directory = self::directoryFrom('areas-sample.json');

    $this->assertSame(['ABW', 'AFE', 'AFG'], array_map(static fn (AreaMetadata $a): string => $a->code, $directory->all()));
    $this->assertFalse($directory->hasConflicts());
    $this->assertSame([], $directory->warnings);
  }

  /**
   * Tests that the five income groups are aggregates with a 3-letter code.
   *
   * @param string $iso2
   *   The 2-letter code a data response gives.
   * @param string $code
   *   The code the areas list gives the area.
   * @param string $name
   *   The name.
   */
  #[DataProvider('incomeGroups')]
  public function testFindsTheIncomeGroupsByTheir2LetterCode(string $iso2, string $code, string $name): void {
    $directory = self::directoryFrom('areas-all.json');

    $area = $directory->getByIso2($iso2);

    $this->assertNotNull($area, "The areas list has an area with the 2-letter code $iso2.");
    $this->assertSame($code, $area->code);
    $this->assertSame($name, $area->name);
    $this->assertSame(AreaMetadata::TYPE_AGGREGATE, $area->type, 'An income group is a group of countries, never a country.');
    $this->assertSame($iso2, $area->iso2);
    $this->assertSame($area, $directory->get($code));
  }

  /**
   * Tests that an observation with an empty 3-letter code finds the group.
   *
   * @param string $iso2
   *   The 2-letter code a data response gives.
   * @param string $code
   *   The code the areas list gives the area.
   * @param string $name
   *   The name.
   */
  #[DataProvider('incomeGroups')]
  public function testResolvesAnIncomeGroupFromWhatTheDataGives(string $iso2, string $code, string $name): void {
    $directory = self::directoryFrom('areas-all.json');

    $resolution = $directory->resolve(new AreaReference('', $iso2, $name));

    $this->assertTrue($resolution->isResolved(), $resolution->message);
    $area = $resolution->area;
    $this->assertNotNull($area);
    $this->assertSame($code, $area->code);
    $this->assertSame(AreaMetadata::TYPE_AGGREGATE, $area->type);
    $this->assertTrue($resolution->viaIso2);
    $this->assertSame([], $resolution->warnings, 'The name in the data and the name in the list agree.');
    $this->assertNull($resolution->failure);
  }

  /**
   * Provides the income groups.
   *
   * @return array<string, array{0: string, 1: string, 2: string}>
   *   The 2-letter code, the code of the areas list, and the name.
   */
  public static function incomeGroups(): array {
    $cases = [];
    foreach (self::INCOME_GROUPS as $iso2 => [$code, $name]) {
      $cases["$iso2 is $code"] = [$iso2, $code, $name];
    }
    return $cases;
  }

  /**
   * Tests that the income groups also resolve from a real data response.
   */
  public function testResolvesTheIncomeGroupsOfRealDataResponse(): void {
    $directory = self::directoryFrom('areas-all.json');
    $references = AreaReference::distinctIn(self::rawResponse('observations-income-groups.json', DataKind::Observations));

    $codes = [];
    foreach ($references as $reference) {
      $resolution = $directory->resolve($reference);
      $this->assertTrue($resolution->isResolved(), $resolution->message);
      $codes[$reference->iso2] = $resolution->area?->code;
    }

    $this->assertSame(['BR' => 'BRA', 'XD' => 'HIC', 'XY' => 'INX', 'XT' => 'UMC', '1W' => 'WLD'], $codes);
  }

  /**
   * Tests that the real list agrees with itself about the income groups.
   *
   * Every country names its income level with an ID and a 2-letter code. Each
   * pair must be an aggregate of the same list with the same ID and code. This
   * is what makes the list authoritative: two parts of it say the same thing.
   */
  public function testCountriesAndIncomeGroupAggregatesAgree(): void {
    $directory = self::directoryFrom('areas-all.json');

    $levels = [];
    foreach ($directory->all() as $area) {
      if ($area->type === AreaMetadata::TYPE_COUNTRY && $area->incomeLevel !== NULL) {
        $levels[$area->incomeLevel->id . '|' . $area->incomeLevel->iso2] = $area->incomeLevel;
      }
    }

    $this->assertNotEmpty($levels, 'The countries name their income levels.');
    foreach ($levels as $level) {
      $group = $directory->get($level->id);
      $this->assertNotNull($group, "The income level {$level->id} is an area of the list.");
      $this->assertSame($level->iso2, $group->iso2);
      $this->assertSame($level->name, $group->name);
      $this->assertSame(AreaMetadata::TYPE_AGGREGATE, $group->type);
    }
  }

  /**
   * Tests the real list of income levels against the areas list.
   *
   * It is a second, separate answer of the API to the same question.
   */
  public function testTheIncomeLevelsListAgreesWithTheAreasList(): void {
    $directory = self::directoryFrom('areas-all.json');
    $levels = self::fixtureDecoded('incomelevels.json')[1];

    $this->assertIsArray($levels);
    foreach (self::INCOME_GROUPS as $iso2 => [$code]) {
      $listed = array_values(array_filter($levels, static fn (array $level): bool => $level['iso2code'] === $iso2));
      $this->assertCount(1, $listed, "The income levels list names $iso2 once.");
      $this->assertSame($code, $listed[0]['id']);
    }
    foreach ($levels as $level) {
      $area = $directory->getByIso2($level['iso2code']);
      $this->assertNotNull($area, 'Income level ' . $level['id'] . ' is in the areas list.');
      $this->assertSame($level['id'], $area->code);
      $this->assertSame($level['value'], $area->name);
    }
  }

  /**
   * Tests facts about the whole real list.
   */
  public function testTheRealListIsUsableAsIs(): void {
    $directory = self::directoryFrom('areas-all.json');
    $announced = self::fixtureDecoded('areas-all.json')[0]['total'];

    $this->assertCount($announced, $directory->all(), 'Every announced area is kept.');
    $this->assertFalse($directory->hasConflicts());
    $this->assertSame([], $directory->conflictingCodes());
    $this->assertSame([], $directory->sharedIso2Codes());
    $this->assertSame([], $directory->warnings, 'The real list has nothing odd in it.');
    $aggregates = $countries = 0;
    foreach ($directory->all() as $area) {
      $this->assertNotNull($area->iso2, $area->code . ' has a 2-letter code.');
      $this->assertNotNull($area->threeLetterCode(), $area->code . ' has a 3-letter code.');
      $this->assertContains($area->type, [AreaMetadata::TYPE_COUNTRY, AreaMetadata::TYPE_AGGREGATE]);
      $this->assertSame($area, $directory->getByIso2($area->iso2), 'The 2-letter code finds the same area.');
      $area->type === AreaMetadata::TYPE_AGGREGATE ? $aggregates++ : $countries++;
    }
    $this->assertGreaterThan(0, $aggregates);
    $this->assertGreaterThan($aggregates, $countries);
  }

  /**
   * Tests that missing optional details are kept as missing.
   */
  public function testMissingOptionalMetadataStaysMissing(): void {
    $directory = self::directoryFrom('areas-optional-missing.json');

    $no_iso2 = $directory->get('NOI');
    $this->assertNotNull($no_iso2, 'An area is not discarded because a detail is missing.');
    $this->assertNull($no_iso2->iso2, 'An empty 2-letter code is NULL, not made up.');
    $this->assertSame(AreaMetadata::TYPE_COUNTRY, $no_iso2->type);
    $this->assertNull($no_iso2->incomeLevel);
    $this->assertNull($directory->getByIso2(''), 'Nothing is found by an empty code.');

    $no_region = $directory->get('NOR');
    $this->assertNotNull($no_region);
    $this->assertNull($no_region->type, 'Without a region the type is not guessed.');
    $this->assertNull($no_region->region);

    $minimal = $directory->get('MIN');
    $this->assertNotNull($minimal);
    $this->assertEquals(new Classification('ECS', NULL, NULL), $minimal->region);

    $empty = $directory->get('EMP');
    $this->assertNotNull($empty);
    $this->assertSame('Empty details', $empty->name);
    $this->assertEquals(new Classification('ECS', NULL, NULL), $empty->region, 'Empty text is NULL.');
    $this->assertNull($empty->incomeLevel, 'An income level with no ID is no income level.');

    $aggregate = $directory->get('AGG');
    $this->assertNotNull($aggregate);
    $this->assertSame(AreaMetadata::TYPE_AGGREGATE, $aggregate->type);

    $this->assertCount(5, $directory->all());
  }

  /**
   * Tests that an area with two identical records is kept once and mentioned.
   */
  public function testIdenticalRepeatedRecordsAreKeptOnce(): void {
    $directory = self::directoryFrom('areas-duplicate-codes.json');

    $this->assertSame(['BRA'], $directory->repeatedCodes());
    $this->assertNotNull($directory->get('BRA'));
    $codes = array_map(static fn (AreaMetadata $a): string => $a->code, $directory->all());
    $this->assertCount(1, array_keys($codes, 'BRA', TRUE), 'Brazil is in the list once.');
    $this->assertContains('The area BRA came more than once with identical details. It was kept once.', $directory->warnings);
  }

  /**
   * Tests that one code with different details is a conflict, and unused.
   */
  public function testConflictingRecordsAreNotUsed(): void {
    $directory = self::directoryFrom('areas-duplicate-codes.json');

    $this->assertSame(['AAA'], $directory->conflictingCodes());
    $this->assertNull($directory->get('AAA'), 'No record is chosen.');
    $this->assertNull($directory->getByIso2('AA'), 'The 2-letter codes of the conflicting records are not usable either.');
    $this->assertNull($directory->getByIso2('AB'));
    $this->assertCount(2, $directory->conflictingRecords('AAA'));
    $this->assertSame([], $directory->conflictingRecords('BRA'));
    $this->assertTrue($directory->hasConflicts());
    $this->assertContains('The area AAA came 2 times with different details. None of them is used.', $directory->warnings);

    $resolution = $directory->resolve(new AreaReference('AAA', ''));
    $this->assertFalse($resolution->isResolved());
    $this->assertSame(ResolutionFailure::ConflictingCode, $resolution->failure);
    $this->assertSame(['AAA'], $resolution->candidates);
  }

  /**
   * Tests that a 2-letter code shared by two areas finds neither.
   */
  public function testSharedTwoLetterCodeIsAmbiguous(): void {
    $directory = self::directoryFrom('areas-duplicate-codes.json');

    $this->assertSame(['ZZ'], $directory->sharedIso2Codes());
    $this->assertSame(['XX1', 'XX2'], $directory->codesSharingIso2('ZZ'));
    $this->assertNull($directory->getByIso2('ZZ'));
    $this->assertNotNull($directory->get('XX1'), 'Each of the two is still found by its own code.');
    $this->assertNotNull($directory->get('XX2'));

    $resolution = $directory->resolve(new AreaReference('', 'ZZ', 'Something'));
    $this->assertFalse($resolution->isResolved());
    $this->assertSame(ResolutionFailure::SharedIso2, $resolution->failure);
    $this->assertSame(['XX1', 'XX2'], $resolution->candidates);
    $this->assertStringContainsString('XX1, XX2', $resolution->message);
  }

  /**
   * Tests that an unknown 3-letter code is unknown and is not retried.
   */
  public function testAnUnknownCodeIsNotMatchedByItsTwoLetterCode(): void {
    $directory = self::directoryFrom('areas-all.json');

    // The 3-letter code is wrong, but the 2-letter code is Brazil's.
    $resolution = $directory->resolve(new AreaReference('ZZZ', 'BR'));

    $this->assertFalse($resolution->isResolved());
    $this->assertSame(ResolutionFailure::UnknownCode, $resolution->failure);
    $this->assertNull($resolution->area, 'Brazil is not used instead.');
  }

  /**
   * Tests the failures of a reference that has only a 2-letter code.
   */
  public function testAnUnknownTwoLetterCodeIsReported(): void {
    $resolution = self::directoryFrom('areas-all.json')->resolve(new AreaReference('', 'QQ', 'Nowhere'));

    $this->assertFalse($resolution->isResolved());
    $this->assertSame(ResolutionFailure::UnknownIso2, $resolution->failure);
    $this->assertStringContainsString('QQ', $resolution->message);
  }

  /**
   * Tests a reference with no code at all.
   */
  public function testReferenceWithoutAnyCodeIsReported(): void {
    $resolution = self::directoryFrom('areas-all.json')->resolve(new AreaReference('', '', 'Nameless'));

    $this->assertFalse($resolution->isResolved());
    $this->assertSame(ResolutionFailure::MissingIdentifier, $resolution->failure);
  }

  /**
   * Tests that codes are matched exactly, with no change of case.
   */
  public function testCodesAreMatchedExactly(): void {
    $directory = self::directoryFrom('areas-all.json');

    $this->assertNotNull($directory->get('BRA'));
    $this->assertNull($directory->get('bra'));
    $this->assertNull($directory->getByIso2('br'));
  }

  /**
   * Tests the warnings about a match that is odd, which does not refuse it.
   */
  public function testOddMatchesAreMatchedAndMentioned(): void {
    $directory = self::directoryFrom('areas-all.json');

    $renamed = $directory->resolve(new AreaReference('', 'XD', 'Wealthy'));
    $this->assertSame('HIC', $renamed->area?->code);
    $this->assertSame(['The data calls the area HIC "Wealthy", but the areas list calls it "High income".'], $renamed->warnings);

    $moved = $directory->resolve(new AreaReference('BRA', 'XX'));
    $this->assertSame('BRA', $moved->area?->code, 'The 3-letter code decides.');
    $this->assertSame(['The data gives the 2-letter code XX for BRA, but the areas list gives BR.'], $moved->warnings);

    $country = $directory->resolve(new AreaReference('', 'BR'));
    $this->assertSame('BRA', $country->area?->code);
    $this->assertCount(1, $country->warnings);
    $this->assertStringContainsString('says BRA is a country', $country->warnings[0]);
  }

  /**
   * Tests that an area of unknown type is matched and the type stays unknown.
   */
  public function testAreaWithoutTypeIsNeverGivenOne(): void {
    $resolution = self::directoryFrom('areas-optional-missing.json')->resolve(new AreaReference('NOR', ''));

    $this->assertSame('NOR', $resolution->area?->code);
    $this->assertNull($resolution->area->type);
    $this->assertSame(['The areas list does not say whether NOR is a country or an aggregate.'], $resolution->warnings);
  }

  /**
   * Tests that an empty list is an empty directory, with a warning.
   */
  public function testAnEmptyListGivesAnEmptyDirectory(): void {
    $directory = new AreaDirectory([], new LookupDiagnostics(NULL, 1, 0, 0, [], []));

    $this->assertSame([], $directory->all());
    $this->assertNull($directory->get('BRA'));
    $this->assertSame(['The areas list is empty.'], $directory->warnings);
    $this->assertSame(ResolutionFailure::UnknownCode, $directory->resolve(new AreaReference('BRA', 'BR'))->failure);
  }

  /**
   * Tests that two records are compared exactly, as text.
   */
  public function testRecordsAreComparedAsText(): void {
    $one = new AreaMetadata('1E3', NULL, 'A', NULL, NULL, NULL);
    $other = new AreaMetadata('1000', NULL, 'A', NULL, NULL, NULL);

    $this->assertFalse($one->sameAs($other), 'PHP would call "1E3" and "1000" equal.');
    $this->assertTrue($one->sameAs(new AreaMetadata('1E3', NULL, 'A', NULL, NULL, NULL)));
    $this->assertNull((new AreaMetadata('BR', NULL, 'A', NULL, NULL, NULL))->threeLetterCode(), 'A 2-character code is not given as a 3-letter code.');
  }

}
