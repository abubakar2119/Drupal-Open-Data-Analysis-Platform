<?php

declare(strict_types=1);

namespace Drupal\oda_import\Queue;

/**
 * How often a failed request is tried again, and how long the wait is.
 *
 * The waits are shaped by what the source actually does. A real outage of the
 * World Bank data service was measured on 2026-12-18: for about six minutes
 * every data request first hung without a byte and then answered HTTP 502
 * within a second, while the metadata service answered normally; it then
 * recovered by itself, and ordinary requests took 15 to 39 seconds again. So a
 * retry a second later is worth nothing and a retry some minutes later is worth
 * a great deal, and the first wait is a minute rather than a moment.
 *
 * The wait doubles for each attempt and is capped. Half of it is fixed and half
 * is random ("equal jitter"), so that many items that failed together do not
 * all come back in the same second, while no wait is ever near zero.
 *
 * The number of attempts is bounded, so an item cannot be retried for ever.
 */
final readonly class RetryPolicy {

  /**
   * Attempts in all, the first one included.
   */
  public const DEFAULT_MAX_ATTEMPTS = 4;

  /**
   * The wait after the first failure, in seconds, before jitter.
   */
  public const DEFAULT_FIRST_DELAY = 60;

  /**
   * The longest wait, in seconds, however many attempts have failed.
   */
  public const DEFAULT_MAX_DELAY = 3600;

  /**
   * Constructs a policy.
   *
   * @param int $maxAttempts
   *   How many attempts a request gets in all. 1 means no retry.
   * @param int $firstDelay
   *   The wait after the first failure, in seconds.
   * @param int $maxDelay
   *   The longest wait, in seconds.
   * @param \Closure(int, int): int|null $random
   *   Returns a number between its two arguments. Only a test passes one, so
   *   that the wait can be known exactly; otherwise random_int is used.
   *
   * @throws \InvalidArgumentException
   *   If the numbers do not make sense.
   */
  public function __construct(
    public int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
    public int $firstDelay = self::DEFAULT_FIRST_DELAY,
    public int $maxDelay = self::DEFAULT_MAX_DELAY,
    private ?\Closure $random = NULL,
  ) {
    if ($maxAttempts < 1) {
      throw new \InvalidArgumentException('A request must get at least one attempt.');
    }
    if ($firstDelay < 1) {
      throw new \InvalidArgumentException('The first wait must be at least a second.');
    }
    if ($maxDelay < $firstDelay) {
      throw new \InvalidArgumentException('The longest wait cannot be shorter than the first one.');
    }
  }

  /**
   * Tells whether a request that has failed this often may be tried again.
   *
   * @param int $attempt
   *   The attempt that has just failed, counted from 1.
   */
  public function mayRetry(int $attempt): bool {
    return $attempt < $this->maxAttempts;
  }

  /**
   * Returns how long to wait before the attempt after this one, in seconds.
   *
   * @param int $attempt
   *   The attempt that has just failed, counted from 1.
   * @param int|null $askedFor
   *   A wait the source itself asked for, in seconds, when it says so (an HTTP
   *   Retry-After header). It is then used as it is, within the cap, because a
   *   source that says when to come back knows better than any guess, and it is
   *   not jittered. No provider of this platform supplies one today: the World
   *   Bank sent no Retry-After, not even with its 502s, and the neutral
   *   TransportException has no field to carry one. This argument is where such
   *   a hint arrives if one is ever added.
   *
   * @throws \InvalidArgumentException
   *   If the attempt is not a real attempt.
   */
  public function delayAfter(int $attempt, ?int $askedFor = NULL): int {
    if ($attempt < 1) {
      throw new \InvalidArgumentException('An attempt is counted from 1.');
    }
    if ($askedFor !== NULL && $askedFor > 0) {
      return min($askedFor, $this->maxDelay);
    }

    // Doubling, capped. The shift is bounded so it cannot overflow.
    $doublings = min($attempt - 1, 20);
    $cap = min($this->firstDelay * (2 ** $doublings), $this->maxDelay);
    $fixed = intdiv($cap, 2);
    $random = $this->random ?? static fn (int $low, int $high): int => random_int($low, $high);
    return $fixed + $random(0, $cap - $fixed);
  }

}
