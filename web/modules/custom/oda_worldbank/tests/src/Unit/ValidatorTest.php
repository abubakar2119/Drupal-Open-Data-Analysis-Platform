<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\oda_worldbank\Support\FixtureTrait;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\ValidationResult;
use Drupal\oda_worldbank\WorldBank\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that responses are accepted or refused for the right reasons.
 *
 * The main promise: a response with no data (valid) is never confused with a
 * response that is broken (invalid).
 */
#[Group('oda_worldbank')]
class ValidatorTest extends UnitTestCase {

  use FixtureTrait;

  /**
   * The validator under test.
   */
  private Validator $validator;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->validator = new Validator();
  }

  /**
   * Tests that the saved responses the API really sent are accepted.
   */
  #[DataProvider('acceptedFixtures')]
  public function testAcceptsGoodResponses(string $fixture, DataKind $kind): void {
    $result = $this->validator->validate(self::fixtureDecoded($fixture), $kind);

    $this->assertSame([], array_map('strval', $result->getErrors()));
    $this->assertTrue($result->isValid());
    $this->assertSame(0, $result->countWarnings(), implode(' | ', array_map('strval', $result->getWarnings())));
  }

  /**
   * Provides responses that must pass with no warnings.
   *
   * @return array<string, array{0: string, 1: \Drupal\oda_core\Model\DataKind}>
   *   The cases.
   */
  public static function acceptedFixtures(): array {
    return [
      'one country' => ['observations-single-country.json', DataKind::Observations],
      'several countries' => ['observations-multi-country.json', DataKind::Observations],
      'an aggregate' => ['observations-aggregate.json', DataKind::Observations],
      'several indicators, with a null source id' => ['observations-multi-indicator.json', DataKind::Observations],
      'a null value' => ['observations-null-value.json', DataKind::Observations],
      'a forecast status' => ['observations-forecast.json', DataKind::Observations],
      'income groups without a 3-letter code' => ['observations-income-groups.json', DataKind::Observations],
      'the first of several pages' => ['observations-page-1-of-3.json', DataKind::Observations],
      'the last of several pages' => ['observations-page-3-of-3.json', DataKind::Observations],
      'an empty result' => ['observations-empty.json', DataKind::Observations],
      'areas, with paging sent as text' => ['areas-sample.json', DataKind::Areas],
      'an indicator description' => ['indicator-population.json', DataKind::Indicators],
      'the whole real areas list' => ['areas-all.json', DataKind::Areas],
      'the income groups of the areas list' => ['areas-income-groups.json', DataKind::Areas],
      'the first page of the areas list' => ['areas-page-1-of-3.json', DataKind::Areas],
      'the last page of the areas list' => ['areas-page-3-of-3.json', DataKind::Areas],
      'an empty areas list' => ['areas-empty.json', DataKind::Areas],
      'areas with duplicate codes, which is for the lookup to find' => ['areas-duplicate-codes.json', DataKind::Areas],
      'an indicator twice in one response' => ['indicators-duplicate.json', DataKind::Indicators],
    ];
  }

  /**
   * Tests that an empty list of records is valid when the header says so.
   */
  public function testAnEmptyResultIsNotFailure(): void {
    // The header the API really sent for a year without data: all numbers are
    // zero and the source and date are null. It was captured on 2026-12-18.
    $real = ['page' => 0, 'pages' => 0, 'per_page' => 0, 'total' => 0, 'sourceid' => NULL, 'lastupdated' => NULL];
    $filled = ['per_page' => 50, 'sourceid' => '2', 'lastupdated' => '2026-12-16'] + $real;

    foreach ([$real, $filled] as $header) {
      foreach ([NULL, []] as $records) {
        $result = $this->validator->validate([$header, $records], DataKind::Observations);
        $this->assertTrue($result->isValid(), 'An empty result is not an error.');
        $this->assertSame(0, $result->countWarnings(), 'Nor is a missing date, when there is no data.');
      }
    }
  }

  /**
   * Tests that a header that promises records is wrong if there are none.
   */
  public function testHeaderPromisingRecordsWithNoneIsAnError(): void {
    $header = [
      'page' => 1,
      'pages' => 1,
      'per_page' => 50,
      'total' => 3,
      'sourceid' => '2',
      'lastupdated' => '2026-12-16',
    ];

    $result = $this->validator->validate([$header, NULL], DataKind::Observations);

    $this->assertFalse($result->isValid());
    $this->assertStringContainsString('announces 3 records, but the response holds none', (string) $result->getErrors()[0]);
  }

  /**
   * Tests that responses with missing details are accepted with warnings.
   */
  #[DataProvider('incompleteFixtures')]
  public function testWarnsAboutIncompleteMetadata(string $fixture, DataKind $kind, int $warnings, string $mentions): void {
    $result = $this->validator->validate(self::fixtureDecoded($fixture), $kind);

    $this->assertTrue($result->isValid(), 'Missing optional details must not make a response unusable.');
    $this->assertSame($warnings, $result->countWarnings(), implode(' | ', array_map('strval', $result->getWarnings())));
    $this->assertStringContainsString($mentions, implode(' | ', array_map('strval', $result->getWarnings())));
  }

  /**
   * Provides incomplete responses and what the warnings must mention.
   *
   * @return array<string, array{0: string, 1: \Drupal\oda_core\Model\DataKind, 2: int, 3: string}>
   *   The cases.
   */
  public static function incompleteFixtures(): array {
    return [
      'areas without a region' => [
        'areas-incomplete.json',
        DataKind::Areas,
        2,
        'cannot be told whether it is a country or an aggregate',
      ],
      'an indicator without source or description' => [
        'indicator-incomplete.json',
        DataKind::Indicators,
        2,
        'has no description',
      ],
    ];
  }

  /**
   * Tests that the error the API sends with HTTP 200 is found.
   */
  public function testFindsTheApiErrorSentInsideGoodResponse(): void {
    $result = $this->validator->validate(self::fixtureDecoded('error-invalid-value.json'), DataKind::Observations);

    $this->assertFalse($result->isValid());
    $this->assertSame(1, $result->countErrors());
    $this->assertSame('The API reported error 120 (Invalid value): The provided parameter value is not valid', $result->getErrors()[0]->message);
  }

  /**
   * Tests that the API error is found whatever kind of data was expected.
   */
  public function testApiErrorIsFoundForEveryKind(): void {
    foreach (DataKind::cases() as $kind) {
      $result = $this->validator->validate(self::fixtureDecoded('error-invalid-value.json'), $kind);
      $this->assertFalse($result->isValid(), $kind->value);
      $this->assertStringContainsString('The API reported error 120', $result->getErrors()[0]->message);
    }
  }

  /**
   * Tests other forms of error message.
   *
   * @param mixed $decoded
   *   The decoded response.
   * @param string $message
   *   Text the first error must contain.
   */
  #[DataProvider('errorShapes')]
  public function testReadsErrorMessages(mixed $decoded, string $message): void {
    $result = $this->validator->validate($decoded, DataKind::Observations);

    $this->assertFalse($result->isValid());
    $this->assertStringContainsString($message, $result->getErrors()[0]->message);
  }

  /**
   * Provides error messages in different shapes.
   *
   * @return array<string, array{0: mixed, 1: string}>
   *   The cases.
   */
  public static function errorShapes(): array {
    return [
      'an object instead of a list' => [
        ['message' => [['id' => '150', 'key' => 'Language', 'value' => 'Not supported']]],
        'error 150 (Language): Not supported',
      ],
      'a message without details' => [[['message' => [['id' => '999']]]], 'error 999 (no title): no description'],
      'a message that is text' => [[['message' => ['oops']]], 'could not be read'],
      'an empty message list' => [[['message' => []]], 'could not be read'],
      'a message that is not a list' => [[['message' => 'oops']], 'could not be read'],
    ];
  }

  /**
   * Tests that several API errors are all reported.
   */
  public function testReportsEveryApiError(): void {
    $decoded = [['message' => [
      ['id' => '120', 'key' => 'Invalid value', 'value' => 'one'],
      ['id' => '175', 'key' => 'Other', 'value' => 'two'],
    ]]];

    $result = $this->validator->validate($decoded, DataKind::Observations);

    $this->assertSame(2, $result->countErrors());
  }

  /**
   * Tests that empty, wrong or oddly shaped responses are refused.
   *
   * @param mixed $decoded
   *   The decoded response.
   * @param string $message
   *   Text the first error must contain.
   */
  #[DataProvider('brokenShapes')]
  public function testRefusesBrokenStructures(mixed $decoded, string $message): void {
    $result = $this->validator->validate($decoded, DataKind::Observations);

    $this->assertFalse($result->isValid());
    $this->assertStringContainsString($message, $result->getErrors()[0]->message);
  }

  /**
   * Provides responses that are not in the documented structure.
   *
   * @return array<string, array{0: mixed, 1: string}>
   *   The cases.
   */
  public static function brokenShapes(): array {
    $header = ['page' => 1, 'pages' => 1, 'per_page' => 50, 'total' => 1];
    return [
      'null' => [NULL, 'empty'],
      'an empty list' => [[], 'empty'],
      'an empty string' => ['', 'empty'],
      'text' => ['hello', 'is string'],
      'a number' => [5, 'is int'],
      'true' => [TRUE, 'is bool'],
      'one element' => [[$header], 'not a paging header followed by a list'],
      'three elements' => [[$header, [], []], 'not a paging header followed by a list'],
      'an object that is not an error' => [['a' => 1, 'b' => 2], 'not a paging header followed by a list'],
      'a header that is a list' => [[[1, 2], []], 'header is missing or is not an object'],
      'a header that is text' => [['x', []], 'header is missing or is not an object'],
      'records that are text' => [[$header, 'x'], 'records are not a list'],
      'records that are an object' => [[$header, ['a' => 1]], 'records are not a list'],
    ];
  }

  /**
   * Tests that a bad paging header is refused, naming the field.
   *
   * @param array<string, mixed> $changes
   *   Changes to a good header. A NULL value removes the field.
   * @param string $path
   *   The path the error must point at.
   */
  #[DataProvider('brokenHeaders')]
  public function testRefusesBrokenPagingHeaders(array $changes, string $path): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    foreach ($changes as $name => $value) {
      if ($value === '__remove__') {
        unset($decoded[0][$name]);
      }
      else {
        $decoded[0][$name] = $value;
      }
    }

    $result = $this->validator->validate($decoded, DataKind::Observations);

    $this->assertFalse($result->isValid());
    $this->assertSame($path, $result->getErrors()[0]->path);
  }

  /**
   * Provides paging headers with one thing wrong.
   *
   * @return array<string, array{0: array<string, mixed>, 1: string}>
   *   The cases.
   */
  public static function brokenHeaders(): array {
    return [
      'no page' => [['page' => '__remove__'], '[0].page'],
      'no pages' => [['pages' => '__remove__'], '[0].pages'],
      'no per_page' => [['per_page' => '__remove__'], '[0].per_page'],
      'no total' => [['total' => '__remove__'], '[0].total'],
      'a null total' => [['total' => NULL], '[0].total'],
      'a page that is text' => [['page' => 'one'], '[0].page'],
      'a negative total' => [['total' => -1], '[0].total'],
      'a fractional page size' => [['per_page' => 1.5], '[0].per_page'],
      'a total smaller than the records' => [['total' => 1], '[0].total'],
      'a page after the last page' => [['page' => 2, 'pages' => 1], '[0].page'],
      'a source id that is a list' => [['sourceid' => ['2']], '[0].sourceid'],
    ];
  }

  /**
   * Tests that paging numbers sent as text are accepted.
   */
  public function testAcceptsPagingNumbersSentAsText(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $decoded[0]['per_page'] = '50';
    $decoded[0]['page'] = '1';

    $this->assertTrue($this->validator->validate($decoded, DataKind::Observations)->isValid());
  }

  /**
   * Tests that a record with one thing wrong is refused, naming the field.
   *
   * @param callable $change
   *   Receives the first record and returns the changed record.
   * @param string $path
   *   The path the error must point at.
   * @param string $message
   *   Text the error must contain.
   */
  #[DataProvider('brokenObservations')]
  public function testRefusesBrokenObservationRecords(callable $change, string $path, string $message): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $decoded[1][0] = $change($decoded[1][0]);

    $result = $this->validator->validate($decoded, DataKind::Observations);

    $this->assertFalse($result->isValid());
    $this->assertSame($path, $result->getErrors()[0]->path);
    $this->assertStringContainsString($message, $result->getErrors()[0]->message);
  }

  /**
   * Provides observation records with one thing wrong.
   *
   * @return array<string, array{0: callable, 1: string, 2: string}>
   *   The cases.
   */
  public static function brokenObservations(): array {
    $path = '[1][0]';
    return [
      'a period with a dash' => [self::setter('date', '2022-01'), "$path.date", 'period is not valid'],
      'a period that is a number' => [self::setter('date', 2022), "$path.date", 'period is not valid'],
      'a period that is null' => [self::setter('date', NULL), "$path.date", 'period is not valid'],
      'no period' => [self::remover('date'), "$path.date", 'period is not valid'],
      'a month 13' => [self::setter('date', '2022M13'), "$path.date", 'period is not valid'],
      'a value that is text' => [self::setter('value', '123'), "$path.value", 'must be a number or null'],
      'a value that is empty text' => [self::setter('value', ''), "$path.value", 'must be a number or null'],
      'a value that is true' => [self::setter('value', TRUE), "$path.value", 'must be a number or null'],
      'a value that is a list' => [self::setter('value', [1]), "$path.value", 'must be a number or null'],
      'a value that is infinite' => [self::setter('value', INF), "$path.value", 'must be a number or null'],
      'no country' => [self::remover('country'), "$path.country.id", 'no valid area identifier'],
      'a country that is null' => [self::setter('country', NULL), "$path.country.id", 'no valid area identifier'],
      'a country without an id' => [
        self::setter('country', ['value' => 'Brazil']),
        "$path.country.id",
        'no valid area identifier',
      ],
      'an empty country id' => [
        self::setter('country', ['id' => '', 'value' => 'Brazil']),
        "$path.country.id",
        'no valid area identifier',
      ],
      'no indicator' => [self::remover('indicator'), "$path.indicator.id", 'no valid indicator code'],
      'an indicator without an id' => [
        self::setter('indicator', ['value' => 'x']),
        "$path.indicator.id",
        'no valid indicator code',
      ],
      'an indicator id with a slash' => [
        self::setter('indicator', ['id' => 'A/B', 'value' => 'x']),
        "$path.indicator.id",
        'no valid indicator code',
      ],
      'no 3-letter code key' => [
        self::remover('countryiso3code'),
        "$path.countryiso3code",
        'no valid 3-letter area code',
      ],
      'a 3-letter code that is null' => [
        self::setter('countryiso3code', NULL),
        "$path.countryiso3code",
        'no valid 3-letter area code',
      ],
      'a lowercase 3-letter code' => [
        self::setter('countryiso3code', 'bra'),
        "$path.countryiso3code",
        'no valid 3-letter area code',
      ],
      'a 3-letter code that is too long' => [
        self::setter('countryiso3code', 'BRAZ'),
        "$path.countryiso3code",
        'no valid 3-letter area code',
      ],
      'a status that is a number' => [self::setter('obs_status', 5), "$path.obs_status", 'must be text'],
      'a status that is too long' => [self::setter('obs_status', str_repeat('F', 33)), "$path.obs_status", 'at most 32'],
    ];
  }

  /**
   * Tests that things that look odd but are valid are accepted.
   */
  public function testAcceptsValidOddities(): void {
    $base = self::fixtureDecoded('observations-single-country.json');
    $record = $base[1][0];
    $cases = [
      'a null value' => ['value' => NULL],
      'zero, which is data' => ['value' => 0],
      'a negative number' => ['value' => -12.5],
      'a very large whole number' => ['value' => 111929253908205],
      'a number with decimals' => ['value' => 0.000123],
      'a quarter' => ['date' => '2022Q3'],
      'a month' => ['date' => '2022M12'],
      'a forecast status' => ['obs_status' => 'F'],
      'a status with spaces around it' => ['obs_status' => ' F '],
      'no status at all' => ['obs_status' => NULL],
      'an empty 3-letter code' => ['countryiso3code' => ''],
    ];

    foreach ($cases as $label => $changes) {
      $decoded = $base;
      $decoded[1] = [array_merge($record, $changes)];
      $decoded[0]['total'] = 1;
      $result = $this->validator->validate($decoded, DataKind::Observations);
      $this->assertTrue($result->isValid(), $label . ': ' . implode(' | ', array_map('strval', $result->getErrors())));
    }
  }

  /**
   * Tests that a record that is not an object is refused.
   */
  public function testRefusesRecordsThatAreNotObjects(): void {
    foreach (['text', 5, NULL, [1, 2]] as $record) {
      $decoded = self::fixtureDecoded('observations-single-country.json');
      $decoded[1][1] = $record;

      $result = $this->validator->validate($decoded, DataKind::Observations);

      $this->assertFalse($result->isValid());
      $this->assertSame('[1][1]', $result->getErrors()[0]->path);
      $this->assertStringContainsString('not an object', $result->getErrors()[0]->message);
    }
  }

  /**
   * Tests that missing names are warnings and not errors.
   */
  public function testMissingNamesAreWarnings(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $decoded[1][0]['country']['value'] = '';
    unset($decoded[1][1]['indicator']['value']);

    $result = $this->validator->validate($decoded, DataKind::Observations);

    $this->assertTrue($result->isValid());
    $this->assertSame(2, $result->countWarnings());
  }

  /**
   * Tests a header without a "last updated" date.
   */
  public function testMissingLastUpdatedIsWarning(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    unset($decoded[0]['lastupdated']);

    $result = $this->validator->validate($decoded, DataKind::Observations);

    $this->assertTrue($result->isValid());
    $this->assertStringContainsString('last updated', $result->getWarnings()[0]->message);
  }

  /**
   * Tests problems in area records.
   *
   * @param callable $change
   *   Receives the first area record and returns the changed record.
   * @param string $path
   *   The path the error must point at.
   */
  #[DataProvider('brokenAreas')]
  public function testRefusesBrokenAreaRecords(callable $change, string $path): void {
    $decoded = self::fixtureDecoded('areas-sample.json');
    $decoded[1][0] = $change($decoded[1][0]);

    $result = $this->validator->validate($decoded, DataKind::Areas);

    $this->assertFalse($result->isValid());
    $this->assertSame($path, $result->getErrors()[0]->path);
  }

  /**
   * Provides area records with one thing wrong.
   *
   * @return array<string, array{0: callable, 1: string}>
   *   The cases.
   */
  public static function brokenAreas(): array {
    return [
      'no code' => [self::remover('id'), '[1][0].id'],
      'a code with a slash' => [self::setter('id', 'A/B'), '[1][0].id'],
      'no name' => [self::remover('name'), '[1][0].name'],
      'an empty name' => [self::setter('name', '  '), '[1][0].name'],
      'a name that is too long' => [self::setter('name', str_repeat('x', 256)), '[1][0].name'],
      'a region that is text' => [self::setter('region', 'LCN'), '[1][0].region'],
      'a region that is a list' => [self::setter('region', ['LCN']), '[1][0].region'],
      'a 2-letter code in lower case' => [self::setter('iso2Code', 'aw'), '[1][0].iso2Code'],
      'a 2-letter code that has three letters' => [self::setter('iso2Code', 'ABW'), '[1][0].iso2Code'],
      'a 2-letter code that is a number' => [self::setter('iso2Code', 12), '[1][0].iso2Code'],
      'an income level that is text' => [self::setter('incomeLevel', 'HIC'), '[1][0].incomeLevel'],
      'an income level that is a list' => [self::setter('incomeLevel', ['HIC']), '[1][0].incomeLevel'],
    ];
  }

  /**
   * Tests problems in indicator records.
   *
   * @param callable $change
   *   Receives the record and returns the changed record.
   * @param string $path
   *   The path the error must point at.
   */
  #[DataProvider('brokenIndicators')]
  public function testRefusesBrokenIndicatorRecords(callable $change, string $path): void {
    $decoded = self::fixtureDecoded('indicator-population.json');
    $decoded[1][0] = $change($decoded[1][0]);

    $result = $this->validator->validate($decoded, DataKind::Indicators);

    $this->assertFalse($result->isValid());
    $this->assertSame($path, $result->getErrors()[0]->path);
  }

  /**
   * Provides indicator records with one thing wrong.
   *
   * @return array<string, array{0: callable, 1: string}>
   *   The cases.
   */
  public static function brokenIndicators(): array {
    return [
      'no code' => [self::remover('id'), '[1][0].id'],
      'a code with a space' => [self::setter('id', 'A B'), '[1][0].id'],
      'no name' => [self::remover('name'), '[1][0].name'],
      'a name that is too long' => [self::setter('name', str_repeat('x', 513)), '[1][0].name'],
      'a source that is text' => [self::setter('source', 'WDI'), '[1][0].source'],
      'a source name that is too long' => [
        self::setter('source', ['id' => '2', 'value' => str_repeat('x', 256)]),
        '[1][0].source.value',
      ],
      'a description that is a list' => [self::setter('sourceNote', ['x']), '[1][0].sourceNote'],
    ];
  }

  /**
   * Tests that a missing or empty 2-letter code is a warning, not an error.
   *
   * The area stays usable. It only cannot be found by that code.
   *
   * @param callable $change
   *   Receives the first area record and returns the changed record.
   */
  #[DataProvider('areasWithoutTwoLetterCode')]
  public function testWarnsAboutMissingTwoLetterCode(callable $change): void {
    $decoded = self::fixtureDecoded('areas-sample.json');
    $decoded[1][0] = $change($decoded[1][0]);

    $result = $this->validator->validate($decoded, DataKind::Areas);

    $this->assertTrue($result->isValid());
    $this->assertSame(1, $result->countWarnings());
    $this->assertSame('[1][0].iso2Code', $result->getWarnings()[0]->path);
  }

  /**
   * Provides area records with no 2-letter code.
   *
   * @return array<string, array{0: callable}>
   *   The cases.
   */
  public static function areasWithoutTwoLetterCode(): array {
    return [
      'missing' => [self::remover('iso2Code')],
      'empty' => [self::setter('iso2Code', '')],
      'null' => [self::setter('iso2Code', NULL)],
    ];
  }

  /**
   * Tests that an area without an income level is fine.
   */
  public function testAnAreaWithoutAnIncomeLevelIsFine(): void {
    $decoded = self::fixtureDecoded('areas-sample.json');
    unset($decoded[1][0]['incomeLevel']);

    $result = $this->validator->validate($decoded, DataKind::Areas);

    $this->assertTrue($result->isValid());
    $this->assertSame(0, $result->countWarnings());
  }

  /**
   * Tests that parts of a region or income level that are not text are warned.
   */
  public function testWarnsAboutRegionAndIncomeLevelPartsThatAreNotText(): void {
    $decoded = self::fixtureDecoded('areas-sample.json');
    $decoded[1][0]['region']['iso2code'] = ['ZJ'];
    $decoded[1][0]['incomeLevel']['value'] = TRUE;

    $result = $this->validator->validate($decoded, DataKind::Areas);

    $this->assertTrue($result->isValid(), 'Details that are not used do not make the response unusable.');
    $this->assertSame(
      ['[1][0].region.iso2code', '[1][0].incomeLevel.value'],
      array_map(static fn ($issue): string => $issue->path, $result->getWarnings()),
    );
  }

  /**
   * Tests that source details of an indicator that are not text are warned.
   */
  public function testWarnsAboutIndicatorSourceDetailsThatAreNotText(): void {
    $decoded = self::fixtureDecoded('indicator-population.json');
    $decoded[1][0]['source']['id'] = ['2'];
    $decoded[1][0]['sourceOrganization'] = ['WPP'];

    $result = $this->validator->validate($decoded, DataKind::Indicators);

    $this->assertTrue($result->isValid());
    $this->assertSame(
      ['[1][0].source.id', '[1][0].sourceOrganization'],
      array_map(static fn ($issue): string => $issue->path, $result->getWarnings()),
    );
  }

  /**
   * Tests that a response of the wrong kind is refused.
   *
   * An observations response checked as areas has records without area codes.
   */
  public function testRefusesResponseOfTheWrongKind(): void {
    $result = $this->validator->validate(self::fixtureDecoded('observations-single-country.json'), DataKind::Areas);

    $this->assertFalse($result->isValid());
  }

  /**
   * Tests that only the first problems are kept, while counts stay exact.
   */
  public function testKeepsOnlyTheFirstProblemsButCountsAll(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $record = $decoded[1][0];
    $record['date'] = 'bad';
    $decoded[1] = array_fill(0, 200, $record);
    $decoded[0]['total'] = 200;
    $decoded[0]['per_page'] = 200;

    $result = $this->validator->validate($decoded, DataKind::Observations);

    $this->assertSame(200, $result->countErrors());
    $this->assertCount(ValidationResult::MAX_KEPT, $result->getErrors());
    // The ones kept are the first ones found, in the order of the records.
    $this->assertSame('[1][0].date', $result->getErrors()[0]->path);
    $this->assertSame('[1][49].date', $result->getErrors()[ValidationResult::MAX_KEPT - 1]->path);
  }

  /**
   * Tests that every problem in a response is reported, not only the first.
   */
  public function testReportsProblemsFromDifferentRecords(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $decoded[1][0]['date'] = 'x';
    $decoded[1][1]['value'] = 'y';
    $decoded[1][2]['country'] = NULL;

    $result = $this->validator->validate($decoded, DataKind::Observations);

    $paths = array_map(static fn ($issue): string => $issue->path, $result->getErrors());
    $this->assertSame(['[1][0].date', '[1][1].value', '[1][2].country.id'], $paths);
  }

  /**
   * Returns a change that sets one member of a record.
   *
   * @param string $key
   *   The member.
   * @param mixed $value
   *   The value to put there.
   *
   * @return callable
   *   A function that takes a record and returns the changed record.
   */
  private static function setter(string $key, mixed $value): callable {
    return static function (array $record) use ($key, $value): array {
      $record[$key] = $value;
      return $record;
    };
  }

  /**
   * Returns a change that removes one member of a record.
   *
   * @param string $key
   *   The member.
   *
   * @return callable
   *   A function that takes a record and returns the changed record.
   */
  private static function remover(string $key): callable {
    return static function (array $record) use ($key): array {
      unset($record[$key]);
      return $record;
    };
  }

}
