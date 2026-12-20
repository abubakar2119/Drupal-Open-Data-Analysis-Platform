<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Support;

use Drupal\oda_core\Mapping\EntityIdMapperInterface;
use Drupal\oda_core\Mapping\MappingResult;

/**
 * A mapper that records every lookup, and lets a test act around it.
 *
 * The synchronizer looks codes up before it stores, and the planner looks them
 * up again after. A real system can change in between: another process stores
 * a code, or the database fails. This mapper answers as the real one does, and
 * can run a callback just before or just after a lookup, so that a test can
 * make that happen at exactly that moment.
 */
final class SpyMapper implements EntityIdMapperInterface {

  /**
   * The lookups so far, in order.
   *
   * @var list<array{kind: string, codes: list<string>}>
   */
  public array $calls = [];

  /**
   * Constructs the mapper.
   *
   * @param \Drupal\oda_core\Mapping\EntityIdMapperInterface $inner
   *   The mapper that answers.
   * @param \Closure|null $before
   *   Runs before a lookup, given its kind ("areas" or "indicators") and its
   *   number, counted from 1 over both kinds.
   * @param \Closure|null $after
   *   Runs after a lookup has answered, given the same two arguments.
   */
  public function __construct(
    private readonly EntityIdMapperInterface $inner,
    private readonly ?\Closure $before = NULL,
    private readonly ?\Closure $after = NULL,
  ) {}

  /**
   * Returns how many lookups of a kind were made.
   *
   * @param string $kind
   *   The kind of lookup: "areas" or "indicators".
   */
  public function callCount(string $kind): int {
    return count(array_filter($this->calls, static fn (array $call): bool => $call['kind'] === $kind));
  }

  /**
   * {@inheritdoc}
   */
  public function mapAreas(array $codes): MappingResult {
    $number = $this->note('areas', $codes);
    $this->run($this->before, 'areas', $number);
    $result = $this->inner->mapAreas($codes);
    $this->run($this->after, 'areas', $number);
    return $result;
  }

  /**
   * {@inheritdoc}
   */
  public function mapIndicators(string $provider, array $codes): MappingResult {
    $number = $this->note('indicators', $codes);
    $this->run($this->before, 'indicators', $number);
    $result = $this->inner->mapIndicators($provider, $codes);
    $this->run($this->after, 'indicators', $number);
    return $result;
  }

  /**
   * Records a lookup, and returns its number.
   *
   * @param string $kind
   *   The kind of lookup: "areas" or "indicators".
   * @param array<string> $codes
   *   The codes that were asked for.
   */
  private function note(string $kind, array $codes): int {
    $this->calls[] = ['kind' => $kind, 'codes' => array_values($codes)];
    return count($this->calls);
  }

  /**
   * Runs a callback, if there is one.
   */
  private function run(?\Closure $callback, string $kind, int $number): void {
    if ($callback !== NULL) {
      $callback($kind, $number);
    }
  }

}
