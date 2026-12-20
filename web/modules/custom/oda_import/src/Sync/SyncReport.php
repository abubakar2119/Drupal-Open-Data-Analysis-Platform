<?php

declare(strict_types=1);

namespace Drupal\oda_import\Sync;

use Drupal\oda_core\Model\DataKind;

/**
 * What a synchronization did, for every area and indicator it was given.
 */
final readonly class SyncReport {

  /**
   * Constructs a report.
   *
   * @param string $provider
   *   The provider whose metadata was synchronized.
   * @param bool $dryRun
   *   Whether nothing was stored on purpose.
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $areas
   *   One entry for each area.
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $indicators
   *   One entry for each indicator.
   * @param list<string> $warnings
   *   Anything worth knowing that is not about one entry.
   */
  public function __construct(
    public string $provider,
    public bool $dryRun,
    public array $areas,
    public array $indicators,
    public array $warnings = [],
  ) {}

  /**
   * Counts the entries of a kind that have a status.
   *
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   DataKind::Areas or DataKind::Indicators.
   * @param \Drupal\oda_import\Sync\EntryStatus $status
   *   The status.
   *
   * @throws \InvalidArgumentException
   *   If the kind is not areas or indicators: nothing else is in a report.
   */
  public function count(DataKind $kind, EntryStatus $status): int {
    $entries = match ($kind) {
      DataKind::Areas => $this->areas,
      DataKind::Indicators => $this->indicators,
      DataKind::Observations => throw new \InvalidArgumentException('A report holds areas and indicators, not observations.'),
    };
    return count(array_filter($entries, static fn (MetadataEntry $entry): bool => $entry->status === $status));
  }

  /**
   * Returns how many entities were stored, of both kinds.
   */
  public function createdCount(): int {
    return $this->count(DataKind::Areas, EntryStatus::Created) + $this->count(DataKind::Indicators, EntryStatus::Created);
  }

  /**
   * Returns how many entries cannot be used.
   */
  public function problemCount(): int {
    $problems = 0;
    foreach ([...$this->areas, ...$this->indicators] as $entry) {
      if (!$entry->status->isUsable()) {
        $problems++;
      }
    }
    return $problems;
  }

  /**
   * Returns the counts of every status for each kind.
   *
   * @return array{areas: array<string, int>, indicators: array<string, int>}
   *   For each kind, how many entries have each status.
   */
  public function counts(): array {
    $counts = ['areas' => [], 'indicators' => []];
    foreach (EntryStatus::cases() as $status) {
      $counts['areas'][$status->value] = $this->count(DataKind::Areas, $status);
      $counts['indicators'][$status->value] = $this->count(DataKind::Indicators, $status);
    }
    return $counts;
  }

  /**
   * Returns the whole outcome in one sentence.
   */
  public function summary(): string {
    $parts = [];
    foreach (['areas' => DataKind::Areas, 'indicators' => DataKind::Indicators] as $label => $kind) {
      $says = [];
      foreach (EntryStatus::cases() as $status) {
        $count = $this->count($kind, $status);
        if ($count > 0) {
          $says[] = sprintf('%d %s', $count, str_replace('_', ' ', $status->value));
        }
      }
      $parts[] = sprintf('%s: %s', $label, $says === [] ? 'none' : implode(', ', $says));
    }
    return sprintf('%s metadata of %s (%s)', $this->dryRun ? 'Previewed' : 'Synchronized', $this->provider, implode('; ', $parts));
  }

}
