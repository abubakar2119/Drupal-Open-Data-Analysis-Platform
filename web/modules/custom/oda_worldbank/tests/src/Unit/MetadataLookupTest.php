<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\oda_worldbank\Support\LookupTrait;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_worldbank\Lookup\AreaMetadata;
use Drupal\oda_worldbank\Lookup\IndicatorLookupFailure;
use Drupal\oda_worldbank\Lookup\MetadataLookup;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests fetching the areas list and indicator descriptions.
 *
 * Every request goes to a list of made-up answers, built from saved responses.
 * What the tests look at besides the result is how many requests were sent: a
 * lookup must not ask for a page that does not exist, and must not retry.
 */
#[Group('oda_worldbank')]
class MetadataLookupTest extends UnitTestCase {

  use LookupTrait;

  /**
   * Makes an answer from a saved response.
   */
  private static function answer(string $fixture): Response {
    return self::jsonResponse(self::fixtureBody($fixture));
  }

  /**
   * Makes an answer from a list holding a header and records.
   *
   * @param array<string, mixed> $header
   *   The paging header.
   * @param array<mixed>|null $records
   *   The records.
   */
  private static function page(array $header, ?array $records): Response {
    return self::jsonResponse(json_encode([$header, $records], JSON_THROW_ON_ERROR));
  }

  /**
   * Returns a page of the three-page areas fixtures with changes to its header.
   *
   * @param int $number
   *   The page, 1 to 3.
   * @param array<string, mixed> $header
   *   The header members to change.
   * @param int|null $keep
   *   How many records to keep, or NULL for all.
   */
  private static function areasPage(int $number, array $header = [], ?int $keep = NULL): Response {
    $decoded = self::fixtureDecoded("areas-page-$number-of-3.json");
    $records = $keep === NULL ? $decoded[1] : array_slice($decoded[1], 0, $keep);
    return self::page($header + $decoded[0], $records);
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

  /**
   * Makes the header of a one-page indicators answer.
   *
   * @return array<string, mixed>
   *   The header.
   */
  private static function indicatorHeader(int $page = 1, int $pages = 1, int $total = 1): array {
    return ['page' => $page, 'pages' => $pages, 'per_page' => '50', 'total' => $total];
  }

  /**
   * Tests fetching the whole areas list in one page.
   */
  public function testFetchesTheAreasList(): void {
    $lookup = $this->lookup([self::answer('areas-all.json')]);

    $directory = $lookup->areas();

    $this->assertSame(['https://api.worldbank.org/v2/country?format=json&page=1&per_page=400'], $directory->diagnostics->urls);
    $this->assertSame(1, $directory->diagnostics->requests);
    $announced = self::fixtureDecoded('areas-all.json')[0]['total'];
    $this->assertCount($announced, $directory->all());
    $this->assertSame($announced, $directory->diagnostics->declaredTotal);
    $this->assertSame($announced, $directory->diagnostics->recordsReceived);
    $this->assertSame('The World Bank', $directory->diagnostics->provenance?->attribution);
    $this->assertSame(0, $this->answersLeft());
    $this->assertSame($directory->diagnostics->urls[0], (string) $this->mockHandler->getLastRequest()?->getUri());
  }

  /**
   * Tests that every page is fetched, in order, and the last is the end.
   */
  public function testFetchesEveryPageAndStopsAtTheLast(): void {
    // A fourth answer is queued. A lookup that asked past the last page would
    // use it, and the test would see it left or used.
    $lookup = $this->lookup([
      self::answer('areas-page-1-of-3.json'),
      self::answer('areas-page-2-of-3.json'),
      self::answer('areas-page-3-of-3.json'),
      self::answer('areas-page-beyond-last.json'),
    ]);

    $directory = $lookup->areas(100);

    $this->assertSame([
      'https://api.worldbank.org/v2/country?format=json&page=1&per_page=100',
      'https://api.worldbank.org/v2/country?format=json&page=2&per_page=100',
      'https://api.worldbank.org/v2/country?format=json&page=3&per_page=100',
    ], $directory->diagnostics->urls);
    $this->assertSame(1, $this->answersLeft(), 'No page after the last was requested.');
    $this->assertCount(296, $directory->all());
    $this->assertSame(296, $directory->diagnostics->recordsReceived);
    $this->assertFalse($directory->hasConflicts());

    // The pages joined are the whole list: same areas, same order.
    $whole = self::directoryFrom('areas-all.json');
    $this->assertEquals($whole->all(), $directory->all());
  }

  /**
   * Tests that paging does not hold what it does not need.
   *
   * Only the records of a page are read at a time. The areas of the earlier
   * pages are kept, which is the point of the lookup, and nothing else is.
   */
  public function testKeepsNothingButTheAreas(): void {
    $directory = $this->lookup([self::answer('areas-all.json')])->areas();

    $this->assertContainsOnlyInstancesOf(AreaMetadata::class, $directory->all());
  }

  /**
   * Tests an empty list.
   */
  public function testAnEmptyAreasListIsAnEmptyDirectory(): void {
    $directory = $this->lookup([self::answer('areas-empty.json')])->areas();

    $this->assertSame([], $directory->all());
    $this->assertSame(1, $directory->diagnostics->requests);
    $this->assertSame(0, $directory->diagnostics->declaredTotal);
    $this->assertSame(['The areas list is empty.'], $directory->warnings);
  }

  /**
   * Tests the error the API sends in place of data.
   */
  public function testAnApiErrorIsNotAnEmptyList(): void {
    $lookup = $this->lookup([self::answer('error-invalid-value.json'), self::answer('areas-all.json')]);

    try {
      $lookup->areas();
      $this->fail('The error was not reported.');
    }
    catch (InvalidResponseException $e) {
      $this->assertStringContainsString('120', $e->getMessage());
      $this->assertStringContainsString('The provided parameter value is not valid', $e->getMessage());
      $this->assertNotNull($e->validation);
    }
    $this->assertSame(1, $this->answersLeft(), 'The request was not repeated.');
  }

  /**
   * Tests that a failed request is not retried.
   */
  public function testDoesNotRetry(): void {
    $lookup = $this->lookup([new Response(503), self::answer('areas-all.json')]);

    try {
      $lookup->areas();
      $this->fail('The failure was not reported.');
    }
    catch (TransportException $e) {
      $this->assertTrue($e->isRetryable(), 'The caller is told that trying again could help.');
      $this->assertSame(503, $e->statusCode);
    }
    $this->assertSame(1, $this->answersLeft(), 'The lookup did not try again.');
  }

  /**
   * Tests that a failure on a later page fails the whole list.
   */
  public function testFailedLaterPageFailsTheWholeList(): void {
    $lookup = $this->lookup([self::answer('areas-page-1-of-3.json'), new Response(500)]);

    $this->expectException(TransportException::class);
    try {
      $lookup->areas(100);
    }
    finally {
      $this->assertSame(0, $this->answersLeft());
    }
  }

  /**
   * Tests that pages that disagree about the list are refused.
   */
  public function testPagesThatDisagreeAreRefused(): void {
    $lookup = $this->lookup([self::answer('areas-page-1-of-3.json'), self::areasPage(2, ['pages' => 4])]);

    $this->expectException(InvalidResponseException::class);
    $this->expectExceptionMessage('changed while it was being read');
    $lookup->areas(100);
  }

  /**
   * Tests that a list that comes in short is refused.
   */
  public function testAnIncompleteListIsRefused(): void {
    $lookup = $this->lookup([
      self::answer('areas-page-1-of-3.json'),
      self::answer('areas-page-2-of-3.json'),
      self::areasPage(3, [], 90),
    ]);

    $this->expectException(InvalidResponseException::class);
    $this->expectExceptionMessage('announced 296 records, but 290 came in 3 pages');
    $lookup->areas(100);
  }

  /**
   * Tests that a page the list no longer has is refused.
   *
   * It is what the API answers when the list shrinks between two requests.
   */
  public function testPageBeyondTheEndIsRefused(): void {
    $lookup = $this->lookup([self::areasPage(1, ['pages' => 2]), self::answer('areas-page-beyond-last.json')]);

    $this->expectException(InvalidResponseException::class);
    $this->expectExceptionMessage('Page 2 is outside the 1 pages');
    $lookup->areas(100);
  }

  /**
   * Tests that an answer for another page than the one asked for is refused.
   */
  public function testAnAnswerForAnotherPageIsRefused(): void {
    $lookup = $this->lookup([self::areasPage(1, ['page' => 2])]);

    $this->expectException(InvalidResponseException::class);
    $this->expectExceptionMessage('Page 1 was requested, but the answer says it is page 2');
    $lookup->areas(100);
  }

  /**
   * Tests that more pages than the limit are refused before they are read.
   */
  public function testTooManyPagesAreRefused(): void {
    $too_many = ['pages' => MetadataLookup::MAX_PAGES + 1];
    $lookup = $this->lookup([self::areasPage(1, $too_many), self::areasPage(2, $too_many)]);

    try {
      $lookup->areas(100);
      $this->fail('The limit was not enforced.');
    }
    catch (InvalidResponseException $e) {
      $this->assertStringContainsString('more than the 50 this lookup reads', $e->getMessage());
    }
    $this->assertSame(1, $this->answersLeft(), 'Nothing beyond the first page was requested.');
  }

  /**
   * Tests that more records than the limit are refused.
   */
  public function testTooManyAreasAreRefused(): void {
    $record = self::fixtureDecoded('areas-sample.json')[1][0];
    $header = ['page' => 1, 'pages' => 1, 'per_page' => '400', 'total' => MetadataLookup::MAX_AREAS + 1];
    $lookup = $this->lookup([self::page($header, [$record])]);

    $this->expectException(InvalidResponseException::class);
    $this->expectExceptionMessage('more than the 5000 this lookup accepts');
    $lookup->areas();
  }

  /**
   * Tests that a page size the API does not take sends nothing.
   */
  public function testAnInvalidPageSizeSendsNothing(): void {
    $lookup = $this->lookup([]);

    $this->expectException(InvalidRequestException::class);
    try {
      $lookup->areas(0);
    }
    finally {
      $this->assertSame(0, $this->answersLeft());
    }
  }

  /**
   * Tests that a list with duplicate codes is read, and the problem reported.
   */
  public function testDuplicateAreaCodesAreReportedByTheDirectory(): void {
    $directory = $this->lookup([self::answer('areas-duplicate-codes.json')])->areas();

    $this->assertSame(['AAA'], $directory->conflictingCodes());
    $this->assertSame(['BRA'], $directory->repeatedCodes());
    $this->assertSame(['ZZ'], $directory->sharedIso2Codes());
    $this->assertNotSame([], $directory->warnings);
  }

  /**
   * Tests that what the checks found odd in the answers is kept.
   */
  public function testKeepsTheWarningsOfTheChecks(): void {
    $directory = $this->lookup([self::answer('areas-optional-missing.json')])->areas();

    $this->assertContains('[1][0].iso2Code: The area NOI has no 2-letter code.', $directory->diagnostics->warnings);
    $this->assertContains('[1][1].region: The area NOR has no region, so it cannot be told whether it is a country or an aggregate.', $directory->warnings);
  }

  /**
   * Tests fetching the description of an indicator.
   */
  public function testFetchesAnIndicator(): void {
    $lookup = $this->lookup([self::answer('indicator-population.json')]);

    $result = $lookup->indicators(['SP.POP.TOTL']);

    $this->assertTrue($result->isComplete());
    $this->assertSame(['https://api.worldbank.org/v2/indicator/SP.POP.TOTL?format=json&page=1'], $result->diagnostics->urls);
    $entry = $result->get('SP.POP.TOTL');
    $this->assertNotNull($entry);
    $this->assertTrue($entry->isFound());
    $indicator = $entry->metadata;
    $this->assertNotNull($indicator);
    $this->assertSame('SP.POP.TOTL', $indicator->code);
    $this->assertSame('Population, total', $indicator->name);
    $this->assertStringStartsWith('Total population is based on the de facto definition', (string) $indicator->description);
    $this->assertSame('2', $indicator->sourceId);
    $this->assertSame('World Development Indicators', $indicator->sourceName);
    $this->assertStringStartsWith('World Population Prospects, United Nations', (string) $indicator->sourceOrganization);
    $this->assertSame([], $entry->warnings);
    $this->assertSame('The World Bank', $result->diagnostics->provenance?->attribution);
    $this->assertSame([$indicator], $result->found());
    $this->assertSame(0, $this->answersLeft());
  }

  /**
   * Tests that missing optional details of an indicator stay missing.
   */
  public function testMissingIndicatorDetailsStayMissing(): void {
    $result = $this->lookup([self::answer('indicator-incomplete.json')])->indicators(['SP.POP.TOTL']);

    $indicator = $result->get('SP.POP.TOTL')?->metadata;
    $this->assertNotNull($indicator, 'An indicator is not discarded because a detail is missing.');
    $this->assertSame('Population, total', $indicator->name);
    $this->assertNull($indicator->description);
    $this->assertNull($indicator->sourceId);
    $this->assertNull($indicator->sourceName);
    $this->assertNotNull($indicator->sourceOrganization);
    $this->assertContains('[1][0].source: The indicator SP.POP.TOTL has no source information.', $result->diagnostics->warnings);
  }

  /**
   * Tests that an unknown indicator is reported and the next one is looked up.
   */
  public function testAnUnknownIndicatorIsReportedAndTheNextIsLookedUp(): void {
    $lookup = $this->lookup([self::answer('error-invalid-value.json'), self::answer('indicator-population.json')]);

    $result = $lookup->indicators(['NOT.A.CODE', 'SP.POP.TOTL']);

    $this->assertFalse($result->isComplete());
    $unknown = $result->get('NOT.A.CODE');
    $this->assertNotNull($unknown);
    $this->assertSame(IndicatorLookupFailure::ApiError, $unknown->failure);
    $this->assertNull($unknown->metadata);
    $this->assertStringContainsString('120', $unknown->message, 'The API\'s own message is kept.');
    $this->assertTrue($result->get('SP.POP.TOTL')?->isFound());
    $this->assertSame(['NOT.A.CODE', 'SP.POP.TOTL'], array_map(static fn ($entry): string => $entry->requested, $result->entries), 'The order of the request is kept.');
    $this->assertCount(1, $result->failed());
    $this->assertCount(1, $result->found());
    $this->assertSame(0, $this->answersLeft());
  }

  /**
   * Tests that a code that cannot be requested sends nothing.
   */
  public function testAnInvalidIndicatorCodeSendsNothing(): void {
    $result = $this->lookup([])->indicators(['bad code', '../etc']);

    $this->assertSame(IndicatorLookupFailure::Invalid, $result->get('bad code')?->failure);
    $this->assertSame(IndicatorLookupFailure::Invalid, $result->get('../etc')?->failure);
    $this->assertSame(0, $result->diagnostics->requests);
    $this->assertNull($result->diagnostics->provenance);
  }

  /**
   * Tests that a repeated code is looked up once.
   */
  public function testRepeatedIndicatorCodeIsLookedUpOnce(): void {
    $lookup = $this->lookup([self::answer('indicator-population.json'), self::answer('indicator-population.json')]);

    $result = $lookup->indicators(['SP.POP.TOTL', 'SP.POP.TOTL']);

    $this->assertCount(1, $result->entries);
    $this->assertSame(1, $result->diagnostics->requests);
    $this->assertSame(1, $this->answersLeft());
    $this->assertContains('1 repeated codes were looked up once.', $result->diagnostics->warnings);
  }

  /**
   * Tests that the same indicator twice in one answer is kept once.
   */
  public function testIdenticalIndicatorRecordsAreKeptOnce(): void {
    $result = $this->lookup([self::answer('indicators-duplicate.json')])->indicators(['SP.POP.TOTL']);

    $entry = $result->get('SP.POP.TOTL');
    $this->assertTrue($entry?->isFound());
    $this->assertSame(['The API sent the indicator SP.POP.TOTL 2 times with identical details. It was kept once.'], $entry->warnings);
    $this->assertSame(2, $result->diagnostics->recordsReceived);
  }

  /**
   * Tests that different descriptions of one code are a conflict.
   */
  public function testConflictingIndicatorRecordsAreNotUsed(): void {
    $other = self::populationRecord();
    $other['name'] = 'Population, total (revised)';
    $lookup = $this->lookup([self::page(self::indicatorHeader(1, 1, 2), [self::populationRecord(), $other])]);

    $result = $lookup->indicators(['SP.POP.TOTL']);

    $entry = $result->get('SP.POP.TOTL');
    $this->assertNotNull($entry);
    $this->assertSame(IndicatorLookupFailure::Conflict, $entry->failure);
    $this->assertNull($entry->metadata, 'Neither description is used.');
    $this->assertStringContainsString('2 different descriptions', $entry->message);
  }

  /**
   * Tests that an indicator with another code than the one asked for is unused.
   */
  public function testAnIndicatorWithAnotherCodeIsNotUsed(): void {
    $other = self::populationRecord();
    $other['id'] = 'sp.pop.totl';
    $lookup = $this->lookup([self::page(self::indicatorHeader(), [$other])]);

    $result = $lookup->indicators(['SP.POP.TOTL']);

    $entry = $result->get('SP.POP.TOTL');
    $this->assertNotNull($entry);
    $this->assertSame(IndicatorLookupFailure::NotReturned, $entry->failure);
    $this->assertNull($entry->metadata);
    $this->assertStringContainsString('sp.pop.totl', $entry->message);
    $this->assertStringContainsString('not the same code', $entry->message);
  }

  /**
   * Tests that an empty answer for an indicator is reported.
   */
  public function testAnEmptyIndicatorAnswerIsReported(): void {
    $result = $this->lookup([self::answer('areas-empty.json')])->indicators(['SP.POP.TOTL']);

    $entry = $result->get('SP.POP.TOTL');
    $this->assertSame(IndicatorLookupFailure::NotReturned, $entry?->failure);
    $this->assertStringContainsString('returned no indicator', $entry->message);
  }

  /**
   * Tests that the pages of an indicator answer are all read.
   */
  public function testAllPagesOfAnIndicatorAnswerAreRead(): void {
    $second = self::populationRecord();
    $second['id'] = 'NY.GDP.MKTP.CD';
    $second['name'] = 'GDP (current US$)';
    $lookup = $this->lookup([
      self::page(self::indicatorHeader(1, 2, 2), [self::populationRecord()]),
      self::page(self::indicatorHeader(2, 2, 2), [$second]),
    ]);

    $result = $lookup->indicators(['SP.POP.TOTL']);

    $this->assertSame([
      'https://api.worldbank.org/v2/indicator/SP.POP.TOTL?format=json&page=1',
      'https://api.worldbank.org/v2/indicator/SP.POP.TOTL?format=json&page=2',
    ], $result->diagnostics->urls);
    $this->assertSame(2, $result->diagnostics->recordsReceived);
    $entry = $result->get('SP.POP.TOTL');
    $this->assertTrue($entry?->isFound());
    $this->assertSame(['The answer also held other indicators (NY.GDP.MKTP.CD). They were not asked for and were ignored.'], $entry->warnings);
    $this->assertSame(0, $this->answersLeft());
  }

  /**
   * Tests that a failure to reach the API stops the lookup and is not retried.
   */
  public function testTransportFailureStopsTheIndicatorLookup(): void {
    $lookup = $this->lookup([
      self::answer('indicator-population.json'),
      new Response(503),
      self::answer('indicator-population.json'),
    ]);

    try {
      $lookup->indicators(['SP.POP.TOTL', 'NY.GDP.MKTP.CD', 'SP.DYN.LE00.IN']);
      $this->fail('The failure was not reported.');
    }
    catch (TransportException $e) {
      $this->assertSame(503, $e->statusCode);
    }
    $this->assertSame(1, $this->answersLeft(), 'No retry, and nothing asked after the failure.');
  }

  /**
   * Tests that too many indicator codes are refused before anything is sent.
   */
  public function testTooManyIndicatorCodesAreRefused(): void {
    $codes = [];
    for ($i = 0; $i <= MetadataLookup::MAX_INDICATORS; $i++) {
      $codes[] = "IND.$i";
    }
    $lookup = $this->lookup([]);

    $this->expectException(InvalidRequestException::class);
    $lookup->indicators($codes);
  }

  /**
   * Tests that no codes mean no requests and an empty, complete result.
   */
  public function testNoIndicatorCodesNoRequests(): void {
    $result = $this->lookup([])->indicators([]);

    $this->assertSame([], $result->entries);
    $this->assertTrue($result->isComplete());
    $this->assertSame(0, $result->diagnostics->requests);
  }

}
