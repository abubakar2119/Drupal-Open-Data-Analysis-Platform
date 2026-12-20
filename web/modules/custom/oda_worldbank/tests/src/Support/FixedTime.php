<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Support;

use Drupal\Component\Datetime\TimeInterface;

/**
 * A clock that always says the same time, so tests can compare exact values.
 */
final class FixedTime implements TimeInterface {

  /**
   * The time every test uses, as a Unix timestamp (2027-01-15 08:00:00 UTC).
   */
  public const NOW = 1800000000;

  /**
   * Constructs the clock.
   *
   * @param int $now
   *   The time to report.
   */
  public function __construct(private readonly int $now = self::NOW) {}

  /**
   * {@inheritdoc}
   */
  public function getRequestTime(): int {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime(): float {
    return (float) $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    return (float) $this->now;
  }

}
