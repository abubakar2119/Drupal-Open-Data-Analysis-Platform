<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Support;

use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\Pagination;
use Drupal\oda_core\Model\Provenance;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_core\Model\ValidationResult;

/**
 * Builds the answers a provider gives, for the tests of the importer.
 *
 * None of this is any one source's shape: it is the neutral contract of
 * oda_core, which is all the importer sees.
 */
final class ProviderAnswers {

  /**
   * A fixed time, so that a test can compare what was stored.
   */
  public const FETCHED_AT = 1797600000;

  /**
   * Returns a response as fetch() would, which carries no rows of its own.
   *
   * The importer never reads a response itself: it hands it straight back to
   * the provider to be placed. So what is in it does not matter to these tests,
   * and the rows come from the result below.
   *
   * @param int $page
   *   The page this response is of.
   */
  public static function response(int $page = 1): RawResponse {
    return new RawResponse(
      DataKind::Observations,
      sprintf('test://answer?page=%d', $page),
      200,
      ['page' => $page],
      self::FETCHED_AT,
      0.5,
      new ValidationResult(),
    );
  }

  /**
   * Returns one observation row, in the shape every provider returns.
   *
   * @param string $indicator
   *   The indicator's code.
   * @param string $area
   *   The area's code, as the platform stores it.
   * @param string $period
   *   The period.
   * @param int|float|null $value
   *   The number the source sent, or NULL when it has none.
   * @param string $status
   *   The source's quality flag.
   *
   * @return array{indicator: string, area: string, period: string, value: int|float|null, obs_status: string, fetched: int}
   *   The row.
   */
  public static function row(string $indicator, string $area, string $period, int|float|null $value, string $status = ''): array {
    return [
      'indicator' => $indicator,
      'area' => $area,
      'period' => $period,
      'value' => $value,
      'obs_status' => $status,
      'fetched' => self::FETCHED_AT,
    ];
  }

  /**
   * Returns a normalized result that holds the given observations.
   *
   * @param list<array{indicator: string, area: string, period: string, value: int|float|null, obs_status: string, fetched: int}> $rows
   *   The rows.
   * @param int $page
   *   Which page this is.
   * @param int $pages
   *   How many pages there are.
   * @param int|null $total
   *   How many rows the source says the request holds. By default the number
   *   of rows given.
   * @param list<string> $warnings
   *   What the provider found odd.
   */
  public static function observations(array $rows, int $page = 1, int $pages = 1, ?int $total = NULL, array $warnings = []): NormalizedResult {
    return new NormalizedResult(
      DataKind::Observations,
      new Provenance('test', 'A provider that only tests use', NULL, NULL, NULL, 'test://answer', self::FETCHED_AT),
      new Pagination($page, $pages, max(1, count($rows)), $total ?? count($rows)),
      observations: $rows,
      warnings: $warnings,
    );
  }

  /**
   * Returns a result of the wrong kind, which an import must refuse.
   */
  public static function wrongKind(): NormalizedResult {
    return new NormalizedResult(
      DataKind::Areas,
      new Provenance('test', 'A provider that only tests use', NULL, NULL, NULL, 'test://answer', self::FETCHED_AT),
      new Pagination(1, 1, 1, 1),
      areas: [['code' => 'BRA', 'name' => 'Brazil', 'type' => 'country']],
    );
  }

}
