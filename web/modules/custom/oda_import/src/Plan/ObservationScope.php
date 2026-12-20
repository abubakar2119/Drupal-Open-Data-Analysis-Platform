<?php

declare(strict_types=1);

namespace Drupal\oda_import\Plan;

/**
 * How much data a plan expects to import, at most.
 *
 * It is a ceiling worked out from the plan and not a promise: a source may have
 * no value for some indicator, area and period. It lets whoever runs the import
 * size the work before any observation is fetched.
 */
final readonly class ObservationScope {

  /**
   * Constructs the scope.
   *
   * @param int $indicators
   *   How many indicators can be imported.
   * @param int $areas
   *   How many areas can be imported. For a request for every area, it is the
   *   number of areas the provider has that can be stored.
   * @param bool $everyArea
   *   Whether the request asks for every area the provider has.
   * @param string|null $periodFrom
   *   The first period of the request, or NULL when it names none.
   * @param string|null $periodTo
   *   The last period of the request.
   * @param int|null $periods
   *   How many periods that is, or NULL when it cannot be known.
   * @param int $requests
   *   How many requests the plan holds.
   * @param int|null $maxObservations
   *   The most observations the import can bring: indicators times areas times
   *   periods. NULL when the number of periods is unknown.
   */
  public function __construct(
    public int $indicators,
    public int $areas,
    public bool $everyArea,
    public ?string $periodFrom,
    public ?string $periodTo,
    public ?int $periods,
    public int $requests,
    public ?int $maxObservations,
  ) {}

  /**
   * Returns the scope as plain data.
   *
   * @return array<string, mixed>
   *   The scope.
   */
  public function toArray(): array {
    return [
      'indicators' => $this->indicators,
      'areas' => $this->areas,
      'every_area' => $this->everyArea,
      'period_from' => $this->periodFrom,
      'period_to' => $this->periodTo,
      'periods' => $this->periods,
      'requests' => $this->requests,
      'max_observations' => $this->maxObservations,
    ];
  }

}
