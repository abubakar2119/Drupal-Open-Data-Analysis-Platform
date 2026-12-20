<?php

declare(strict_types=1);

namespace Drupal\oda_core\Model;

/**
 * The outcome of checking a provider response.
 *
 * A response with many bad records could produce thousands of issues, so only
 * the first ones are kept. The counts stay exact.
 */
final class ValidationResult {

  /**
   * The most issues of each severity that are kept.
   */
  public const MAX_KEPT = 50;

  /**
   * The kept errors.
   *
   * @var list<\Drupal\oda_core\Model\ValidationIssue>
   */
  private array $errors = [];

  /**
   * The kept warnings.
   *
   * @var list<\Drupal\oda_core\Model\ValidationIssue>
   */
  private array $warnings = [];

  /**
   * How many errors were found, including those not kept.
   */
  private int $errorCount = 0;

  /**
   * How many warnings were found, including those not kept.
   */
  private int $warningCount = 0;

  /**
   * Records an error: the response cannot be used.
   */
  public function addError(string $path, string $message): void {
    $this->errorCount++;
    if (count($this->errors) < self::MAX_KEPT) {
      $this->errors[] = new ValidationIssue(IssueSeverity::Error, $path, $message);
    }
  }

  /**
   * Records a warning: the response can be used, but is incomplete.
   */
  public function addWarning(string $path, string $message): void {
    $this->warningCount++;
    if (count($this->warnings) < self::MAX_KEPT) {
      $this->warnings[] = new ValidationIssue(IssueSeverity::Warning, $path, $message);
    }
  }

  /**
   * Tells whether the response can be used.
   */
  public function isValid(): bool {
    return $this->errorCount === 0;
  }

  /**
   * Returns the kept errors.
   *
   * @return list<\Drupal\oda_core\Model\ValidationIssue>
   *   The first errors found.
   */
  public function getErrors(): array {
    return $this->errors;
  }

  /**
   * Returns the kept warnings.
   *
   * @return list<\Drupal\oda_core\Model\ValidationIssue>
   *   The first warnings found.
   */
  public function getWarnings(): array {
    return $this->warnings;
  }

  /**
   * Returns how many errors were found, including those not kept.
   */
  public function countErrors(): int {
    return $this->errorCount;
  }

  /**
   * Returns how many warnings were found, including those not kept.
   */
  public function countWarnings(): int {
    return $this->warningCount;
  }

}
