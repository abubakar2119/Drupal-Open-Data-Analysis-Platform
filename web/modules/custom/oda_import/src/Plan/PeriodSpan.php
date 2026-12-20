<?php

declare(strict_types=1);

namespace Drupal\oda_import\Plan;

/**
 * Counts the periods of a request.
 *
 * Periods use the text format of the oda_observation "period" field, which the
 * request model documents: a year ("2022"), a quarter ("2022Q1") or a month
 * ("2022M01"). A range must keep to one of them.
 */
final class PeriodSpan {

  /**
   * Counts the periods from the first to the last, both included.
   *
   * @param string|null $from
   *   The first period, or the only one.
   * @param string|null $to
   *   The last period of a range.
   *
   * @return int|null
   *   The number of periods, or NULL when it cannot be known: no period is
   *   named (so the provider decides), the text is not a period, the two ends
   *   use different frequencies, or the range runs backwards.
   */
  public static function count(?string $from, ?string $to): ?int {
    $start = $from === NULL ? NULL : self::position($from);
    if ($start === NULL) {
      return NULL;
    }
    if ($to === NULL) {
      return 1;
    }

    $end = self::position($to);
    if ($end === NULL || $end['frequency'] !== $start['frequency'] || $end['index'] < $start['index']) {
      return NULL;
    }
    return $end['index'] - $start['index'] + 1;
  }

  /**
   * Places a period on the line of its frequency.
   *
   * @return array{frequency: string, index: int}|null
   *   The frequency and the number of the period since year 0, or NULL when the
   *   text is not a period.
   */
  private static function position(string $period): ?array {
    if (preg_match('/^(\d{4})$/', $period, $match) === 1) {
      return ['frequency' => 'year', 'index' => (int) $match[1]];
    }
    if (preg_match('/^(\d{4})Q([1-4])$/', $period, $match) === 1) {
      return ['frequency' => 'quarter', 'index' => (int) $match[1] * 4 + (int) $match[2] - 1];
    }
    if (preg_match('/^(\d{4})M(0[1-9]|1[0-2])$/', $period, $match) === 1) {
      return ['frequency' => 'month', 'index' => (int) $match[1] * 12 + (int) $match[2] - 1];
    }
    return NULL;
  }

}
