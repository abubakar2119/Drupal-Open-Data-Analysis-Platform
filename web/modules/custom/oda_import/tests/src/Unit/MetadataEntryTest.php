<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the outcome of one area or indicator, and its statuses.
 *
 * The rule that matters: an entity ID is there exactly when an entity is
 * stored. Everything that reads an entry relies on it.
 */
#[Group('oda_import')]
class MetadataEntryTest extends UnitTestCase {

  /**
   * Tests which statuses can be used, and which have an entity.
   *
   * @param \Drupal\oda_import\Sync\EntryStatus $status
   *   The status.
   * @param bool $usable
   *   Whether the entity exists or would exist once stored.
   * @param bool $entity
   *   Whether an entity is stored, and has an ID.
   */
  #[DataProvider('statuses')]
  public function testStatuses(EntryStatus $status, bool $usable, bool $entity): void {
    $this->assertSame($usable, $status->isUsable());
    $this->assertSame($entity, $status->hasEntity());
  }

  /**
   * Provides every status and what it means.
   *
   * @return array<string, array{0: \Drupal\oda_import\Sync\EntryStatus, 1: bool, 2: bool}>
   *   The status, whether it is usable, and whether it has an entity.
   */
  public static function statuses(): array {
    return [
      'reused' => [EntryStatus::Reused, TRUE, TRUE],
      'created' => [EntryStatus::Created, TRUE, TRUE],
      'would create' => [EntryStatus::WouldCreate, TRUE, FALSE],
      'unknown' => [EntryStatus::Unknown, FALSE, FALSE],
      'invalid' => [EntryStatus::Invalid, FALSE, FALSE],
      'ambiguous' => [EntryStatus::Ambiguous, FALSE, FALSE],
      'case mismatch' => [EntryStatus::CaseMismatch, FALSE, FALSE],
    ];
  }

  /**
   * Tests that every status is covered by the table above.
   */
  public function testStatusesAreAllKnown(): void {
    $this->assertCount(count(EntryStatus::cases()), self::statuses(), 'A new status needs a decision: can it be used, and has it an entity?');
  }

  /**
   * Tests that an ID goes with a stored entity and with nothing else.
   *
   * @param \Drupal\oda_import\Sync\EntryStatus $status
   *   The status.
   * @param int|null $id
   *   The ID to give.
   */
  #[DataProvider('inconsistentEntries')]
  public function testIdAndStatusMustAgree(EntryStatus $status, ?int $id): void {
    $this->expectException(\LogicException::class);

    new MetadataEntry(DataKind::Areas, 'BRA', $status, 'Message.', 'BRA', 'Brazil', 'country', [], $id);
  }

  /**
   * Provides statuses with an ID that does not fit them.
   *
   * @return array<string, array{0: \Drupal\oda_import\Sync\EntryStatus, 1: int|null}>
   *   The status and the ID.
   */
  public static function inconsistentEntries(): array {
    return [
      'reused with no ID' => [EntryStatus::Reused, NULL],
      'created with no ID' => [EntryStatus::Created, NULL],
      'would create with an ID' => [EntryStatus::WouldCreate, 5],
      'unknown with an ID' => [EntryStatus::Unknown, 5],
      'invalid with an ID' => [EntryStatus::Invalid, 5],
      'ambiguous with an ID' => [EntryStatus::Ambiguous, 5],
      'case mismatch with an ID' => [EntryStatus::CaseMismatch, 5],
    ];
  }

  /**
   * Tests that an entry is only about areas and indicators.
   */
  public function testRefusesObservations(): void {
    $this->expectException(\LogicException::class);

    new MetadataEntry(DataKind::Observations, 'x', EntryStatus::Unknown, 'No.');
  }

  /**
   * Tests that a copy with another outcome keeps the rest, and adds warnings.
   */
  public function testWithKeepsWhatIsNotChanged(): void {
    $entry = new MetadataEntry(DataKind::Areas, 'XD', EntryStatus::WouldCreate, 'Missing.', 'HIC', 'High income', 'aggregate', ['XD'], NULL, ['First.']);

    $created = $entry->with(EntryStatus::Created, 'Stored.', 7, ['Second.']);

    $this->assertSame(EntryStatus::Created, $created->status);
    $this->assertSame(7, $created->entityId);
    $this->assertSame('Stored.', $created->message);
    $this->assertSame(['First.', 'Second.'], $created->warnings);
    $this->assertSame(
      ['XD', 'HIC', 'High income', 'aggregate', ['XD']],
      [$created->requested, $created->code, $created->name, $created->type, $created->aliases],
    );
    $this->assertSame(EntryStatus::WouldCreate, $entry->status, 'The original is not changed.');
    $this->assertNull($entry->entityId);
  }

  /**
   * Tests that a copy must be consistent too.
   */
  public function testWithRefusesAnIdThatDoesNotFit(): void {
    $entry = new MetadataEntry(DataKind::Areas, 'BRA', EntryStatus::WouldCreate, 'Missing.');

    $this->expectException(\LogicException::class);
    $entry->with(EntryStatus::Created, 'Stored.');
  }

  /**
   * Tests the plain-data form of an entry.
   */
  public function testToArray(): void {
    $entry = new MetadataEntry(DataKind::Indicators, 'SP.POP.TOTL', EntryStatus::Reused, 'Stored as entity 3.', 'SP.POP.TOTL', 'Population', NULL, [], 3, ['A warning.']);

    $this->assertSame([
      'requested' => 'SP.POP.TOTL',
      'status' => 'reused',
      'code' => 'SP.POP.TOTL',
      'name' => 'Population',
      'type' => NULL,
      'aliases' => [],
      'entity_id' => 3,
      'message' => 'Stored as entity 3.',
      'warnings' => ['A warning.'],
    ], $entry->toArray());
  }

}
