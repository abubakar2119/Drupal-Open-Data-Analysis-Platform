<?php

declare(strict_types=1);

namespace Drupal\oda_core\Mapping;

use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Reads the IDs of stored areas and indicators. It writes nothing.
 *
 * How it stays cheap:
 * - One query looks up up to BATCH_SIZE codes at once, so mapping many codes
 *   takes a few queries, never one per code.
 * - The query is an aggregate entity query that returns only the ID and the
 *   code. No entity is loaded, so nothing is hydrated, held in memory or put in
 *   the entity cache. Memory use depends on the batch size, not on how many
 *   areas or indicators are stored.
 *
 * How it stays correct:
 * - The database decides what "equal" means for a text column, and the default
 *   MySQL and MariaDB collation ignores case, so a query for "bra" also returns
 *   "BRA". The mapper therefore checks every returned code again, exactly, in
 *   PHP. The answer is the same on a database that distinguishes case.
 * - A code is mapped only when exactly one stored entity has exactly that code.
 *   Anything else is reported with its reason, and no ID is returned.
 *
 * Case rules, and why they differ:
 * - Area codes are capital letters and digits by convention (BRA, 1W), so the
 *   requested code is turned into capitals before it is looked up.
 * - Indicator codes can contain lower case letters, and a provider may use two
 *   codes that differ only in case, so they are matched exactly.
 *
 * The conversion is ASCII-only on purpose, so that it does not depend on the
 * server's locale.
 */
final class EntityIdMapper implements EntityIdMapperInterface {

  /**
   * The most codes that go into one query.
   */
  public const BATCH_SIZE = 200;

  /**
   * The longest code that is looked up. Drupal does not store longer strings.
   */
  public const MAX_CODE_LENGTH = 255;

  /**
   * Constructs the mapper.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager, used only to read.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function mapAreas(array $codes): MappingResult {
    return $this->map('oda_area', 'area', NULL, $codes, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function mapIndicators(string $provider, array $codes): MappingResult {
    if (!self::isUsableCode($provider)) {
      throw new \InvalidArgumentException('The provider ID must not be empty, and must not contain spaces or control characters.');
    }
    return $this->map('oda_indicator', sprintf('indicator of provider "%s"', self::printable($provider)), $provider, $codes, FALSE);
  }

  /**
   * Maps codes of one entity type.
   *
   * @param string $entity_type_id
   *   The entity type: oda_area or oda_indicator.
   * @param string $label
   *   What the entities are called in messages.
   * @param string|null $provider
   *   The provider, for indicators. NULL for areas.
   * @param array<string> $codes
   *   The requested codes.
   * @param bool $capitalize
   *   Whether the codes are looked up in capital letters.
   */
  private function map(string $entity_type_id, string $label, ?string $provider, array $codes, bool $capitalize): MappingResult {
    $unresolved = [];
    // The valid requested codes, by the code that is actually looked up.
    $wanted = [];
    $seen = [];

    foreach ($codes as $requested) {
      if (isset($seen[$requested])) {
        continue;
      }
      $seen[$requested] = TRUE;

      if (!self::isUsableCode($requested)) {
        $unresolved[] = new UnresolvedCode(
          $requested,
          MappingFailure::InvalidCode,
          sprintf('The code "%s" is not valid: it is empty, has spaces or control characters, or is longer than %d characters.', self::printable($requested), self::MAX_CODE_LENGTH),
        );
        continue;
      }
      $lookup = $capitalize ? strtoupper($requested) : $requested;
      $wanted[$lookup][] = $requested;
    }

    [$exact, $folded] = $this->readStored($entity_type_id, $provider, array_map('strval', array_keys($wanted)));

    $resolved = [];
    foreach ($wanted as $lookup => $requests) {
      $lookup = (string) $lookup;
      $matches = $exact[$lookup] ?? [];
      $variants = $folded[mb_strtolower($lookup)] ?? [];

      foreach ($requests as $requested) {
        if (count($matches) === 1) {
          $resolved[] = new ResolvedCode($requested, $lookup, $matches[0]);
        }
        elseif (count($matches) > 1) {
          $unresolved[] = new UnresolvedCode(
            $requested,
            MappingFailure::Ambiguous,
            sprintf('%d %ss have the code "%s" (IDs %s). The code should be unique, so the table was changed outside the application. None was chosen.', count($matches), $label, self::printable($lookup), implode(', ', $matches)),
            array_fill_keys($matches, $lookup),
          );
        }
        elseif ($variants !== []) {
          $unresolved[] = new UnresolvedCode(
            $requested,
            MappingFailure::CaseMismatch,
            sprintf('No %s has the code "%s". One that differs only in case exists (ID %s, stored as "%s"), but codes are matched exactly, so it was not used.', $label, self::printable($lookup), implode(', ', array_keys($variants)), implode('", "', array_map(self::printable(...), $variants))),
            $variants,
          );
        }
        else {
          $unresolved[] = new UnresolvedCode(
            $requested,
            MappingFailure::NotFound,
            sprintf('No %s has the code "%s".', $label, self::printable($lookup)),
          );
        }
      }
    }

    // The lists are built in the order of the requests, as far as valid and
    // invalid codes allow. Put them back in request order for the caller.
    $order = array_flip(array_map('strval', array_keys($seen)));
    usort($resolved, static fn (ResolvedCode $a, ResolvedCode $b): int => $order[$a->requested] <=> $order[$b->requested]);
    usort($unresolved, static fn (UnresolvedCode $a, UnresolvedCode $b): int => $order[$a->requested] <=> $order[$b->requested]);

    return new MappingResult($resolved, $unresolved);
  }

  /**
   * Reads the stored IDs for a list of codes, a batch at a time.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param string|null $provider
   *   The provider to match, or NULL when the entity type has none.
   * @param list<string> $lookups
   *   The distinct codes to look up.
   *
   * @return array{0: array<string, list<int>>, 1: array<string, array<int, string>>}
   *   The entity IDs by stored code (exact match), and the stored code by
   *   entity ID for every code that matched when case is ignored.
   */
  private function readStored(string $entity_type_id, ?string $provider, array $lookups): array {
    $exact = [];
    $folded = [];
    if ($lookups === []) {
      return [$exact, $folded];
    }

    $storage = $this->entityTypeManager->getStorage($entity_type_id);

    foreach (array_chunk($lookups, self::BATCH_SIZE) as $batch) {
      $query = $storage->getAggregateQuery()
        ->accessCheck(FALSE)
        ->condition('code', $batch, 'IN')
        ->groupBy('id')
        ->groupBy('code');
      if ($provider !== NULL) {
        $query->condition('provider', $provider)->groupBy('provider');
      }

      foreach ($query->execute() as $row) {
        $id = $row['id'] ?? NULL;
        $code = $row['code'] ?? NULL;
        if (!is_scalar($id) || !is_string($code)) {
          throw new \LogicException('The storage returned a row without an ID and a code.');
        }
        // The provider matches like the code does: the database may ignore
        // case, so an indicator of "WorldBank" is not one of "worldbank".
        if ($provider !== NULL && ($row['provider'] ?? NULL) !== $provider) {
          continue;
        }
        $exact[$code][] = (int) $id;
        $folded[mb_strtolower($code)][(int) $id] = $code;
      }
    }

    return [$exact, $folded];
  }

  /**
   * Tells whether text can be a code at all.
   */
  private static function isUsableCode(string $code): bool {
    return $code !== ''
      && strlen($code) <= self::MAX_CODE_LENGTH
      && preg_match('/^[^\s\p{C}]+$/u', $code) === 1;
  }

  /**
   * Returns text that is safe to put in a message.
   *
   * Control characters and long text are cut so that a bad code cannot fill a
   * log line or a terminal.
   */
  private static function printable(string $text): string {
    $clean = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    return strlen($clean) > 60 ? substr($clean, 0, 60) . '...' : $clean;
  }

}
