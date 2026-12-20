<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\WorldBank;

use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\ValidationResult;

/**
 * Checks that a decoded World Bank response is what the API documents.
 *
 * It only looks. It never changes the data and never turns a problem into an
 * empty result: a valid response with no records and a broken response are
 * kept apart. Everything it finds is reported, not only the first problem.
 *
 * A response has two parts: a paging header and a list of records. When the API
 * refuses a request, it still answers with HTTP 200 and a body that holds an
 * error message instead. That is detected here, because the HTTP status alone
 * does not show it.
 *
 * Errors mean the response cannot be used. Warnings mean it can be used, but
 * something that would be nice to have is missing.
 *
 * The limits below are the sizes of the matching oda_core fields. A value that
 * would not fit is refused here, with a clear message, instead of failing later
 * when it is stored.
 */
final class Validator {

  /**
   * The longest area name the Area entity can store.
   */
  public const MAX_AREA_NAME = 255;

  /**
   * The longest indicator name the Indicator entity can store.
   */
  public const MAX_INDICATOR_NAME = 512;

  /**
   * The longest indicator source text the Indicator entity can store.
   */
  public const MAX_INDICATOR_SOURCE = 255;

  /**
   * The longest observation status the Observation entity can store.
   */
  public const MAX_STATUS = 32;

  /**
   * Checks a decoded response.
   *
   * @param mixed $decoded
   *   The response body after JSON decoding.
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   The kind of data the response is supposed to hold.
   *
   * @return \Drupal\oda_core\Model\ValidationResult
   *   The findings. Use isValid() to see whether the response can be used.
   */
  public function validate(mixed $decoded, DataKind $kind): ValidationResult {
    $result = new ValidationResult();

    if ($decoded === NULL || $decoded === [] || $decoded === '') {
      $result->addError('$', 'The response is empty.');
      return $result;
    }

    if (!is_array($decoded)) {
      $result->addError('$', sprintf('The response is %s, but the API sends a list.', get_debug_type($decoded)));
      return $result;
    }

    if ($this->reportApiError($decoded, $result)) {
      return $result;
    }

    if (!array_is_list($decoded) || count($decoded) !== 2) {
      $result->addError('$', 'The response is not a paging header followed by a list of records, which is the structure the API documents.');
      return $result;
    }

    [$header, $records] = $decoded;
    $total = $this->validateHeader($header, $kind, $result);

    if ($records === NULL || $records === []) {
      // A valid empty result: the header says there is nothing, and there is
      // nothing. A header that promises records is a broken response.
      if ($total !== NULL && $total > 0) {
        $result->addError('[1]', sprintf('The header announces %d records, but the response holds none.', $total));
      }
      return $result;
    }

    if (!is_array($records) || !array_is_list($records)) {
      $result->addError('[1]', 'The records are not a list.');
      return $result;
    }

    if ($total !== NULL && $total < count($records)) {
      $result->addError('[0].total', sprintf('The header announces %d records, but this page holds %d.', $total, count($records)));
    }

    foreach ($records as $index => $record) {
      $path = '[1][' . $index . ']';
      if (!is_array($record) || array_is_list($record)) {
        $result->addError($path, 'The record is not an object.');
        continue;
      }
      match ($kind) {
        DataKind::Observations => $this->validateObservation($record, $path, $result),
        DataKind::Areas => $this->validateArea($record, $path, $result),
        DataKind::Indicators => $this->validateIndicator($record, $path, $result),
      };
    }

    return $result;
  }

  /**
   * Reports an error message sent in place of data.
   *
   * @param array<mixed> $decoded
   *   The decoded response.
   * @param \Drupal\oda_core\Model\ValidationResult $result
   *   Where to record the findings.
   *
   * @return bool
   *   TRUE when the response was an API error.
   */
  private function reportApiError(array $decoded, ValidationResult $result): bool {
    // The documented shape is a list holding one object with a "message" list.
    $holder = array_is_list($decoded) ? ($decoded[0] ?? NULL) : $decoded;
    $prefix = array_is_list($decoded) ? '[0]' : '$';

    if (!is_array($holder) || !isset($holder['message'])) {
      return FALSE;
    }
    if (array_is_list($decoded) && count($decoded) !== 1) {
      return FALSE;
    }

    $messages = $holder['message'];
    if (!is_array($messages) || $messages === []) {
      $result->addError($prefix . '.message', 'The API sent an error message, but it could not be read.');
      return TRUE;
    }

    foreach (array_values($messages) as $i => $message) {
      $path = $prefix . '.message[' . $i . ']';
      if (!is_array($message)) {
        $result->addError($path, 'The API sent an error message, but it could not be read.');
        continue;
      }
      $result->addError($path, sprintf(
        'The API reported error %s (%s): %s',
        $this->text($message['id'] ?? NULL, 'unknown'),
        $this->text($message['key'] ?? NULL, 'no title'),
        $this->text($message['value'] ?? NULL, 'no description'),
      ));
    }
    return TRUE;
  }

  /**
   * Checks the paging header.
   *
   * @param mixed $header
   *   The first element of the response.
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   The kind of data.
   * @param \Drupal\oda_core\Model\ValidationResult $result
   *   Where to record the findings.
   *
   * @return int|null
   *   The announced total, or NULL when it cannot be read.
   */
  private function validateHeader(mixed $header, DataKind $kind, ValidationResult $result): ?int {
    if (!is_array($header) || array_is_list($header)) {
      $result->addError('[0]', 'The paging header is missing or is not an object.');
      return NULL;
    }

    $numbers = [];
    foreach (['page', 'pages', 'per_page', 'total'] as $name) {
      // The API sends "per_page" as a number in data responses and as text in
      // metadata responses, so both forms are accepted.
      $number = $this->wholeNumber($header[$name] ?? NULL);
      if ($number === NULL) {
        $result->addError('[0].' . $name, sprintf('The paging header has no usable "%s". It must be a whole number, but it is %s.', $name, array_key_exists($name, $header) ? $this->describe($header[$name]) : 'missing'));
      }
      $numbers[$name] = $number;
    }

    if ($numbers['page'] !== NULL && $numbers['pages'] !== NULL && $numbers['total'] !== NULL && $numbers['total'] > 0 && ($numbers['page'] < 1 || $numbers['page'] > $numbers['pages'])) {
      $result->addError('[0].page', sprintf('Page %d is outside the %d pages the header announces.', $numbers['page'], $numbers['pages']));
    }

    // "sourceid" is NULL when several indicators were requested together, so
    // NULL is normal. Only a value that is not a plain ID is a problem.
    $source = $header['sourceid'] ?? NULL;
    if ($source !== NULL && !is_string($source) && !is_int($source)) {
      $result->addError('[0].sourceid', 'The source ID must be text or a number.');
    }

    // An empty result has no date either: the API sends NULL for it, as seen
    // in a live request, so the warning is only for answers that have data.
    if ($kind === DataKind::Observations && $numbers['total'] !== NULL && $numbers['total'] > 0) {
      $updated = $header['lastupdated'] ?? NULL;
      if (!is_string($updated) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $updated) !== 1) {
        $result->addWarning('[0].lastupdated', 'The header does not say when the source was last updated.');
      }
    }

    return $numbers['total'];
  }

  /**
   * Checks one observation record.
   *
   * @param array<mixed> $record
   *   The record.
   * @param string $path
   *   Where the record is, for messages.
   * @param \Drupal\oda_core\Model\ValidationResult $result
   *   Where to record the findings.
   */
  private function validateObservation(array $record, string $path, ValidationResult $result): void {
    $indicator = $record['indicator'] ?? NULL;
    if (!is_array($indicator) || !is_string($indicator['id'] ?? NULL) || preg_match(UrlBuilder::INDICATOR_PATTERN, $indicator['id']) !== 1) {
      $result->addError($path . '.indicator.id', 'The record has no valid indicator code.');
    }
    elseif (!$this->isNonEmptyText($indicator['value'] ?? NULL)) {
      $result->addWarning($path . '.indicator.value', sprintf('The indicator "%s" has no name.', $indicator['id']));
    }

    $country = $record['country'] ?? NULL;
    if (!is_array($country) || !is_string($country['id'] ?? NULL) || preg_match(UrlBuilder::AREA_PATTERN, $country['id']) !== 1) {
      $result->addError($path . '.country.id', 'The record has no valid area identifier.');
    }
    elseif (!$this->isNonEmptyText($country['value'] ?? NULL)) {
      $result->addWarning($path . '.country.value', sprintf('The area "%s" has no name.', $country['id']));
    }

    // An empty 3-letter code is allowed here on purpose. The API sends it for
    // the income groups, such as "High income". The normalizer reports the
    // observations it has to leave out, once, instead of once per record.
    $iso3 = $record['countryiso3code'] ?? NULL;
    if (!is_string($iso3) || ($iso3 !== '' && preg_match('/^[A-Z0-9]{3}$/', $iso3) !== 1)) {
      $result->addError($path . '.countryiso3code', 'The record has no valid 3-letter area code (it may be empty, but it must be present).');
    }

    $date = $record['date'] ?? NULL;
    if (!is_string($date) || preg_match(UrlBuilder::PERIOD_PATTERN, $date) !== 1) {
      $result->addError($path . '.date', sprintf('The observation period is not valid: %s. Expected a year, a quarter such as "2022Q1", or a month such as "2022M01".', $this->describe($date)));
    }

    // NULL means "no data" and is valid. A number is valid. Nothing else is:
    // text that looks like a number is not guessed at.
    $value = $record['value'] ?? NULL;
    if ($value !== NULL && !(is_int($value) || (is_float($value) && is_finite($value)))) {
      $result->addError($path . '.value', sprintf('The value must be a number or null, but it is %s.', $this->describe($value)));
    }

    // A missing status means "no flag". A status that is present must be text.
    $status = $record['obs_status'] ?? NULL;
    if ($status !== NULL && (!is_string($status) || mb_strlen(trim($status)) > self::MAX_STATUS)) {
      $result->addError($path . '.obs_status', sprintf('The observation status must be text of at most %d characters.', self::MAX_STATUS));
    }
  }

  /**
   * Checks one area record from a request for areas.
   *
   * @param array<mixed> $record
   *   The record.
   * @param string $path
   *   Where the record is, for messages.
   * @param \Drupal\oda_core\Model\ValidationResult $result
   *   Where to record the findings.
   */
  private function validateArea(array $record, string $path, ValidationResult $result): void {
    $code = $record['id'] ?? NULL;
    if (!is_string($code) || preg_match(UrlBuilder::AREA_PATTERN, $code) !== 1) {
      $result->addError($path . '.id', 'The record has no valid area code.');
      $label = $path;
    }
    else {
      $label = $code;
    }

    $name = $record['name'] ?? NULL;
    if (!$this->isNonEmptyText($name)) {
      $result->addError($path . '.name', sprintf('The area %s has no name.', $label));
    }
    elseif (mb_strlen(trim($name)) > self::MAX_AREA_NAME) {
      $result->addError($path . '.name', sprintf('The name of area %s is longer than %d characters.', $label, self::MAX_AREA_NAME));
    }

    // The region is the only thing that says whether an area is a country or
    // an aggregate. Without it the type stays unknown, which is reported.
    $region = $record['region'] ?? NULL;
    if ($region === NULL) {
      $result->addWarning($path . '.region', sprintf('The area %s has no region, so it cannot be told whether it is a country or an aggregate.', $label));
    }
    elseif (!is_array($region) || array_is_list($region)) {
      $result->addError($path . '.region', sprintf('The region of area %s is malformed.', $label));
    }
    elseif (!$this->isNonEmptyText($region['id'] ?? NULL)) {
      $result->addWarning($path . '.region.id', sprintf('The area %s has no region code, so it cannot be told whether it is a country or an aggregate.', $label));
    }
    if (is_array($region) && !array_is_list($region)) {
      $this->validateClassificationMembers($region, $path . '.region', sprintf('The region of area %s', $label), $result);
    }

    // The 2-letter code is the only link between a data response and the areas
    // list for the areas that data responses give no 3-letter code (the income
    // groups), so a malformed one is an error and a missing one is reported.
    $iso2 = $record['iso2Code'] ?? NULL;
    if ($iso2 === NULL || $iso2 === '') {
      $result->addWarning($path . '.iso2Code', sprintf('The area %s has no 2-letter code.', $label));
    }
    elseif (!is_string($iso2) || preg_match('/^[A-Z0-9]{2}$/', $iso2) !== 1) {
      $result->addError($path . '.iso2Code', sprintf('The 2-letter code of area %s is not valid: %s.', $label, $this->describe($iso2)));
    }

    // The income level is optional. When it is there, it must be an object.
    $level = $record['incomeLevel'] ?? NULL;
    if ($level !== NULL) {
      if (!is_array($level) || array_is_list($level)) {
        $result->addError($path . '.incomeLevel', sprintf('The income level of area %s is malformed.', $label));
      }
      else {
        $this->validateClassificationMembers($level, $path . '.incomeLevel', sprintf('The income level of area %s', $label), $result);
      }
    }
  }

  /**
   * Checks the parts of a region or an income level.
   *
   * The parts are optional. Anything that is there but is not text is ignored
   * when the data is used, so it is reported here.
   *
   * @param array<mixed> $classification
   *   The region or income level.
   * @param string $path
   *   Where it is, for messages.
   * @param string $what
   *   What it is, in a sentence start, for messages.
   * @param \Drupal\oda_core\Model\ValidationResult $result
   *   Where to record the findings.
   */
  private function validateClassificationMembers(array $classification, string $path, string $what, ValidationResult $result): void {
    foreach (['id', 'iso2code', 'value'] as $member) {
      $value = $classification[$member] ?? NULL;
      if ($value !== NULL && !is_string($value) && !is_int($value)) {
        $result->addWarning($path . '.' . $member, sprintf('%s has a "%s" that is not text. It is ignored.', $what, $member));
      }
    }
  }

  /**
   * Checks one indicator record from a request for indicators.
   *
   * @param array<mixed> $record
   *   The record.
   * @param string $path
   *   Where the record is, for messages.
   * @param \Drupal\oda_core\Model\ValidationResult $result
   *   Where to record the findings.
   */
  private function validateIndicator(array $record, string $path, ValidationResult $result): void {
    $code = $record['id'] ?? NULL;
    if (!is_string($code) || preg_match(UrlBuilder::INDICATOR_PATTERN, $code) !== 1) {
      $result->addError($path . '.id', 'The record has no valid indicator code.');
      $label = $path;
    }
    else {
      $label = $code;
    }

    $name = $record['name'] ?? NULL;
    if (!$this->isNonEmptyText($name)) {
      $result->addError($path . '.name', sprintf('The indicator %s has no name.', $label));
    }
    elseif (mb_strlen(trim($name)) > self::MAX_INDICATOR_NAME) {
      $result->addError($path . '.name', sprintf('The name of indicator %s is longer than %d characters.', $label, self::MAX_INDICATOR_NAME));
    }

    $source = $record['source'] ?? NULL;
    if ($source === NULL) {
      $result->addWarning($path . '.source', sprintf('The indicator %s has no source information.', $label));
    }
    elseif (!is_array($source) || array_is_list($source)) {
      $result->addError($path . '.source', sprintf('The source of indicator %s is malformed.', $label));
    }
    elseif (!$this->isNonEmptyText($source['value'] ?? NULL)) {
      $result->addWarning($path . '.source.value', sprintf('The indicator %s has no source name.', $label));
    }
    elseif (mb_strlen(trim($source['value'])) > self::MAX_INDICATOR_SOURCE) {
      $result->addError($path . '.source.value', sprintf('The source name of indicator %s is longer than %d characters.', $label, self::MAX_INDICATOR_SOURCE));
    }
    // The source ID is optional. One that is there but is not a plain ID is
    // ignored when the data is used, so it is reported.
    if (is_array($source) && !array_is_list($source)) {
      $source_id = $source['id'] ?? NULL;
      if ($source_id !== NULL && !is_string($source_id) && !is_int($source_id)) {
        $result->addWarning($path . '.source.id', sprintf('The source ID of indicator %s is not text or a number. It is ignored.', $label));
      }
    }
    $organization = $record['sourceOrganization'] ?? NULL;
    if ($organization !== NULL && !is_string($organization)) {
      $result->addWarning($path . '.sourceOrganization', sprintf('The source attribution of indicator %s is not text. It is ignored.', $label));
    }

    $note = $record['sourceNote'] ?? NULL;
    if ($note !== NULL && !is_string($note)) {
      $result->addError($path . '.sourceNote', sprintf('The description of indicator %s must be text.', $label));
    }
    elseif (!$this->isNonEmptyText($note)) {
      $result->addWarning($path . '.sourceNote', sprintf('The indicator %s has no description.', $label));
    }
  }

  /**
   * Reads a whole number that may be sent as a number or as text.
   *
   * @return int|null
   *   The number, or NULL when the value is neither.
   */
  private function wholeNumber(mixed $value): ?int {
    if (is_int($value)) {
      return $value >= 0 ? $value : NULL;
    }
    if (is_string($value) && preg_match('/^\d{1,9}$/', $value) === 1) {
      return (int) $value;
    }
    return NULL;
  }

  /**
   * Tells whether a value is text with something in it.
   *
   * @phpstan-assert-if-true non-empty-string $value
   */
  private function isNonEmptyText(mixed $value): bool {
    return is_string($value) && trim($value) !== '';
  }

  /**
   * Returns a value as short text for a message.
   */
  private function text(mixed $value, string $fallback): string {
    if (is_string($value) || is_int($value)) {
      $text = trim((string) $value);
      return $text === '' ? $fallback : $this->clip($text);
    }
    return $fallback;
  }

  /**
   * Describes a value for a message without printing all of it.
   */
  private function describe(mixed $value): string {
    return match (TRUE) {
      $value === NULL => 'null',
      is_string($value) => '"' . $this->clip($value) . '"',
      is_int($value), is_float($value) => (string) $value,
      is_bool($value) => $value ? 'true' : 'false',
      default => 'a ' . get_debug_type($value),
    };
  }

  /**
   * Cuts long text and replaces characters that are not printable.
   */
  private function clip(string $text): string {
    $clean = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    return strlen($clean) > 60 ? substr($clean, 0, 60) . '...' : $clean;
  }

}
