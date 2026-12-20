<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Unit;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryAggregateInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\oda_core\Mapping\EntityIdMapper;
use Drupal\oda_core\Mapping\MappingFailure;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the mapper checks codes itself, whatever the database answers.
 *
 * Whether a database treats "BRA" and "bra" as equal depends on its collation,
 * and the kernel tests only run on one database. Here the answers of the
 * database are made up, so both kinds can be tested: one that ignores case and
 * returns near matches, and one that distinguishes case and returns nothing.
 */
#[Group('oda_core')]
class EntityIdMapperCollationTest extends UnitTestCase {

  /**
   * How many queries the last mapper sent to its storage.
   */
  private int $queryCount = 0;

  /**
   * Makes a mapper whose storage answers each query with the given rows.
   *
   * @param list<list<array<string, string>>> $answers
   *   The rows each query returns, in the order of the queries.
   */
  private function mapper(array $answers): EntityIdMapper {
    $this->queryCount = 0;
    $query = $this->createStub(QueryAggregateInterface::class);
    $query->method('accessCheck')->willReturnSelf();
    $query->method('condition')->willReturnSelf();
    $query->method('groupBy')->willReturnSelf();
    $query->method('execute')->willReturnCallback(function () use ($answers): array {
      $rows = $answers[$this->queryCount] ?? throw new \LogicException('The mapper sent more queries than the test expected.');
      $this->queryCount++;
      return $rows;
    });

    $storage = $this->createStub(EntityStorageInterface::class);
    $storage->method('getAggregateQuery')->willReturn($query);

    $manager = $this->createStub(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willReturn($storage);

    return new EntityIdMapper($manager);
  }

  /**
   * Tests a database that ignores case: it returns "xyz" for "XYZ".
   */
  public function testNearMatchFromCaseInsensitiveDatabaseIsNotUsed(): void {
    $result = $this->mapper([[['id' => '7', 'code' => 'xyz']]])->mapAreas(['XYZ']);

    $this->assertNull($result->id('XYZ'));
    $problem = $result->problem('XYZ');
    $this->assertSame(MappingFailure::CaseMismatch, $problem?->reason);
    $this->assertSame([7 => 'xyz'], $problem->candidates);
    $this->assertStringContainsString('"xyz"', $problem->message);
  }

  /**
   * Tests a database that distinguishes case: it returns nothing.
   */
  public function testNothingFromCaseSensitiveDatabaseIsNotFound(): void {
    $result = $this->mapper([[]])->mapAreas(['XYZ']);

    $this->assertNull($result->id('XYZ'));
    $this->assertSame(MappingFailure::NotFound, $result->problem('XYZ')?->reason);
  }

  /**
   * Tests that an exact match wins over a near match, and is not ambiguous.
   *
   * A database that distinguishes case can hold "ABC" and "abc" together.
   */
  public function testExactMatchIsUsedWhenNearMatchExistsToo(): void {
    $rows = [['id' => '1', 'code' => 'abc'], ['id' => '2', 'code' => 'ABC']];

    $result = $this->mapper([$rows])->mapIndicators('worldbank', ['ABC']);

    // Both rows belong to the provider, which the database rows must say.
    $this->assertNull($result->id('ABC'), 'Rows without the provider are not the provider\'s.');

    $rows = [
      ['id' => '1', 'code' => 'abc', 'provider' => 'worldbank'],
      ['id' => '2', 'code' => 'ABC', 'provider' => 'worldbank'],
    ];
    $result = $this->mapper([$rows])->mapIndicators('worldbank', ['ABC', 'abc']);

    $this->assertSame(2, $result->id('ABC'));
    $this->assertSame(1, $result->id('abc'), 'Indicator codes are matched exactly, so each finds its own.');
    $this->assertTrue($result->isComplete());
  }

  /**
   * Tests that an indicator of a provider that only differs in case is ignored.
   */
  public function testProviderThatDiffersInCaseIsIgnored(): void {
    $rows = [['id' => '3', 'code' => 'SP.POP.TOTL', 'provider' => 'WorldBank']];

    $result = $this->mapper([$rows])->mapIndicators('worldbank', ['SP.POP.TOTL']);

    $this->assertNull($result->id('SP.POP.TOTL'));
    $this->assertSame(MappingFailure::NotFound, $result->problem('SP.POP.TOTL')?->reason);
  }

  /**
   * Tests that several codes that become one lookup are all answered.
   */
  public function testCodesThatShareOneLookupAreAllAnswered(): void {
    $result = $this->mapper([[['id' => '4', 'code' => 'BRA']]])->mapAreas(['bra', 'BRA', 'Bra']);

    $this->assertSame(4, $result->id('bra'));
    $this->assertSame(4, $result->id('BRA'));
    $this->assertSame(4, $result->id('Bra'));
    $this->assertSame(3, $result->count());
  }

  /**
   * Tests that codes are sent to the database in batches.
   */
  public function testCodesAreSentInBatches(): void {
    $codes = [];
    for ($i = 0; $i < EntityIdMapper::BATCH_SIZE + 1; $i++) {
      $codes[] = sprintf('C%04d', $i);
    }

    // Exactly two queries must be made, and the answers join up.
    $result = $this->mapper([
      [['id' => '1', 'code' => 'C0000']],
      [['id' => '2', 'code' => sprintf('C%04d', EntityIdMapper::BATCH_SIZE)]],
    ])->mapAreas($codes);

    $this->assertSame(2, $this->queryCount, 'One query for each batch, and no more.');
    $this->assertSame(1, $result->id('C0000'));
    $this->assertSame(2, $result->id(sprintf('C%04d', EntityIdMapper::BATCH_SIZE)));
    $this->assertCount(EntityIdMapper::BATCH_SIZE - 1, $result->unresolved());
  }

  /**
   * Tests that a storage that returns something odd is not trusted.
   */
  public function testRowsWithoutCodeAreRefused(): void {
    $this->expectException(\LogicException::class);

    $this->mapper([[['id' => '1']]])->mapAreas(['BRA']);
  }

}
