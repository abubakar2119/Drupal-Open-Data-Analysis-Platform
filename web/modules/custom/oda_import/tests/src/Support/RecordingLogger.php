<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Support;

use Psr\Log\AbstractLogger;

/**
 * A logger that keeps what it is given, so that a test can read it.
 */
final class RecordingLogger extends AbstractLogger {

  /**
   * The lines logged so far, with the placeholders filled in.
   *
   * @var list<array{level: string, message: string}>
   */
  public array $records = [];

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    $replacements = [];
    foreach ($context as $key => $value) {
      if (is_scalar($value)) {
        $replacements[(string) $key] = (string) $value;
      }
    }
    $this->records[] = [
      'level' => is_string($level) ? $level : 'unknown',
      'message' => strtr((string) $message, $replacements),
    ];
  }

}
