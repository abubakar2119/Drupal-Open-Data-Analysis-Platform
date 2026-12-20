<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Support;

use Psr\Log\AbstractLogger;

/**
 * A logger that keeps what it is given, so tests can look at it.
 */
final class CollectingLogger extends AbstractLogger {

  /**
   * The messages received.
   *
   * @var list<array{level: string, message: string, context: array<mixed>}>
   */
  public array $records = [];

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
  }

}
