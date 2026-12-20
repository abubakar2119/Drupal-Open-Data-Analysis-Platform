<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_core\Mapping\MappingFailure;
use Drupal\oda_core\Mapping\MappingResult;
use Drupal\oda_core\Mapping\ResolvedCode;
use Drupal\oda_core\Mapping\UnresolvedCode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the object that carries the outcome of a mapping.
 */
#[Group('oda_core')]
class MappingResultTest extends UnitTestCase {

  /**
   * Tests that every code is in one list, and can be looked up.
   */
  public function testHoldsResolvedAndUnresolvedCodes(): void {
    $result = new MappingResult(
      [new ResolvedCode('bra', 'BRA', 7)],
      [new UnresolvedCode('ZZZ', MappingFailure::NotFound, 'No area has the code "ZZZ".')],
    );

    $this->assertSame(7, $result->id('bra'));
    $this->assertNull($result->id('ZZZ'), 'An unresolved code has no ID.');
    $this->assertNull($result->id('never asked'), 'A code that was not asked for has no ID.');
    $this->assertSame(MappingFailure::NotFound, $result->problem('ZZZ')?->reason);
    $this->assertNull($result->problem('bra'));
    $this->assertSame(2, $result->count());
    $this->assertFalse($result->isComplete());
    $this->assertSame('BRA', $result->resolved()[0]->code);
    $this->assertSame('ZZZ', $result->unresolved()[0]->requested);
  }

  /**
   * Tests that a result with nothing unresolved is complete.
   */
  public function testIsCompleteWhenEverythingMapped(): void {
    $this->assertTrue((new MappingResult([new ResolvedCode('BRA', 'BRA', 1)], []))->isComplete());
    $this->assertTrue((new MappingResult([], []))->isComplete(), 'Nothing asked, nothing missing.');
  }

  /**
   * Tests that codes made only of digits are found again.
   *
   * PHP turns the array key "123" into the integer 123. Looking it up by the
   * same text must still work.
   */
  public function testNumericCodesAreFound(): void {
    $result = new MappingResult([new ResolvedCode('123', '123', 5)], [new UnresolvedCode('456', MappingFailure::NotFound, 'No.')]);

    $this->assertSame(5, $result->id('123'));
    $this->assertSame('123', $result->resolved()[0]->requested);
    $this->assertSame('456', $result->unresolved()[0]->requested);
    $this->assertNotNull($result->problem('456'));
  }

  /**
   * Tests that a code cannot be both resolved and unresolved.
   */
  public function testRefusesCodeInBothLists(): void {
    $this->expectException(\LogicException::class);

    new MappingResult(
      [new ResolvedCode('BRA', 'BRA', 1)],
      [new UnresolvedCode('BRA', MappingFailure::NotFound, 'No.')],
    );
  }

  /**
   * Tests that a code cannot be listed twice.
   */
  public function testRefusesTheSameCodeTwice(): void {
    $this->expectException(\LogicException::class);

    new MappingResult([new ResolvedCode('BRA', 'BRA', 1), new ResolvedCode('BRA', 'BRA', 2)], []);
  }

}
