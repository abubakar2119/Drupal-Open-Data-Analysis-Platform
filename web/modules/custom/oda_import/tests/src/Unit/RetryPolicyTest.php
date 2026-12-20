<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_import\Queue\RetryPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests how often a failed request is tried again, and how long it waits.
 */
#[Group('oda_import')]
class RetryPolicyTest extends UnitTestCase {

  /**
   * Returns a policy whose jitter picks the given end of its range.
   *
   * @param bool $low
   *   TRUE for the shortest wait it may give, FALSE for the longest.
   * @param int $attempts
   *   Attempts in all.
   * @param int $first
   *   The wait after the first failure.
   * @param int $max
   *   The longest wait.
   */
  private static function policy(bool $low = TRUE, int $attempts = 4, int $first = 60, int $max = 3600): RetryPolicy {
    return new RetryPolicy($attempts, $first, $max, static fn (int $from, int $to): int => $low ? $from : $to);
  }

  /**
   * Tests that the attempts are bounded.
   */
  public function testAttemptsAreBounded(): void {
    $policy = self::policy(attempts: 3);

    $this->assertTrue($policy->mayRetry(1));
    $this->assertTrue($policy->mayRetry(2));
    $this->assertFalse($policy->mayRetry(3), 'The third attempt is the last.');
    $this->assertFalse($policy->mayRetry(4));
  }

  /**
   * Tests that one attempt means no retry at all.
   */
  public function testOneAttemptMeansNoRetry(): void {
    $this->assertFalse(self::policy(attempts: 1)->mayRetry(1));
  }

  /**
   * The wait after each attempt, shortest and longest.
   *
   * @return array<string, array{int, int, int}>
   *   The attempt, then the shortest and the longest wait it may give.
   */
  public static function waits(): array {
    return [
      // The wait doubles, and half of it is fixed: 60, 120, 240, 480.
      'after the first failure' => [1, 30, 60],
      'after the second' => [2, 60, 120],
      'after the third' => [3, 120, 240],
      'after the fourth' => [4, 240, 480],
    ];
  }

  /**
   * Tests that the wait doubles and that half of it is random.
   */
  #[DataProvider('waits')]
  public function testWaitDoublesAndIsHalfRandom(int $attempt, int $shortest, int $longest): void {
    $this->assertSame($shortest, self::policy()->delayAfter($attempt));
    $this->assertSame($longest, self::policy(low: FALSE)->delayAfter($attempt));
  }

  /**
   * Tests that the wait never grows past the cap.
   */
  public function testWaitIsCapped(): void {
    $policy = self::policy(low: FALSE, attempts: 40, first: 60, max: 300);

    $this->assertSame(240, $policy->delayAfter(3));
    $this->assertSame(300, $policy->delayAfter(4), 'Capped, not 480.');
    $this->assertSame(300, $policy->delayAfter(30), 'Still capped, and nothing overflowed.');
  }

  /**
   * Tests that a real wait is inside the range, and is not always the same.
   *
   * This is the only test that uses the real randomness.
   */
  public function testRealWaitIsInsideTheRange(): void {
    $policy = new RetryPolicy(4, 60, 3600);

    $waits = [];
    for ($i = 0; $i < 30; $i++) {
      $wait = $policy->delayAfter(2);
      $this->assertGreaterThanOrEqual(60, $wait);
      $this->assertLessThanOrEqual(120, $wait);
      $waits[$wait] = TRUE;
    }

    $this->assertGreaterThan(1, count($waits), 'Two items that failed together do not come back in the same second.');
  }

  /**
   * Tests that a wait the source asks for is used as it is, within the cap.
   */
  public function testWaitAskedForByTheSourceIsUsed(): void {
    $policy = self::policy(low: FALSE, max: 300);

    $this->assertSame(15, $policy->delayAfter(1, 15), 'No jitter: the source said when.');
    $this->assertSame(300, $policy->delayAfter(1, 9000), 'Still inside the cap.');
    $this->assertSame(60, $policy->delayAfter(1, 0), 'A nonsense wait is ignored.');
    $this->assertSame(60, $policy->delayAfter(1, NULL), 'And so is none.');
  }

  /**
   * Tests that the policy refuses numbers that make no sense.
   */
  public function testRefusesNumbersThatMakeNoSense(): void {
    foreach ([[0, 60, 3600], [4, 0, 3600], [4, 600, 60]] as [$attempts, $first, $max]) {
      try {
        new RetryPolicy($attempts, $first, $max);
        $this->fail(sprintf('A policy of %d, %d, %d was accepted.', $attempts, $first, $max));
      }
      catch (\InvalidArgumentException $e) {
        $this->assertNotSame('', $e->getMessage());
      }
    }
  }

  /**
   * Tests that an attempt is counted from one.
   */
  public function testAttemptIsCountedFromOne(): void {
    $this->expectException(\InvalidArgumentException::class);
    self::policy()->delayAfter(0);
  }

}
