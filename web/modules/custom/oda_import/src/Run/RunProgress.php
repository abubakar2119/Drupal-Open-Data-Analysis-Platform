<?php

declare(strict_types=1);

namespace Drupal\oda_import\Run;

/**
 * How far a run has got, counted from the record of each of its requests.
 *
 * Every number here is read from those records, which hold one row per request
 * and cannot hold two. So a queue item that was handed out again after a crash
 * does not show up twice in any of them.
 */
final readonly class RunProgress {

  /**
   * Constructs the progress of a run.
   *
   * @param int $total
   *   How many requests the plan held.
   * @param int $recorded
   *   How many of them have reported back.
   * @param int $failed
   *   How many failed in a way that cannot pass, or ran out of attempts.
   * @param int $partial
   *   How many stored some of their rows and could not place the rest.
   * @param int $written
   *   How many observations were written, over all of them.
   * @param int $unresolved
   *   How many rows could not be placed, over all of them.
   */
  public function __construct(
    public int $total,
    public int $recorded,
    public int $failed,
    public int $partial,
    public int $written,
    public int $unresolved,
  ) {}

  /**
   * Tells whether every request has reported back.
   */
  public function isFinished(): bool {
    return $this->recorded >= $this->total;
  }

  /**
   * Returns how many requests finished without failing.
   */
  public function succeeded(): int {
    return max(0, $this->recorded - $this->failed);
  }

  /**
   * Returns how many have yet to report back.
   */
  public function outstanding(): int {
    return max(0, $this->total - $this->recorded);
  }

  /**
   * Returns the status a finished run deserves.
   *
   * Nothing came of it at all, or something did and something did not, or all
   * of it did. A request that the source had no data for counts as something:
   * being told "there is none" is an answer.
   */
  public function outcome(): RunStatus {
    return match (TRUE) {
      $this->succeeded() === 0 => RunStatus::Failed,
      $this->failed > 0, $this->partial > 0, $this->unresolved > 0 => RunStatus::Partial,
      default => RunStatus::Completed,
    };
  }

  /**
   * Returns the numbers as plain data, for a log or a test.
   *
   * @return array<string, int|bool>
   *   The progress.
   */
  public function toArray(): array {
    return [
      'total' => $this->total,
      'recorded' => $this->recorded,
      'succeeded' => $this->succeeded(),
      'failed' => $this->failed,
      'partial' => $this->partial,
      'outstanding' => $this->outstanding(),
      'written' => $this->written,
      'unresolved' => $this->unresolved,
      'finished' => $this->isFinished(),
    ];
  }

}
