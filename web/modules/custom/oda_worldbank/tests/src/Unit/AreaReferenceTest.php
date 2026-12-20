<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\oda_worldbank\Support\FixtureTrait;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_worldbank\Lookup\AreaReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how references to areas are made from codes and from data.
 */
#[Group('oda_worldbank')]
class AreaReferenceTest extends UnitTestCase {

  use FixtureTrait;

  /**
   * Tests that a code becomes the 3-letter or the 2-letter part of a reference.
   *
   * @param string $code
   *   The code.
   * @param string $iso3
   *   The expected 3-letter part.
   * @param string $iso2
   *   The expected 2-letter part.
   */
  #[DataProvider('codes')]
  public function testMakesReferenceFromCode(string $code, string $iso3, string $iso2): void {
    $reference = AreaReference::fromCode($code);

    $this->assertSame($iso3, $reference->iso3);
    $this->assertSame($iso2, $reference->iso2);
  }

  /**
   * Provides codes and the reference each makes.
   *
   * @return array<string, array{0: string, 1: string, 2: string}>
   *   The code, and the 3-letter and 2-letter parts.
   */
  public static function codes(): array {
    return [
      '3 letters' => ['BRA', 'BRA', ''],
      '2 letters' => ['BR', '', 'BR'],
      'digit and letter' => ['1W', '', '1W'],
      'lower case is read in capitals' => ['bra', 'BRA', ''],
      'one character is no code' => ['B', '', ''],
      'four characters are no code' => ['BRAZ', '', ''],
      'empty is no code' => ['', '', ''],
      'a space is no code' => [' BRA', '', ''],
      'a hyphen is no code' => ['BR-', '', ''],
    ];
  }

  /**
   * Tests that a text that is no code is remembered for messages.
   */
  public function testKeepsWhatWasGivenWhenItIsNoCode(): void {
    $reference = AreaReference::fromCode('Not a code');

    $this->assertSame('Not a code', $reference->given);
    $this->assertStringContainsString('"Not a code"', $reference->label());
  }

  /**
   * Tests a reference made from an observation of a country.
   */
  public function testMakesReferenceFromObservation(): void {
    $reference = AreaReference::fromObservation([
      'country' => ['id' => 'BR', 'value' => ' Brazil '],
      'countryiso3code' => 'BRA',
    ]);

    $this->assertSame('BRA', $reference->iso3);
    $this->assertSame('BR', $reference->iso2);
    $this->assertSame('Brazil', $reference->name);
  }

  /**
   * Tests that an income group keeps its empty 3-letter code as empty.
   */
  public function testKeepsAnEmptyThreeLetterCodeEmpty(): void {
    $reference = AreaReference::fromObservation([
      'country' => ['id' => 'XD', 'value' => 'High income'],
      'countryiso3code' => '',
    ]);

    $this->assertSame('', $reference->iso3, 'No code is made up.');
    $this->assertSame('XD', $reference->iso2);
    $this->assertSame('XD (High income)', $reference->label());
  }

  /**
   * Tests that missing parts of an observation do not cause an error.
   */
  public function testToleratesAnObservationWithoutArea(): void {
    $reference = AreaReference::fromObservation(['country' => 'not an object']);

    $this->assertSame('', $reference->iso3);
    $this->assertSame('', $reference->iso2);
    $this->assertNull($reference->name);
    $this->assertSame('(no code)', $reference->label());
  }

  /**
   * Tests that the different areas of a response are listed once, in order.
   */
  public function testListsTheDifferentAreasOfResponse(): void {
    $references = AreaReference::distinctIn(self::rawResponse('observations-income-groups.json', DataKind::Observations));

    $this->assertSame(['BRA', '', '', '', 'WLD'], array_map(static fn (AreaReference $r): string => $r->iso3, $references));
    $this->assertSame(['BR', 'XD', 'XY', 'XT', '1W'], array_map(static fn (AreaReference $r): string => $r->iso2, $references));
    $this->assertSame('High income', $references[1]->name);
  }

  /**
   * Tests that an area that appears many times is listed once.
   */
  public function testListsRepeatedAreasOnce(): void {
    $references = AreaReference::distinctIn(self::rawResponse('observations-multi-country.json', DataKind::Observations));

    $this->assertCount(2, $references, 'Brazil and India, each in several years.');
  }

  /**
   * Tests that a response that is not about observations has no references.
   */
  public function testOtherKindsOfResponseHaveNoReferences(): void {
    $this->assertSame([], AreaReference::distinctIn(self::rawResponse('areas-sample.json', DataKind::Areas)));
  }

}
