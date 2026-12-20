<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that addresses are built correctly and that bad input is refused.
 *
 * No test here sends anything. The builder only makes text.
 */
#[Group('oda_worldbank')]
class UrlBuilderTest extends UnitTestCase {

  /**
   * The builder under test.
   */
  private UrlBuilder $builder;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->builder = new UrlBuilder();
  }

  /**
   * Tests addresses for requests that are acceptable.
   */
  #[DataProvider('validRequests')]
  public function testBuildsExpectedAddress(DataRequest $request, string $expected): void {
    $this->assertSame($expected, $this->builder->build($request));
    $this->assertSame([], $this->builder->validate($request));
  }

  /**
   * Provides acceptable requests and the address each must give.
   *
   * @return array<string, array{0: \Drupal\oda_core\Model\DataRequest, 1: string}>
   *   The cases.
   */
  public static function validRequests(): array {
    $base = 'https://api.worldbank.org/v2';
    return [
      'one area, one indicator' => [
        DataRequest::observations(['SP.POP.TOTL'], ['PAK']),
        "$base/country/PAK/indicator/SP.POP.TOTL?format=json&page=1",
      ],
      'several areas, in the order given' => [
        DataRequest::observations(['SP.POP.TOTL'], ['PAK', 'IND']),
        "$base/country/PAK;IND/indicator/SP.POP.TOTL?format=json&page=1",
      ],
      'two-letter area codes are accepted' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BR', '1W']),
        "$base/country/BR;1W/indicator/SP.POP.TOTL?format=json&page=1",
      ],
      'every area' => [
        DataRequest::observations(['SP.POP.TOTL'], ['all']),
        "$base/country/all/indicator/SP.POP.TOTL?format=json&page=1",
      ],
      'several indicators need and carry the source' => [
        DataRequest::observations(['SP.POP.TOTL', 'NY.GDP.MKTP.CD'], ['BRA'], NULL, NULL, 1, NULL, ['source' => 2]),
        "$base/country/BRA/indicator/SP.POP.TOTL;NY.GDP.MKTP.CD?format=json&source=2&page=1",
      ],
      'one indicator may also name the source' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, NULL, 1, NULL, ['source' => '2']),
        "$base/country/BRA/indicator/SP.POP.TOTL?format=json&source=2&page=1",
      ],
      'a single year' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2020'),
        "$base/country/BRA/indicator/SP.POP.TOTL?format=json&date=2020&page=1",
      ],
      'a range of years' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2018', '2022'),
        "$base/country/BRA/indicator/SP.POP.TOTL?format=json&date=2018:2022&page=1",
      ],
      'a range of months' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2012M01', '2012M08'),
        "$base/country/BRA/indicator/SP.POP.TOTL?format=json&date=2012M01:2012M08&page=1",
      ],
      'a range of quarters' => [
        DataRequest::observations(['SP.POP.TOTL'], ['CHL'], '2013Q1', '2013Q4'),
        "$base/country/CHL/indicator/SP.POP.TOTL?format=json&date=2013Q1:2013Q4&page=1",
      ],
      'a one-year range' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2020', '2020'),
        "$base/country/BRA/indicator/SP.POP.TOTL?format=json&date=2020:2020&page=1",
      ],
      'page and page size, after the other parts' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2018', '2022', 3, 200, ['source' => 2]),
        "$base/country/BRA/indicator/SP.POP.TOTL?format=json&date=2018:2022&source=2&page=3&per_page=200",
      ],
      'an indicator code that starts with a digit' => [
        DataRequest::observations(['1.0.HCount.1.90usd'], ['BRA']),
        "$base/country/BRA/indicator/1.0.HCount.1.90usd?format=json&page=1",
      ],
      'all areas described' => [
        DataRequest::areas(),
        "$base/country?format=json&page=1",
      ],
      'some areas described, on page 2' => [
        DataRequest::areas(['BRA', 'WLD'], 2, 50),
        "$base/country/BRA;WLD?format=json&page=2&per_page=50",
      ],
      'one indicator described' => [
        DataRequest::indicators(['SP.POP.TOTL']),
        "$base/indicator/SP.POP.TOTL?format=json&page=1",
      ],
      'one indicator described from a named source' => [
        DataRequest::indicators(['NY.GDP.MKTP.CD'], 1, NULL, ['source' => 11]),
        "$base/indicator/NY.GDP.MKTP.CD?format=json&source=11&page=1",
      ],
    ];
  }

  /**
   * Tests that the same request always gives the same address.
   */
  public function testIsDeterministic(): void {
    $make = fn (): DataRequest => DataRequest::observations(['SP.POP.TOTL', 'NY.GDP.MKTP.CD'], ['BRA', 'IND'], '2018', '2022', 2, 100, ['source' => 2]);

    $this->assertSame($this->builder->build($make()), $this->builder->build($make()));
    $this->assertSame($this->builder->build($make()), (new UrlBuilder())->build($make()));
  }

  /**
   * Tests that the order the caller chose is the order in the address.
   */
  public function testKeepsTheCallersOrder(): void {
    $url = $this->builder->build(DataRequest::observations(['SP.POP.TOTL'], ['IND', 'BRA', 'CHN']));

    $this->assertStringContainsString('/country/IND;BRA;CHN/', $url);
  }

  /**
   * Tests that unacceptable requests are refused, with a reason.
   *
   * @param \Drupal\oda_core\Model\DataRequest $request
   *   A request that must be refused.
   * @param string $reason
   *   Text that the refusal must contain.
   */
  #[DataProvider('invalidRequests')]
  public function testRefusesInvalidRequests(DataRequest $request, string $reason): void {
    $problems = $this->builder->validate($request);
    $this->assertNotSame([], $problems, 'The request should have been refused.');
    $this->assertStringContainsString($reason, implode(' | ', $problems));

    try {
      $this->builder->build($request);
      $this->fail('build() must refuse a request that validate() refuses.');
    }
    catch (InvalidRequestException $e) {
      $this->assertSame($problems, $e->problems);
    }
  }

  /**
   * Provides unacceptable requests and a piece of the expected reason.
   *
   * @return array<string, array{0: \Drupal\oda_core\Model\DataRequest, 1: string}>
   *   The cases.
   */
  public static function invalidRequests(): array {
    return [
      'no area' => [DataRequest::observations(['SP.POP.TOTL'], []), 'At least one area code'],
      'no indicator' => [DataRequest::observations([], ['BRA']), 'At least one indicator code'],
      'a lowercase area code' => [
        DataRequest::observations(['SP.POP.TOTL'], ['bra']),
        'The area code "bra" is not valid',
      ],
      'a one-letter area code' => [DataRequest::observations(['SP.POP.TOTL'], ['B']), 'is not valid'],
      'a four-letter area code' => [DataRequest::observations(['SP.POP.TOTL'], ['BRAZ']), 'is not valid'],
      'an area code with punctuation' => [DataRequest::observations(['SP.POP.TOTL'], ['BR.']), 'is not valid'],
      'all mixed with a code' => [
        DataRequest::observations(['SP.POP.TOTL'], ['all', 'BRA']),
        'The area code "all" is not valid',
      ],
      'an area code listed twice' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'BRA']),
        'listed more than once',
      ],
      'an empty area code' => [DataRequest::observations(['SP.POP.TOTL'], ['']), 'is not valid'],
      'an indicator code that starts with a dot' => [
        DataRequest::observations(['.POP'], ['BRA']),
        'The indicator code ".POP" is not valid',
      ],
      'an indicator code with a space' => [DataRequest::observations(['SP POP'], ['BRA']), 'is not valid'],
      'an indicator code of 129 characters' => [
        DataRequest::observations([str_repeat('A', 129)], ['BRA']),
        'is not valid',
      ],
      'an indicator code listed twice' => [
        DataRequest::observations(['A.B', 'A.B'], ['BRA'], NULL, NULL, 1, NULL, ['source' => 2]),
        'listed more than once',
      ],
      'several indicators without a source' => [
        DataRequest::observations(['SP.POP.TOTL', 'NY.GDP.MKTP.CD'], ['BRA']),
        'needs the "source" option',
      ],
      'more than 60 indicators' => [
        DataRequest::observations(array_map(static fn (int $i): string => "I$i", range(1, 61)), ['BRA'], NULL, NULL, 1, NULL, ['source' => 2]),
        'At most 60 indicators',
      ],
      'a first period that is not a period' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], 'last year'),
        'The first period "last year" is not valid',
      ],
      'a two-digit year' => [DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '22'), 'is not valid'],
      'month 13' => [DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2022M13'), 'is not valid'],
      'quarter 5' => [DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2022Q5'), 'is not valid'],
      'the year-to-date keyword' => [DataRequest::observations(['SP.POP.TOTL'], ['BRA'], 'YTD', '2013'), 'is not valid'],
      'a last period without a first' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, '2022'),
        'needs a first period',
      ],
      'a range that runs backwards' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2022', '2018'),
        'must not be after',
      ],
      'a range mixing years and months' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2020', '2021M03'),
        'same frequency',
      ],
      'page 0' => [DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, NULL, 0), 'page number'],
      'a negative page' => [DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, NULL, -1), 'page number'],
      'page size 0' => [DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, NULL, 1, 0), 'page size'],
      'a page size over the limit' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, NULL, 1, UrlBuilder::MAX_PER_PAGE + 1),
        'page size',
      ],
      'an unknown option' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, NULL, 1, NULL, ['format' => 'xml']),
        'The option "format" is not supported',
      ],
      'a source that is not a number' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, NULL, 1, NULL, ['source' => '2;drop']),
        '"source" option must be a whole number',
      ],
      'source 0' => [
        DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, NULL, 1, NULL, ['source' => 0]),
        '"source" option must be a whole number',
      ],
      'areas described with an indicator' => [
        new DataRequest(DataKind::Areas, ['BRA'], ['SP.POP.TOTL']),
        'cannot name indicators',
      ],
      'areas described with a period' => [new DataRequest(DataKind::Areas, [], [], '2020'), 'cannot name a period'],
      'areas described with a source' => [
        new DataRequest(DataKind::Areas, [], [], NULL, NULL, 1, NULL, ['source' => 2]),
        'does not apply',
      ],
      'the keyword all for described areas' => [DataRequest::areas(['all']), 'is not valid'],
      'indicators described with an area' => [
        new DataRequest(DataKind::Indicators, ['BRA'], ['SP.POP.TOTL']),
        'cannot name areas',
      ],
      'indicators described with a period' => [
        new DataRequest(DataKind::Indicators, [], ['SP.POP.TOTL'], '2020'),
        'cannot name a period',
      ],
      'no indicator to describe' => [DataRequest::indicators([]), 'exactly one indicator'],
      'two indicators to describe' => [DataRequest::indicators(['A.B', 'C.D']), 'exactly one indicator'],
    ];
  }

  /**
   * Tests that every problem is reported, not only the first.
   */
  public function testReportsAllProblems(): void {
    $request = DataRequest::observations(['bad code'], ['bra'], '22', NULL, 0, 0);

    $problems = $this->builder->validate($request);

    $this->assertGreaterThanOrEqual(5, count($problems), implode(' | ', $problems));
  }

  /**
   * Tests that hostile text can never change where an address points.
   *
   * Each value is placed in every position where text can go. The request must
   * be refused, so no address is made at all.
   *
   * @param string $hostile
   *   Text that must not reach an address.
   */
  #[DataProvider('hostileText')]
  public function testHostileTextNeverReachesAnAddress(string $hostile): void {
    $requests = [
      'area' => DataRequest::observations(['SP.POP.TOTL'], [$hostile]),
      'indicator' => DataRequest::observations([$hostile], ['BRA']),
      'first period' => DataRequest::observations(['SP.POP.TOTL'], ['BRA'], $hostile),
      'last period' => DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2020', $hostile),
      'source' => DataRequest::observations(['SP.POP.TOTL'], ['BRA'], NULL, NULL, 1, NULL, ['source' => $hostile]),
      'area to describe' => DataRequest::areas([$hostile]),
      'indicator to describe' => DataRequest::indicators([$hostile]),
    ];

    foreach ($requests as $position => $request) {
      try {
        $url = $this->builder->build($request);
        $this->fail(sprintf('Hostile text %s was accepted as %s: %s', json_encode($hostile), $position, $url));
      }
      catch (InvalidRequestException) {
        $this->addToAssertionCount(1);
      }
    }
  }

  /**
   * Provides text that has no business in an address.
   *
   * @return array<string, array{0: string}>
   *   The cases.
   */
  public static function hostileText(): array {
    return [
      'a path climb' => ['../../admin'],
      'a slash' => ['BRA/indicator/X'],
      'a query start' => ['BRA?format=xml'],
      'a query separator' => ['BRA&per_page=99999'],
      'a fragment' => ['BRA#x'],
      'a semicolon list' => ['BRA;IND'],
      'a percent escape' => ['%2e%2e%2f'],
      'an encoded slash' => ['BRA%2FX'],
      'a space' => ['BR A'],
      'a newline and a header' => ["BRA\r\nHost: evil.example"],
      'a null byte' => ["BRA\0"],
      'a tab' => ["BR\tA"],
      'a quote' => ['BR"'],
      'an angle bracket' => ['<script>'],
      'a backslash' => ['BR\\A'],
      'an at sign and another host' => ['@evil.example'],
      'a full address' => ['https://evil.example/'],
      'a unicode look-alike' => ["BR\u{0410}"],
      'a very long string' => [str_repeat('A', 5000)],
    ];
  }

  /**
   * Tests that an address that is too long is refused.
   */
  public function testRefusesAnAddressOverTheApiLimit(): void {
    // 60 codes of 128 characters are individually fine, but together they are
    // over the 1,500 characters allowed between two slashes.
    $codes = array_map(static fn (int $i): string => str_pad("I$i", 128, 'X'), range(1, 60));

    $problems = $this->builder->validate(DataRequest::observations($codes, ['BRA'], NULL, NULL, 1, NULL, ['source' => 2]));

    $this->assertStringContainsString('longer than the 1500 characters', implode(' | ', $problems));
  }

  /**
   * Tests that an address always stays on the World Bank API.
   *
   * It builds many addresses from acceptable values and checks the result.
   */
  public function testEveryAddressStaysOnTheApi(): void {
    $areas = ['BRA', 'IND', 'WLD', 'BR', '1W', 'XD'];
    $indicators = ['SP.POP.TOTL', 'NY.GDP.MKTP.CD', '1.0.HCount.1.90usd', 'a_b-c.D1'];
    $pattern = '#^https://api\.worldbank\.org/v2/(?:country(?:/[A-Z0-9;]+)?(?:/indicator/[A-Za-z0-9._;-]+)?|indicator/[A-Za-z0-9._-]+)\?format=json(?:&[a-z_]+=[A-Za-z0-9:]+)*$#';

    foreach ($areas as $area) {
      foreach ($indicators as $indicator) {
        $url = $this->builder->build(DataRequest::observations([$indicator], [$area], '2000', '2010', 2, 25));
        $this->assertMatchesRegularExpression($pattern, $url);
        $this->assertStringStartsWith(UrlBuilder::BASE_URL . '/', $url);
        $this->assertSame(1, substr_count($url, '?'));
      }
    }
  }

}
