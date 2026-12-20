<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_import\Plan\PeriodSpan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the counting of periods, which sizes the work of a plan.
 */
#[Group('oda_import')]
class PeriodSpanTest extends UnitTestCase {

  /**
   * Tests how many periods a range holds.
   *
   * @param string|null $from
   *   The first period.
   * @param string|null $to
   *   The last period.
   * @param int|null $expected
   *   The count, or NULL when it cannot be known.
   */
  #[DataProvider('ranges')]
  public function testCount(?string $from, ?string $to, ?int $expected): void {
    $this->assertSame($expected, PeriodSpan::count($from, $to));
  }

  /**
   * Provides ranges and their counts.
   *
   * @return array<string, array{0: string|null, 1: string|null, 2: int|null}>
   *   The first period, the last period, and the count.
   */
  public static function ranges(): array {
    return [
      'a year' => ['2020', NULL, 1],
      'the same year twice' => ['2020', '2020', 1],
      'years' => ['2010', '2020', 11],
      'quarters of a year' => ['2020Q1', '2020Q4', 4],
      'quarters over a new year' => ['2019Q4', '2020Q1', 2],
      'months of a year' => ['2020M01', '2020M12', 12],
      'months over a new year' => ['2019M12', '2020M01', 2],
      'many years of months' => ['2000M01', '2019M12', 240],
      'no period at all' => [NULL, NULL, NULL],
      'only an end' => [NULL, '2020', NULL],
      'a range that runs backwards' => ['2021', '2019', NULL],
      'quarters that run backwards' => ['2020Q3', '2020Q2', NULL],
      'a year and a quarter' => ['2020', '2021Q1', NULL],
      'a quarter and a month' => ['2020Q1', '2020M03', NULL],
      'too short to be a year' => ['20', NULL, NULL],
      'a fifth quarter' => ['2020Q5', NULL, NULL],
      'a thirteenth month' => ['2020M13', NULL, NULL],
      'a month with no zero' => ['2020M1', NULL, NULL],
      'a month in the style of ISO' => ['2020-01', NULL, NULL],
      'words' => ['abcd', NULL, NULL],
      'an end that is not a period' => ['2020', 'later', NULL],
      'a year with spaces' => [' 2020', NULL, NULL],
    ];
  }

}
