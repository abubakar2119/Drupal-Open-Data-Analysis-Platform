<?php

declare(strict_types=1);

namespace Drupal\oda_core\Mapping;

/**
 * The outcome of mapping a list of codes to entity IDs.
 *
 * Every code that was asked for ends up in exactly one of two lists: resolved
 * or unresolved. Nothing is dropped, so a caller that checks isComplete() or
 * walks unresolved() cannot miss a code that did not map.
 *
 * This object only holds data. It cannot change an entity.
 */
final readonly class MappingResult {

  /**
   * The resolved codes by the code that was requested.
   *
   * A code such as "123" becomes an integer array key in PHP. Reading it back
   * through id() is not affected, because PHP converts the lookup the same way.
   *
   * @var array<array-key, \Drupal\oda_core\Mapping\ResolvedCode>
   */
  private array $resolvedByRequest;

  /**
   * The unresolved codes by the code that was requested.
   *
   * @var array<array-key, \Drupal\oda_core\Mapping\UnresolvedCode>
   */
  private array $unresolvedByRequest;

  /**
   * Constructs a result.
   *
   * @param list<\Drupal\oda_core\Mapping\ResolvedCode> $resolved
   *   The codes that mapped to one entity.
   * @param list<\Drupal\oda_core\Mapping\UnresolvedCode> $unresolved
   *   The codes that did not.
   *
   * @throws \LogicException
   *   If one requested code is in both lists, or twice in one list.
   */
  public function __construct(array $resolved, array $unresolved) {
    $resolved_by_request = [];
    foreach ($resolved as $item) {
      $resolved_by_request[$item->requested] = $item;
    }
    $unresolved_by_request = [];
    foreach ($unresolved as $item) {
      $unresolved_by_request[$item->requested] = $item;
    }

    if (count($resolved_by_request) !== count($resolved)
      || count($unresolved_by_request) !== count($unresolved)
      || array_intersect_key($resolved_by_request, $unresolved_by_request) !== []) {
      throw new \LogicException('A code must be either resolved or unresolved, once.');
    }

    $this->resolvedByRequest = $resolved_by_request;
    $this->unresolvedByRequest = $unresolved_by_request;
  }

  /**
   * Returns the entity ID of a requested code.
   *
   * @param string $code
   *   The code exactly as it was passed to the mapper.
   *
   * @return int|null
   *   The ID, or NULL when the code did not map (or was never asked for).
   */
  public function id(string $code): ?int {
    return ($this->resolvedByRequest[$code] ?? NULL)?->id;
  }

  /**
   * Returns why a requested code did not map.
   *
   * @param string $code
   *   The code exactly as it was passed to the mapper.
   *
   * @return \Drupal\oda_core\Mapping\UnresolvedCode|null
   *   The reason, or NULL when the code mapped (or was never asked for).
   */
  public function problem(string $code): ?UnresolvedCode {
    return $this->unresolvedByRequest[$code] ?? NULL;
  }

  /**
   * Returns the codes that mapped, in the order they were asked for.
   *
   * @return list<\Drupal\oda_core\Mapping\ResolvedCode>
   *   The resolved codes.
   */
  public function resolved(): array {
    return array_values($this->resolvedByRequest);
  }

  /**
   * Returns the codes that did not map, in the order they were asked for.
   *
   * @return list<\Drupal\oda_core\Mapping\UnresolvedCode>
   *   The unresolved codes, each with its reason.
   */
  public function unresolved(): array {
    return array_values($this->unresolvedByRequest);
  }

  /**
   * Tells whether every requested code mapped.
   */
  public function isComplete(): bool {
    return $this->unresolvedByRequest === [];
  }

  /**
   * Returns how many different codes were asked for.
   */
  public function count(): int {
    return count($this->resolvedByRequest) + count($this->unresolvedByRequest);
  }

}
