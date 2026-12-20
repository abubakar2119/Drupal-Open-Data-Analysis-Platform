<?php

declare(strict_types=1);

namespace Drupal\oda_import\Plan;

use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;

/**
 * What a future import of observations will do, worked out without doing it.
 *
 * A plan holds, for everything an import was asked to cover:
 * - what became of each area and indicator: reused, created, or why it cannot
 *   be used;
 * - the entity IDs, which are what observation rows hold instead of codes;
 * - the requests to send, one for each indicator that can be imported, which
 *   are the units a queue worker takes one at a time;
 * - the most observations the import can bring.
 *
 * It is plain data. It holds no service and no connection, and it can be turned
 * into an array (toArray()) to be shown or kept. It contains no observation:
 * planning fetches and stores none.
 */
final readonly class ImportPlan {

  /**
   * The entity ID of each area that is stored, by the code it is stored under.
   *
   * @var array<array-key, int>
   */
  private array $areaIds;

  /**
   * The entity ID of each indicator that is stored, by its code.
   *
   * @var array<array-key, int>
   */
  private array $indicatorIds;

  /**
   * Constructs a plan.
   *
   * @param string $provider
   *   The provider the plan is for.
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   What was asked for, with repeated codes removed.
   * @param \Drupal\oda_import\Plan\PlanStatus $status
   *   Whether the plan covers all of it.
   * @param bool $dryRun
   *   Whether nothing was stored on purpose. The entities that are missing do
   *   not exist yet, and the plan cannot be run.
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $areas
   *   One entry for each area that was asked for, or that a request for every
   *   area found.
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $indicators
   *   One entry for each indicator that was asked for.
   * @param list<\Drupal\oda_core\Model\DataRequest> $requests
   *   The requests of the import, one for each indicator that can be imported.
   * @param \Drupal\oda_import\Plan\ObservationScope $expected
   *   How much the import can bring, at most.
   * @param \Drupal\oda_core\Metadata\MetadataDescription $metadata
   *   What the provider said, to give back to the provider when it normalizes
   *   what it fetched.
   * @param list<string> $warnings
   *   Anything worth knowing that did not stop the plan.
   */
  public function __construct(
    public string $provider,
    public DataRequest $scope,
    public PlanStatus $status,
    public bool $dryRun,
    public array $areas,
    public array $indicators,
    public array $requests,
    public ObservationScope $expected,
    public MetadataDescription $metadata,
    public array $warnings = [],
  ) {
    $area_ids = [];
    foreach ($areas as $entry) {
      if ($entry->code !== NULL && $entry->entityId !== NULL) {
        $area_ids[$entry->code] = $entry->entityId;
      }
    }
    $indicator_ids = [];
    foreach ($indicators as $entry) {
      if ($entry->code !== NULL && $entry->entityId !== NULL) {
        $indicator_ids[$entry->code] = $entry->entityId;
      }
    }
    $this->areaIds = $area_ids;
    $this->indicatorIds = $indicator_ids;
  }

  /**
   * Returns the entity ID of an area, by the code it is stored under.
   */
  public function areaId(string $code): ?int {
    return $this->areaIds[$code] ?? NULL;
  }

  /**
   * Returns the entity ID of an indicator, by its code.
   */
  public function indicatorId(string $code): ?int {
    return $this->indicatorIds[$code] ?? NULL;
  }

  /**
   * Tells whether the plan can be run: it is not a preview, and holds work.
   */
  public function isExecutable(): bool {
    return !$this->dryRun && $this->status !== PlanStatus::Blocked && $this->requests !== [];
  }

  /**
   * Returns the entries that cannot be used, areas first.
   *
   * @return list<\Drupal\oda_import\Sync\MetadataEntry>
   *   The unresolved and ambiguous ones, and the others that cannot be used.
   */
  public function problems(): array {
    return array_values(array_filter(
      [...$this->areas, ...$this->indicators],
      static fn (MetadataEntry $entry): bool => !$entry->status->isUsable(),
    ));
  }

  /**
   * Counts what became of the areas or of the indicators.
   *
   * @param bool $areas
   *   TRUE to count the areas, FALSE to count the indicators.
   *
   * @return array<string, int>
   *   The number of entries with each status.
   */
  public function counts(bool $areas): array {
    $counts = [];
    foreach (EntryStatus::cases() as $status) {
      $counts[$status->value] = 0;
    }
    foreach ($areas ? $this->areas : $this->indicators as $entry) {
      $counts[$entry->status->value]++;
    }
    return $counts;
  }

  /**
   * Returns the plan as plain data, to show or to keep.
   *
   * @return array<string, mixed>
   *   The plan.
   */
  public function toArray(): array {
    return [
      'provider' => $this->provider,
      'status' => $this->status->value,
      'dry_run' => $this->dryRun,
      'executable' => $this->isExecutable(),
      'scope' => [
        'indicators' => $this->scope->indicators,
        'areas' => $this->scope->areas,
        'period_from' => $this->scope->periodFrom,
        'period_to' => $this->scope->periodTo,
        'per_page' => $this->scope->perPage,
        'options' => $this->scope->options,
      ],
      'summary' => [
        'areas' => $this->counts(TRUE),
        'indicators' => $this->counts(FALSE),
      ],
      'areas' => array_map(static fn (MetadataEntry $entry): array => $entry->toArray(), $this->areas),
      'indicators' => array_map(static fn (MetadataEntry $entry): array => $entry->toArray(), $this->indicators),
      'requests' => array_map(
        static fn (DataRequest $request): array => [
          'indicators' => $request->indicators,
          'areas' => $request->areas,
          'period_from' => $request->periodFrom,
          'period_to' => $request->periodTo,
          'per_page' => $request->perPage,
          'options' => $request->options,
        ],
        $this->requests,
      ),
      'expected' => $this->expected->toArray(),
      'warnings' => $this->warnings,
    ];
  }

}
