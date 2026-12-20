<?php

declare(strict_types=1);

namespace Drupal\oda_import\Queue;

use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Plan\ImportPlan;

/**
 * One unit of work in the import queue: one request of one plan.
 *
 * A plan holds one request for each indicator that can be imported. Each is
 * queued on its own, and each carries the **whole** plan, because placing an
 * observation needs the plan's metadata description (an observation names its
 * area by a code that only the description connects to a stored one) and its
 * entity IDs. One item per request is also what lets a plan be half done
 * safely: the queue itself is the record of which requests are still to run, so
 * a request that fails leaves the others alone and a retry fetches only what
 * failed.
 *
 * It is plain data: value objects, scalars and arrays, and nothing else. No
 * service, no database connection, no HTTP client, no entity and no closure.
 * The queue stores it as serialized PHP, and it is restored with a closed list
 * of allowed classes (see TaskCodec), so nothing else could be restored even if
 * a payload were tampered with.
 */
final readonly class ImportTask {

  /**
   * The version of this payload's shape.
   *
   * Raise it when the meaning of a field changes, or when a field a worker
   * needs is added or removed. A worker refuses a version it does not know
   * instead of guessing, so an item queued by an older release is reported and
   * dropped rather than half executed.
   *
   * Version 2 added the run a task belongs to. An item written for version 1
   * knows no run, and a run whose requests were queued then could never be
   * closed, so such an item is refused rather than run without its run.
   */
  public const VERSION = 2;

  /**
   * Constructs a task.
   *
   * @param string $taskId
   *   Identifies this unit of work in the log, and stays the same across the
   *   retries of it, so the attempts of one request can be read together.
   * @param \Drupal\oda_import\Plan\ImportPlan $plan
   *   The whole plan this request belongs to.
   * @param int $requestIndex
   *   Which request of the plan this task runs, counted from 0.
   * @param int $attempt
   *   Which attempt this is, counted from 1.
   * @param int $notBefore
   *   The Unix time before which this task must not run. 0 means "now". A
   *   retry sets it, because the queue cannot delay an item that does not
   *   exist yet.
   * @param int $runId
   *   The run this request belongs to. What became of the request is recorded
   *   against it, which is how a run knows when it is over.
   * @param int $version
   *   The payload version. Left alone; it exists so that an item queued by
   *   another release can be told apart.
   */
  public function __construct(
    public string $taskId,
    public ImportPlan $plan,
    public int $requestIndex,
    public int $attempt = 1,
    public int $notBefore = 0,
    public int $runId = 0,
    public int $version = self::VERSION,
  ) {}

  /**
   * Returns the request this task runs, or NULL if the plan has no such one.
   *
   * A plan and an index that do not fit each other mean the payload cannot be
   * trusted. The caller reports that; it never stands for "nothing to do".
   */
  public function request(): ?DataRequest {
    return $this->plan->requests[$this->requestIndex] ?? NULL;
  }

  /**
   * Returns the same task as the given attempt, due at the given time.
   *
   * @param int $attempt
   *   The number of the next attempt.
   * @param int $notBefore
   *   When it may run.
   */
  public function nextAttempt(int $attempt, int $notBefore): self {
    return new self($this->taskId, $this->plan, $this->requestIndex, $attempt, $notBefore, $this->runId, $this->version);
  }

  /**
   * Returns what the task is for, to put in a log message.
   *
   * It holds codes and periods only: nothing about the site or a person.
   */
  public function scope(): string {
    $request = $this->request();
    if ($request === NULL) {
      return sprintf('request %d, which the plan does not have', $this->requestIndex);
    }
    $period = match (TRUE) {
      $request->periodFrom === NULL => 'every period',
      $request->periodTo === NULL, $request->periodTo === $request->periodFrom => $request->periodFrom,
      default => $request->periodFrom . ' to ' . $request->periodTo,
    };
    return sprintf(
      '%s for %d area(s) (%s), %s',
      implode(', ', $request->indicators),
      count($request->areas),
      implode(', ', array_slice($request->areas, 0, 5)) . (count($request->areas) > 5 ? ', ...' : ''),
      $period,
    );
  }

}
