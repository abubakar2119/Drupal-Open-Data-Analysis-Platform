<?php

declare(strict_types=1);

namespace Drupal\oda_core\Model;

/**
 * One problem found while checking a provider response.
 */
final readonly class ValidationIssue {

  /**
   * Constructs an issue.
   *
   * @param \Drupal\oda_core\Model\IssueSeverity $severity
   *   Whether the response can still be used.
   * @param string $path
   *   Where in the response the problem is, for example "[1][3].date".
   * @param string $message
   *   What is wrong, in plain words.
   */
  public function __construct(
    public IssueSeverity $severity,
    public string $path,
    public string $message,
  ) {}

  /**
   * Returns the issue as one line of text.
   */
  public function __toString(): string {
    return sprintf('%s: %s', $this->path, $this->message);
  }

}
