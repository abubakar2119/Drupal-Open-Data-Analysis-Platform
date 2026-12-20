<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_worldbank\WorldBank\Client;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;

/**
 * Fetches what the World Bank says about areas and indicators.
 *
 * This is the only part of the lookup that uses the network. It returns data
 * and stores nothing: matching it to entities is the job of ReferenceMapper,
 * and creating entities is a later step.
 *
 * What it promises:
 * - It reads every page of an answer, so a list is never silently cut short.
 *   The pages must agree with each other and add up to the announced total, or
 *   the lookup fails: an incomplete areas list would make a real area look
 *   unknown.
 * - It never asks for a page past the last, and never for more than MAX_PAGES.
 *   An answer that announces more than the limits is refused before it is read.
 * - It does not retry. A request that fails is not repeated: whether and when
 *   to try again is for the caller, who knows how many attempts were made.
 *
 * How it fails:
 * - The whole areas list is needed or nothing is, so any failure of any page is
 *   thrown, as the Client threw it.
 * - Indicator codes are independent, so an answer that cannot be used for one
 *   code (for example the error the API sends for an unknown code) is reported
 *   for that code and the next code is looked up. A failure to reach the API is
 *   thrown, because the next code would fail too and a half-finished lookup
 *   must not look finished.
 */
final class MetadataLookup {

  /**
   * How many areas one request asks for. The whole list is about 300 areas.
   */
  public const AREAS_PER_PAGE = 400;

  /**
   * The most pages one lookup reads.
   */
  public const MAX_PAGES = 50;

  /**
   * The most areas one lookup accepts. The list has about 300.
   */
  public const MAX_AREAS = 5000;

  /**
   * The most records accepted for one indicator code. The API sends one.
   */
  public const MAX_RECORDS_PER_INDICATOR = 100;

  /**
   * The most indicator codes one lookup takes.
   */
  public const MAX_INDICATORS = UrlBuilder::MAX_INDICATORS;

  /**
   * Constructs the lookup.
   *
   * @param \Drupal\oda_worldbank\WorldBank\UrlBuilder $urlBuilder
   *   Makes the addresses.
   * @param \Drupal\oda_worldbank\WorldBank\Client $client
   *   Sends the requests.
   * @param \Drupal\oda_worldbank\WorldBank\Normalizer $normalizer
   *   Reads the answers.
   */
  public function __construct(
    private readonly UrlBuilder $urlBuilder,
    private readonly Client $client,
    private readonly Normalizer $normalizer,
  ) {}

  /**
   * Fetches the whole areas list.
   *
   * @param int $perPage
   *   How many areas to ask for in one request.
   *
   * @return \Drupal\oda_worldbank\Lookup\AreaDirectory
   *   Every area, indexed. It is empty, with a warning, when the API has none.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If the page size is not acceptable. Nothing was sent.
   * @throws \Drupal\oda_core\Exception\TransportException
   *   If the API could not be reached or answered with an HTTP error.
   * @throws \Drupal\oda_core\Exception\InvalidResponseException
   *   If an answer cannot be used, or the pages do not add up.
   */
  public function areas(int $perPage = self::AREAS_PER_PAGE): AreaDirectory {
    $pages = $this->fetchPages(
      static fn (int $page): DataRequest => DataRequest::areas([], $page, $perPage),
      DataKind::Areas,
      $this->normalizer->areaMetadata(...),
      self::MAX_AREAS,
    );

    return new AreaDirectory($pages->records, new LookupDiagnostics(
      $pages->first->provenance,
      count($pages->urls),
      count($pages->records),
      $pages->first->pagination->total,
      $pages->urls,
      $pages->warnings,
    ));
  }

  /**
   * Fetches the metadata of indicators, one request for each code.
   *
   * The API documents one code for each request, so that is what is sent.
   *
   * @param array<string> $codes
   *   The indicator codes. A repeated code is looked up once.
   *
   * @return \Drupal\oda_worldbank\Lookup\IndicatorLookupResult
   *   One entry for each different code, found or failed with a reason.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If there are more codes than MAX_INDICATORS. Nothing was sent.
   * @throws \Drupal\oda_core\Exception\TransportException
   *   If the API could not be reached or answered with an HTTP error.
   */
  public function indicators(array $codes): IndicatorLookupResult {
    $unique = array_values(array_unique($codes));
    if (count($unique) > self::MAX_INDICATORS) {
      throw new InvalidRequestException([sprintf('At most %d indicators can be looked up at once, but %d were asked for.', self::MAX_INDICATORS, count($unique))]);
    }

    $entries = [];
    $urls = [];
    $warnings = [];
    $received = 0;
    $provenance = NULL;

    if (count($unique) < count($codes)) {
      $warnings[] = sprintf('%d repeated codes were looked up once.', count($codes) - count($unique));
    }

    foreach ($unique as $code) {
      $problems = $this->urlBuilder->validate(DataRequest::indicators([$code]));
      if ($problems !== []) {
        $entries[] = IndicatorLookupEntry::failed($code, IndicatorLookupFailure::Invalid, implode(' ', $problems));
        continue;
      }

      try {
        $pages = $this->fetchPages(
          static fn (int $page): DataRequest => DataRequest::indicators([$code], $page),
          DataKind::Indicators,
          $this->normalizer->indicatorMetadata(...),
          self::MAX_RECORDS_PER_INDICATOR,
        );
      }
      catch (InvalidResponseException $e) {
        // The API answered, but not with a usable description. An unknown code
        // is answered like this.
        $entries[] = IndicatorLookupEntry::failed($code, IndicatorLookupFailure::ApiError, $e->getMessage());
        continue;
      }

      $provenance ??= $pages->first->provenance;
      array_push($urls, ...$pages->urls);
      $received += count($pages->records);
      array_push($warnings, ...$pages->warnings);
      $entries[] = $this->entryFor($code, $pages->records);
    }

    return new IndicatorLookupResult($entries, new LookupDiagnostics(
      $provenance,
      count($urls),
      $received,
      NULL,
      $urls,
      array_values(array_unique($warnings)),
    ));
  }

  /**
   * Decides what the records of an answer say about the requested code.
   *
   * @param string $code
   *   The code that was asked for.
   * @param list<\Drupal\oda_worldbank\Lookup\IndicatorMetadata> $records
   *   Every record of the answer.
   */
  private function entryFor(string $code, array $records): IndicatorLookupEntry {
    $exact = [];
    $others = [];
    foreach ($records as $record) {
      if ($record->code === $code) {
        $exact[] = $record;
      }
      else {
        $others[$record->code] = TRUE;
      }
    }
    $other_codes = array_map('strval', array_keys($others));

    if ($exact === []) {
      return IndicatorLookupEntry::failed($code, IndicatorLookupFailure::NotReturned, $other_codes === []
        ? sprintf('The API returned no indicator for the code %s.', $code)
        : sprintf('The API returned no indicator with the code %s. It returned %s, which is not the same code, so it was not used.', $code, implode(', ', $other_codes)));
    }

    // Records that say exactly the same are one record that came twice.
    $distinct = [$exact[0]];
    foreach (array_slice($exact, 1) as $record) {
      $known = FALSE;
      foreach ($distinct as $seen) {
        $known = $known || $seen->sameAs($record);
      }
      if (!$known) {
        $distinct[] = $record;
      }
    }
    if (count($distinct) > 1) {
      return IndicatorLookupEntry::failed($code, IndicatorLookupFailure::Conflict, sprintf('The API sent %d different descriptions of the indicator %s. None was used, because choosing one would be a guess.', count($distinct), $code));
    }

    $warnings = [];
    if (count($exact) > 1) {
      $warnings[] = sprintf('The API sent the indicator %s %d times with identical details. It was kept once.', $code, count($exact));
    }
    if ($other_codes !== []) {
      $warnings[] = sprintf('The answer also held other indicators (%s). They were not asked for and were ignored.', implode(', ', $other_codes));
    }
    return IndicatorLookupEntry::found($code, $distinct[0], $warnings);
  }

  /**
   * Reads every page of a request and joins the records.
   *
   * @param \Closure(int): \Drupal\oda_core\Model\DataRequest $request
   *   Makes the request for a page number.
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   The kind of data the answers hold.
   * @param \Closure(\Drupal\oda_core\Model\RawResponse): list<T> $read
   *   Reads the records of one answer.
   * @param int $maxRecords
   *   The most records that are accepted in all.
   *
   * @return \Drupal\oda_worldbank\Lookup\FetchedPages<T>
   *   The joined pages.
   *
   * @throws \Drupal\oda_core\Exception\InvalidResponseException
   *   If an answer cannot be used, the pages do not agree, a limit would be
   *   passed or the records do not add up to the announced total.
   *
   * @template T of object
   */
  private function fetchPages(\Closure $request, DataKind $kind, \Closure $read, int $maxRecords): FetchedPages {
    $records = [];
    $urls = [];
    $warnings = [];
    $first = NULL;
    $page = 1;

    do {
      $url = $this->urlBuilder->build($request($page));
      $raw = $this->client->request($url, $kind);
      $result = $this->normalizer->normalize($raw);
      $header = $result->pagination;
      $urls[] = $url;

      if ($first === NULL) {
        $first = $result;
        if ($header->total > $maxRecords) {
          throw new InvalidResponseException(sprintf('The API announces %d records, more than the %d this lookup accepts. Nothing was read.', $header->total, $maxRecords));
        }
        if ($header->pages > self::MAX_PAGES) {
          throw new InvalidResponseException(sprintf('The API announces %d pages, more than the %d this lookup reads. Nothing was read.', $header->pages, self::MAX_PAGES));
        }
      }
      elseif ($header->pages !== $first->pagination->pages || $header->total !== $first->pagination->total) {
        throw new InvalidResponseException(sprintf('Page %d announces %d pages and %d records, but page 1 announced %d pages and %d records. The list changed while it was being read, so it cannot be used.', $page, $header->pages, $header->total, $first->pagination->pages, $first->pagination->total));
      }
      if ($header->total > 0 && $header->page !== $page) {
        throw new InvalidResponseException(sprintf('Page %d was requested, but the answer says it is page %d.', $page, $header->page));
      }

      foreach ($result->warnings as $warning) {
        $warnings[$warning] = $warning;
      }
      array_push($records, ...$read($raw));
      $page++;
    } while ($header->hasNextPage());

    $total = $first->pagination->total;
    if (count($records) !== $total) {
      throw new InvalidResponseException(sprintf('The API announced %d records, but %d came in %d pages. The list is incomplete, so it cannot be used.', $total, count($records), count($urls)));
    }

    return new FetchedPages($records, $first, $urls, array_values($warnings));
  }

}
