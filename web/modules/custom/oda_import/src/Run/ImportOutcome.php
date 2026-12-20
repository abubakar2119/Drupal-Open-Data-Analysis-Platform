<?php

declare(strict_types=1);

namespace Drupal\oda_import\Run;

/**
 * What one import request did, in numbers and in words.
 *
 * It is what makes a run diagnosable without opening the database: how many
 * rows the source sent, how many could be placed, how many were written, how
 * many were new, and what happened to the rest.
 */
final readonly class ImportOutcome {

  /**
   * Constructs an outcome.
   *
   * @param \Drupal\oda_import\Run\OutcomeStatus $status
   *   What became of the request.
   * @param string $provider
   *   The provider's ID.
   * @param string $taskId
   *   The unit of work this belongs to.
   * @param int $attempt
   *   Which attempt this was, counted from 1.
   * @param int $pages
   *   How many pages were fetched.
   * @param int $received
   *   How many rows the source sent, over all pages.
   * @param int $normalized
   *   How many of those rows the provider could put in the platform's shape.
   *   A row the provider could not place (an area its own list does not know)
   *   is counted in "unresolved" instead.
   * @param int $written
   *   How many rows were written: inserted plus updated.
   * @param int $inserted
   *   How many of the written rows were new.
   * @param int $updated
   *   How many of the written rows replaced a value that was already stored.
   * @param int $unresolved
   *   How many rows could not be stored because their area or indicator has no
   *   entity. They are listed in "problems".
   * @param list<string> $problems
   *   What could not be done, in sentences. Codes and counts only: nothing
   *   about the site, a person or a credential.
   * @param list<string> $warnings
   *   What was odd but did not stop the import.
   * @param string|null $failure
   *   Why the request failed, when it did.
   * @param int|null $retryAfter
   *   How many seconds until the next attempt, when there is one.
   */
  public function __construct(
    public OutcomeStatus $status,
    public string $provider,
    public string $taskId,
    public int $attempt = 1,
    public int $pages = 0,
    public int $received = 0,
    public int $normalized = 0,
    public int $written = 0,
    public int $inserted = 0,
    public int $updated = 0,
    public int $unresolved = 0,
    public array $problems = [],
    public array $warnings = [],
    public ?string $failure = NULL,
    public ?int $retryAfter = NULL,
  ) {}

  /**
   * Returns a failed outcome.
   *
   * @param \Drupal\oda_import\Run\OutcomeStatus $status
   *   Retry or Failed.
   * @param string $provider
   *   The provider's ID.
   * @param string $taskId
   *   The unit of work.
   * @param int $attempt
   *   Which attempt failed.
   * @param string $failure
   *   Why it failed.
   *
   * @throws \InvalidArgumentException
   *   If the status is not a failure.
   */
  public static function failure(OutcomeStatus $status, string $provider, string $taskId, int $attempt, string $failure): self {
    if ($status->stored() || $status === OutcomeStatus::NothingToImport) {
      throw new \InvalidArgumentException('A failure is either Retry or Failed.');
    }
    return new self($status, $provider, $taskId, $attempt, failure: $failure);
  }

  /**
   * Returns the same outcome with a wait before the next attempt.
   */
  public function retryingIn(int $seconds): self {
    return new self(
      $this->status,
      $this->provider,
      $this->taskId,
      $this->attempt,
      $this->pages,
      $this->received,
      $this->normalized,
      $this->written,
      $this->inserted,
      $this->updated,
      $this->unresolved,
      $this->problems,
      $this->warnings,
      $this->failure,
      $seconds,
    );
  }

  /**
   * Returns the numbers as plain data, for a log or a test.
   *
   * @return array<string, mixed>
   *   The outcome.
   */
  public function toArray(): array {
    return [
      'status' => $this->status->value,
      'provider' => $this->provider,
      'task' => $this->taskId,
      'attempt' => $this->attempt,
      'pages' => $this->pages,
      'received' => $this->received,
      'normalized' => $this->normalized,
      'written' => $this->written,
      'inserted' => $this->inserted,
      'updated' => $this->updated,
      'unresolved' => $this->unresolved,
      'problems' => $this->problems,
      'warnings' => $this->warnings,
      'failure' => $this->failure,
      'retry_after' => $this->retryAfter,
    ];
  }

  /**
   * Returns the outcome in one sentence, for the log.
   */
  public function summary(): string {
    return sprintf(
      '%s: %d received, %d normalized, %d written (%d new, %d updated), %d unresolved, %d page(s), attempt %d%s',
      $this->status->value,
      $this->received,
      $this->normalized,
      $this->written,
      $this->inserted,
      $this->updated,
      $this->unresolved,
      $this->pages,
      $this->attempt,
      $this->failure === NULL ? '' : '. ' . $this->failure,
    );
  }

}
