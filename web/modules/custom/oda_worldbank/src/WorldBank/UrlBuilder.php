<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\WorldBank;

use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;

/**
 * Builds World Bank API addresses from a request, and nothing else.
 *
 * It does not send anything. Sending is the job of Client. Keeping the two
 * apart means the addresses can be checked by tests without a network.
 *
 * Every piece that goes into an address is checked against a strict pattern
 * first, so text typed by a person can never change which server or which part
 * of the API is called. Anything that does not match is refused with a message,
 * not cleaned up and passed on.
 *
 * The address layout is described in the World Bank documentation:
 * - https://datahelpdesk.worldbank.org/knowledgebase/articles/898581
 * - https://datahelpdesk.worldbank.org/knowledgebase/articles/898590
 * - https://datahelpdesk.worldbank.org/knowledgebase/articles/898599
 *
 * Supported parameters: format (always "json"), date, source, page, per_page.
 * Other documented parameters (for example mrv, gapfill, frequency, footnote,
 * downloadformat and language prefixes) are not supported, because nothing in
 * the platform needs them yet.
 */
final class UrlBuilder {

  /**
   * The root of the version 2 API. Every address starts with this.
   */
  public const BASE_URL = 'https://api.worldbank.org/v2';

  /**
   * The only provider-specific option the API understands: a source ID.
   */
  public const OPTION_SOURCE = 'source';

  /**
   * The area keyword that means "every area" in a data request.
   */
  public const ALL_AREAS = 'all';

  /**
   * The most indicators one data request may name. Set by the API.
   */
  public const MAX_INDICATORS = 60;

  /**
   * The most characters allowed between two slashes. Set by the API.
   */
  public const MAX_SEGMENT_LENGTH = 1500;

  /**
   * The longest whole address the API accepts. Set by the API.
   */
  public const MAX_URL_LENGTH = 4000;

  /**
   * The most records one page may ask for.
   *
   * This is our own limit and not the API's: the API served 20,000 records in
   * one page when we tried. A limit keeps one response from filling memory.
   */
  public const MAX_PER_PAGE = 10000;

  /**
   * The highest page number accepted.
   */
  public const MAX_PAGE = 1000000;

  /**
   * An area code: two or three capital letters or digits, such as "BR", "BRA".
   *
   * The API accepts the 2-letter and the 3-letter form.
   */
  public const AREA_PATTERN = '/^[A-Z0-9]{2,3}$/';

  /**
   * An indicator code, such as "SP.POP.TOTL" or "1.0.HCount.1.90usd".
   *
   * Letters, digits, dot, underscore and hyphen, starting with a letter or
   * digit, at most 128 characters (the size of the oda_core field).
   */
  public const INDICATOR_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';

  /**
   * A period: a year, optionally followed by a quarter or a month.
   *
   * Examples: "2022", "2022Q1", "2022M01".
   */
  public const PERIOD_PATTERN = '/^\d{4}(?:Q[1-4]|M(?:0[1-9]|1[0-2]))?$/';

  /**
   * Builds the address for a request.
   *
   * @param \Drupal\oda_core\Model\DataRequest $request
   *   The request.
   *
   * @return string
   *   The full address, always asking for JSON.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If anything in the request is not acceptable.
   */
  public function build(DataRequest $request): string {
    $problems = $this->validate($request);
    if ($problems !== []) {
      throw new InvalidRequestException($problems);
    }

    $path = match ($request->kind) {
      DataKind::Observations => '/country/' . $this->join($request->areas) . '/indicator/' . $this->join($request->indicators),
      DataKind::Areas => $request->areas === [] ? '/country' : '/country/' . $this->join($request->areas),
      DataKind::Indicators => '/indicator/' . $this->join($request->indicators),
    };

    // The order is fixed, so the same request always gives the same address.
    $query = ['format=json'];
    if ($request->periodFrom !== NULL) {
      $date = rawurlencode($request->periodFrom);
      if ($request->periodTo !== NULL) {
        // The colon is legal in a query string and the API documents it
        // unencoded, so it is added after the parts are encoded.
        $date .= ':' . rawurlencode($request->periodTo);
      }
      $query[] = 'date=' . $date;
    }
    if (isset($request->options[self::OPTION_SOURCE])) {
      $query[] = 'source=' . rawurlencode((string) $request->options[self::OPTION_SOURCE]);
    }
    $query[] = 'page=' . $request->page;
    if ($request->perPage !== NULL) {
      $query[] = 'per_page=' . $request->perPage;
    }

    $url = self::BASE_URL . $path . '?' . implode('&', $query);
    if (strlen($url) > self::MAX_URL_LENGTH) {
      throw new InvalidRequestException([sprintf('The address would be %d characters long, but the API accepts at most %d.', strlen($url), self::MAX_URL_LENGTH)]);
    }
    return $url;
  }

  /**
   * Finds everything wrong with a request, without building anything.
   *
   * @param \Drupal\oda_core\Model\DataRequest $request
   *   The request.
   *
   * @return list<string>
   *   One sentence for each problem. Empty when the request is acceptable.
   */
  public function validate(DataRequest $request): array {
    $problems = [];

    if ($request->page < 1 || $request->page > self::MAX_PAGE) {
      $problems[] = sprintf('The page number must be between 1 and %d.', self::MAX_PAGE);
    }
    if ($request->perPage !== NULL && ($request->perPage < 1 || $request->perPage > self::MAX_PER_PAGE)) {
      $problems[] = sprintf('The page size must be between 1 and %d.', self::MAX_PER_PAGE);
    }

    $about_kind = match ($request->kind) {
      DataKind::Observations => $this->validateObservations($request),
      DataKind::Areas => $this->validateAreasRequest($request),
      DataKind::Indicators => $this->validateIndicatorsRequest($request),
    };

    return [...$problems, ...$this->validateOptions($request), ...$about_kind];
  }

  /**
   * Checks the provider-specific options.
   *
   * @return list<string>
   *   The problems.
   */
  private function validateOptions(DataRequest $request): array {
    $problems = [];
    foreach ($request->options as $name => $value) {
      if ($name !== self::OPTION_SOURCE) {
        $problems[] = sprintf('The option "%s" is not supported. The only option is "%s".', $name, self::OPTION_SOURCE);
        continue;
      }
      if ($request->kind === DataKind::Areas) {
        $problems[] = 'The "source" option does not apply to a request for areas.';
      }
      elseif (!(is_int($value) || ctype_digit($value)) || (int) $value < 1 || (int) $value > 9999) {
        $problems[] = 'The "source" option must be a whole number between 1 and 9999.';
      }
    }
    return $problems;
  }

  /**
   * Checks a request for measured values.
   *
   * @return list<string>
   *   The problems.
   */
  private function validateObservations(DataRequest $request): array {
    $problems = [];

    if ($request->areas === []) {
      $problems[] = 'At least one area code is required.';
    }
    elseif ($request->areas === [self::ALL_AREAS]) {
      // The documented keyword for every area. Valid only on its own.
    }
    else {
      $problems = [
        ...$problems,
        ...$this->validateCodes($request->areas, self::AREA_PATTERN, 'area', 'two or three capital letters or digits, such as "BRA", or "all" on its own'),
      ];
    }

    if ($request->indicators === []) {
      $problems[] = 'At least one indicator code is required.';
    }
    else {
      $problems = [
        ...$problems,
        ...$this->validateCodes($request->indicators, self::INDICATOR_PATTERN, 'indicator', 'letters, digits, dots, underscores and hyphens, such as "SP.POP.TOTL"'),
      ];
      if (count($request->indicators) > self::MAX_INDICATORS) {
        $problems[] = sprintf('At most %d indicators can be requested at once.', self::MAX_INDICATORS);
      }
      // The API documents that several indicators need the source to be named.
      if (count($request->indicators) > 1 && !isset($request->options[self::OPTION_SOURCE])) {
        $problems[] = 'Requesting more than one indicator needs the "source" option, for example 2 for World Development Indicators.';
      }
    }

    foreach (['area' => $request->areas, 'indicator' => $request->indicators] as $label => $codes) {
      if (strlen(implode(';', $codes)) > self::MAX_SEGMENT_LENGTH) {
        $problems[] = sprintf('The list of %s codes is longer than the %d characters the API accepts.', $label, self::MAX_SEGMENT_LENGTH);
      }
    }

    return [...$problems, ...$this->validatePeriods($request)];
  }

  /**
   * Checks a request for area descriptions.
   *
   * @return list<string>
   *   The problems.
   */
  private function validateAreasRequest(DataRequest $request): array {
    $problems = [];
    if ($request->indicators !== []) {
      $problems[] = 'A request for areas cannot name indicators.';
    }
    if ($request->periodFrom !== NULL || $request->periodTo !== NULL) {
      $problems[] = 'A request for areas cannot name a period.';
    }
    // An empty list asks for every area. The keyword "all" is not accepted
    // here: the plain list address is the documented way.
    $problems = [
      ...$problems,
      ...$this->validateCodes($request->areas, self::AREA_PATTERN, 'area', 'two or three capital letters or digits, such as "BRA"'),
    ];
    if (strlen(implode(';', $request->areas)) > self::MAX_SEGMENT_LENGTH) {
      $problems[] = sprintf('The list of area codes is longer than the %d characters the API accepts.', self::MAX_SEGMENT_LENGTH);
    }
    return $problems;
  }

  /**
   * Checks a request for indicator descriptions.
   *
   * @return list<string>
   *   The problems.
   */
  private function validateIndicatorsRequest(DataRequest $request): array {
    $problems = [];
    if ($request->areas !== []) {
      $problems[] = 'A request for indicators cannot name areas.';
    }
    if ($request->periodFrom !== NULL || $request->periodTo !== NULL) {
      $problems[] = 'A request for indicators cannot name a period.';
    }
    // The documentation shows one code per request. Several codes in one
    // address are not documented, so they are not offered.
    if (count($request->indicators) !== 1) {
      $problems[] = 'A request for indicators needs exactly one indicator code.';
    }
    return [
      ...$problems,
      ...$this->validateCodes($request->indicators, self::INDICATOR_PATTERN, 'indicator', 'letters, digits, dots, underscores and hyphens, such as "SP.POP.TOTL"'),
    ];
  }

  /**
   * Checks the period of a request.
   *
   * @return list<string>
   *   The problems.
   */
  private function validatePeriods(DataRequest $request): array {
    $from = $request->periodFrom;
    $to = $request->periodTo;
    if ($from === NULL && $to === NULL) {
      return [];
    }
    if ($from === NULL) {
      return ['A last period needs a first period too.'];
    }

    $problems = [];
    foreach (['first' => $from, 'last' => $to] as $label => $period) {
      if ($period !== NULL && preg_match(self::PERIOD_PATTERN, $period) !== 1) {
        $problems[] = sprintf('The %s period "%s" is not valid. Use a year such as "2022", a quarter such as "2022Q1", or a month such as "2022M01".', $label, $this->printable($period));
      }
    }
    if ($problems === [] && $to !== NULL) {
      if ($this->frequency($from) !== $this->frequency($to)) {
        $problems[] = 'The first and last period must use the same frequency (both years, both quarters or both months).';
      }
      elseif (strcmp($from, $to) > 0) {
        $problems[] = 'The first period must not be after the last period.';
      }
    }
    return $problems;
  }

  /**
   * Checks a list of codes against a pattern.
   *
   * @param array<mixed> $codes
   *   The codes.
   * @param string $pattern
   *   The pattern every code must match.
   * @param string $label
   *   What the codes are, for messages.
   * @param string $expected
   *   A description of the accepted form, for messages.
   *
   * @return list<string>
   *   The problems.
   */
  private function validateCodes(array $codes, string $pattern, string $label, string $expected): array {
    $problems = [];
    $seen = [];
    foreach ($codes as $code) {
      if (!is_string($code) || preg_match($pattern, $code) !== 1) {
        $problems[] = sprintf('The %s code "%s" is not valid. Use %s.', $label, is_string($code) ? $this->printable($code) : get_debug_type($code), $expected);
        continue;
      }
      if (isset($seen[$code])) {
        $problems[] = sprintf('The %s code "%s" is listed more than once.', $label, $code);
      }
      $seen[$code] = TRUE;
    }
    return $problems;
  }

  /**
   * Joins validated codes into one path segment.
   *
   * @param list<string> $codes
   *   Codes that already passed validation.
   */
  private function join(array $codes): string {
    return implode(';', array_map('rawurlencode', $codes));
  }

  /**
   * Returns the frequency of a valid period: year, quarter or month.
   */
  private function frequency(string $period): string {
    return match (TRUE) {
      str_contains($period, 'Q') => 'quarter',
      str_contains($period, 'M') => 'month',
      default => 'year',
    };
  }

  /**
   * Returns text that is safe to put in a message.
   *
   * Control characters and long input are cut so that a bad value cannot fill
   * a log line or a terminal.
   */
  private function printable(string $text): string {
    $clean = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    return strlen($clean) > 40 ? substr($clean, 0, 40) . '...' : $clean;
  }

}
