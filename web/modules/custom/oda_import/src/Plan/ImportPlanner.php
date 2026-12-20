<?php

declare(strict_types=1);

namespace Drupal\oda_import\Plan;

use Drupal\oda_core\DataProviderManager;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Mapping\EntityIdMapperInterface;
use Drupal\oda_core\Mapping\MappingFailure;
use Drupal\oda_core\Mapping\MappingResult;
use Drupal\oda_core\Metadata\MetadataAwareProviderInterface;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Metadata\MetadataFailure;
use Drupal\oda_core\Metadata\MetadataProblem;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Sync\EntryStatus;
use Drupal\oda_import\Sync\MetadataEntry;
use Drupal\oda_import\Sync\MetadataSynchronizer;
use Drupal\oda_import\Sync\SyncReport;

/**
 * Prepares an import of observations, and fetches and stores none.
 *
 * Given a provider and what is wanted (indicators, areas, a period), it:
 * 1. asks the provider whether it accepts the request, and refuses the whole
 *    request if it does not, before anything is sent or stored;
 * 2. asks the provider to describe the areas and indicators involved (this may
 *    use the network, and a failure ends the planning with nothing stored);
 * 3. makes sure an entity exists for each of them (MetadataSynchronizer);
 * 4. looks every code up again, to be sure of the IDs that observation rows
 *    will hold: the lookup is a plain query and keeps nothing, so asking again
 *    is all it takes for a mapping to be fresh;
 * 5. returns the plan.
 *
 * It does not know any provider. Everything specific to a source, such as how
 * it names areas, comes back from the provider as neutral descriptions. A
 * provider that cannot describe its metadata is refused with a message.
 *
 * It stores nothing except the entities of step 3, and no observation: it does
 * not use the observation storage, a queue, cron or a run record. A dry run
 * does not even do step 3.
 *
 * How it fails:
 * - A request that the provider does not accept, an unknown provider and a
 *   provider without the capability throw InvalidRequestException.
 * - A source that cannot be reached, or an answer that cannot be used, throws
 *   what the provider threw (TransportException, InvalidResponseException).
 *   Whether to try again is for the caller: the exception says if it could
 *   help, and nothing was stored.
 * - A code that the source does not know, or that cannot be stored, is not an
 *   exception: it is an entry of the plan with its reason, and the plan covers
 *   the rest.
 */
final class ImportPlanner {

  /**
   * Constructs the planner.
   *
   * @param \Drupal\oda_core\DataProviderManager $providers
   *   Finds providers by ID.
   * @param \Drupal\oda_import\Sync\MetadataSynchronizer $synchronizer
   *   Stores the missing areas and indicators.
   * @param \Drupal\oda_core\Mapping\EntityIdMapperInterface $mapper
   *   Finds the stored entities of codes. It only reads.
   */
  public function __construct(
    private readonly DataProviderManager $providers,
    private readonly MetadataSynchronizer $synchronizer,
    private readonly EntityIdMapperInterface $mapper,
  ) {}

  /**
   * Plans an import.
   *
   * @param string $provider
   *   The ID of the provider.
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   What to import, in all: observations of the indicators, for the areas,
   *   for the period. It may name several indicators. Each becomes one request
   *   of the plan.
   * @param bool $dryRun
   *   TRUE to see what would be stored and store nothing. The plan of a dry run
   *   cannot be run.
   *
   * @return \Drupal\oda_import\Plan\ImportPlan
   *   The plan.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If the provider does not exist, cannot describe its metadata, or does not
   *   accept the request. Nothing was sent or stored.
   * @throws \Drupal\oda_core\Exception\TransportException
   *   If the source could not be reached. Nothing was stored.
   * @throws \Drupal\oda_core\Exception\InvalidResponseException
   *   If an answer of the source cannot be used. Nothing was stored.
   * @throws \Drupal\oda_import\Sync\MetadataSyncException
   *   If storing the missing entities failed. Nothing was stored.
   */
  public function plan(string $provider, DataRequest $scope, bool $dryRun = FALSE): ImportPlan {
    $warnings = [];
    $source = $this->provider($provider);
    $scope = $this->checkedScope($source, $scope, $warnings);

    // The one use of the network. Nothing is stored before it has succeeded.
    $described = $source->describeMetadata($scope);
    if ($described->provider !== $provider) {
      throw new InvalidResponseException(sprintf('The provider "%s" described its metadata as the one of "%s", so it was not used.', $provider, $this->printable($described->provider)));
    }
    $description = $this->accounted($this->relevant($described, $scope, $warnings), $scope);

    $report = $this->synchronizer->synchronize($description, $dryRun);
    [$areas, $indicators] = $dryRun ? [$report->areas, $report->indicators] : $this->refreshed($report);

    return $this->build($provider, $scope, $dryRun, $areas, $indicators, $description, $report, $warnings);
  }

  /**
   * Finds the provider and checks that it can be planned for.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If it does not exist, cannot describe metadata or has no observations.
   */
  private function provider(string $id): MetadataAwareProviderInterface {
    if ($id === '' || !$this->providers->hasDefinition($id)) {
      throw new InvalidRequestException([sprintf('The provider "%s" does not exist.', $this->printable($id))]);
    }
    $provider = $this->providers->createInstance($id);
    if (!$provider instanceof MetadataAwareProviderInterface) {
      throw new InvalidRequestException([sprintf('The provider "%s" cannot describe its areas and indicators, so an import cannot be planned for it.', $id)]);
    }
    if (!in_array(DataKind::Observations, $provider->getSupportedKinds(), TRUE)) {
      throw new InvalidRequestException([sprintf('The provider "%s" does not supply observations.', $id)]);
    }
    return $provider;
  }

  /**
   * Checks what was asked for, and removes repeated codes.
   *
   * The provider decides what it accepts. Each indicator is checked on its own,
   * as the request it will become, because that is the form in which it will be
   * sent: a scope with several indicators is not a request that a provider has
   * to accept as it is.
   *
   * @param \Drupal\oda_core\Metadata\MetadataAwareProviderInterface $provider
   *   The provider.
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   What was asked for.
   * @param list<string> $warnings
   *   Receives a sentence for each repeated code.
   *
   * @return \Drupal\oda_core\Model\DataRequest
   *   The scope, with each code once.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   With every problem found, if anything is not acceptable.
   */
  private function checkedScope(MetadataAwareProviderInterface $provider, DataRequest $scope, array &$warnings): DataRequest {
    if ($scope->kind !== DataKind::Observations) {
      throw new InvalidRequestException([sprintf('An import is planned for observations, but the request is for %s.', $scope->kind->value)]);
    }

    $indicators = array_values(array_unique($scope->indicators));
    $areas = array_values(array_unique($scope->areas));
    if (count($indicators) < count($scope->indicators)) {
      $warnings[] = sprintf('%d repeated indicator codes were counted once.', count($scope->indicators) - count($indicators));
    }
    if (count($areas) < count($scope->areas)) {
      $warnings[] = sprintf('%d repeated area codes were counted once.', count($scope->areas) - count($areas));
    }

    $problems = [];
    if ($indicators === []) {
      $problems['At least one indicator code is required.'] = 'At least one indicator code is required.';
    }
    if ($areas === []) {
      $problems['At least one area code is required.'] = 'At least one area code is required.';
    }
    foreach ($indicators as $code) {
      try {
        $provider->validateRequest(new DataRequest(DataKind::Observations, $areas, [$code], $scope->periodFrom, $scope->periodTo, 1, $scope->perPage, $scope->options));
      }
      catch (InvalidRequestException $e) {
        foreach ($e->problems as $problem) {
          $problems[$problem] = $problem;
        }
      }
    }
    if ($problems !== []) {
      throw new InvalidRequestException(array_values($problems));
    }

    return new DataRequest(DataKind::Observations, $areas, $indicators, $scope->periodFrom, $scope->periodTo, 1, $scope->perPage, $scope->options);
  }

  /**
   * Keeps what the request asked for, and sets aside the rest.
   *
   * A provider describes what it was asked about. A description of something
   * else is ignored, so that no entity is created for a thing nobody asked for.
   *
   * @param \Drupal\oda_core\Metadata\MetadataDescription $description
   *   What the provider said.
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   What was asked for.
   * @param list<string> $warnings
   *   Receives a sentence about what was set aside.
   */
  private function relevant(MetadataDescription $description, DataRequest $scope, array &$warnings): MetadataDescription {
    $asked_areas = array_fill_keys($scope->areas, TRUE);
    $asked_indicators = array_fill_keys($scope->indicators, TRUE);

    $set_aside = [];
    $areas = [];
    foreach ($description->areas as $area) {
      // An area that the request named must be one of the names. An area with
      // no name was found by a request for every area, which is allowed.
      if ($area->requested !== NULL && !isset($asked_areas[$area->requested])) {
        $set_aside[] = $area->code;
        continue;
      }
      $areas[] = $area;
    }
    $indicators = [];
    foreach ($description->indicators as $indicator) {
      if (!isset($asked_indicators[$indicator->code])) {
        $set_aside[] = $indicator->code;
        continue;
      }
      $indicators[] = $indicator;
    }

    if ($set_aside !== []) {
      $warnings[] = sprintf('The provider described %d areas or indicators that were not asked for (%s). They were ignored.', count($set_aside), implode(', ', array_slice(array_map($this->printable(...), $set_aside), 0, 5)) . (count($set_aside) > 5 ? ', ...' : ''));
    }
    return new MetadataDescription($description->provider, $areas, $indicators, $description->problems, $description->warnings);
  }

  /**
   * Makes sure that everything that was asked for is told about.
   *
   * A provider describes each area and indicator, or reports it as a problem
   * with its reason (see MetadataAwareProviderInterface). One that does neither
   * would make a code disappear from the plan without a trace. Such a code is
   * reported here as unknown, so that every code of the request has an entry.
   *
   * A name is told about when a description carries it as its name in the
   * request, its code or one of its aliases (the two names of one area are one
   * area), or when a problem is about it. A request for every area is answered
   * with descriptors that have no request name: then the names of the scope are
   * the provider's word for it, not codes, and are not checked.
   *
   * @param \Drupal\oda_core\Metadata\MetadataDescription $description
   *   What the provider said.
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   What was asked for.
   */
  private function accounted(MetadataDescription $description, DataRequest $scope): MetadataDescription {
    $areas = [];
    $every_area = FALSE;
    foreach ($description->areas as $area) {
      $every_area = $every_area || $area->requested === NULL;
      foreach ([$area->requested, $area->code, ...$area->aliases] as $name) {
        if ($name !== NULL) {
          $areas[$name] = TRUE;
        }
      }
    }
    $indicators = [];
    foreach ($description->indicators as $indicator) {
      $indicators[$indicator->code] = TRUE;
    }
    foreach ($description->problems as $problem) {
      if ($problem->kind === DataKind::Areas) {
        $areas[$problem->requested] = TRUE;
      }
      else {
        $indicators[$problem->requested] = TRUE;
      }
    }

    $silent = [];
    foreach ($every_area ? [] : $scope->areas as $code) {
      if (!isset($areas[$code])) {
        $silent[] = new MetadataProblem(DataKind::Areas, $code, MetadataFailure::Unknown, sprintf('The provider neither described the area "%s" nor said why it could not.', $this->printable($code)));
      }
    }
    foreach ($scope->indicators as $code) {
      if (!isset($indicators[$code])) {
        $silent[] = new MetadataProblem(DataKind::Indicators, $code, MetadataFailure::Unknown, sprintf('The provider neither described the indicator "%s" nor said why it could not.', $this->printable($code)));
      }
    }

    if ($silent === []) {
      return $description;
    }
    return new MetadataDescription(
      $description->provider,
      $description->areas,
      $description->indicators,
      [...$description->problems, ...$silent],
      $description->warnings,
    );
  }

  /**
   * Looks the stored entities up again, after the synchronization.
   *
   * This is the mapping that observation rows will rely on, so it is made after
   * the entities were stored and not taken from what was stored. It also
   * catches the unlikely case that the entities changed in between.
   *
   * @return array{0: list<\Drupal\oda_import\Sync\MetadataEntry>, 1: list<\Drupal\oda_import\Sync\MetadataEntry>}
   *   The area entries and the indicator entries.
   */
  private function refreshed(SyncReport $report): array {
    $area_codes = $this->storedCodes($report->areas);
    $indicator_codes = $this->storedCodes($report->indicators);
    $area_map = $area_codes === [] ? NULL : $this->mapper->mapAreas($area_codes);
    $indicator_map = $indicator_codes === [] ? NULL : $this->mapper->mapIndicators($report->provider, $indicator_codes);

    return [
      array_map(fn (MetadataEntry $entry): MetadataEntry => $this->checked($entry, $area_map), $report->areas),
      array_map(fn (MetadataEntry $entry): MetadataEntry => $this->checked($entry, $indicator_map), $report->indicators),
    ];
  }

  /**
   * Returns the codes of the entries that have a stored entity.
   *
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $entries
   *   The entries.
   *
   * @return list<string>
   *   The codes.
   */
  private function storedCodes(array $entries): array {
    $codes = [];
    foreach ($entries as $entry) {
      if ($entry->status->hasEntity() && $entry->code !== NULL) {
        $codes[] = $entry->code;
      }
    }
    return $codes;
  }

  /**
   * Compares an entry with what a new lookup finds, and corrects it.
   */
  private function checked(MetadataEntry $entry, ?MappingResult $map): MetadataEntry {
    if ($map === NULL || $entry->code === NULL || !$entry->status->hasEntity()) {
      return $entry;
    }

    $id = $map->id($entry->code);
    if ($id === $entry->entityId) {
      return $entry;
    }
    if ($id !== NULL) {
      return $entry->with($entry->status, $entry->message, $id, [sprintf('The entity of %s was %d when it was stored and is %d now. The new ID is used.', $entry->code, $entry->entityId ?? 0, $id)]);
    }

    $failure = $map->problem($entry->code);
    $status = match ($failure?->reason) {
      MappingFailure::Ambiguous => EntryStatus::Ambiguous,
      MappingFailure::CaseMismatch => EntryStatus::CaseMismatch,
      default => EntryStatus::Unknown,
    };
    return $entry->with($status, sprintf('%s was stored, but looking it up afterwards found: %s', $entry->code, $failure->message ?? 'nothing.'));
  }

  /**
   * Puts the plan together.
   *
   * @param string $provider
   *   The provider's ID.
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   What was asked for, with each code once.
   * @param bool $dryRun
   *   Whether nothing was stored on purpose.
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $areas
   *   The area entries, as they stand after the synchronization.
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $indicators
   *   The indicator entries.
   * @param \Drupal\oda_core\Metadata\MetadataDescription $description
   *   What the provider said, without what was not asked for.
   * @param \Drupal\oda_import\Sync\SyncReport $report
   *   What the synchronization did.
   * @param list<string> $warnings
   *   The warnings so far.
   */
  private function build(string $provider, DataRequest $scope, bool $dryRun, array $areas, array $indicators, MetadataDescription $description, SyncReport $report, array $warnings): ImportPlan {
    $usable_areas = array_values(array_filter($areas, static fn (MetadataEntry $entry): bool => $entry->status->isUsable()));
    $usable_indicators = array_values(array_filter($indicators, static fn (MetadataEntry $entry): bool => $entry->status->isUsable()));

    // A request for every area is answered with areas that have no name from
    // the request: the scope holds the provider's own word for them.
    $every_area = FALSE;
    foreach ($description->areas as $area) {
      $every_area = $every_area || $area->requested === NULL;
    }

    // The areas to ask for are the names of the scope that lead to an area that
    // can be stored, once each, in the order of the scope. Two names of one
    // area are one entry, so the second is not asked for again.
    $usable_names = [];
    foreach ($usable_areas as $entry) {
      $usable_names[$entry->requested] = TRUE;
    }
    $request_areas = $every_area
      ? $scope->areas
      : array_values(array_filter($scope->areas, static fn (string $name): bool => isset($usable_names[$name])));

    $left_out = count($areas) - count($usable_areas);
    if ($every_area && $left_out > 0) {
      $warnings[] = sprintf('%d of the areas that the request for every area covers cannot be stored. Their observations will be left out of the import.', $left_out);
    }

    // Nothing is planned when no area can be stored: the observations could
    // not be given an area.
    $requests = [];
    if ($request_areas !== [] && $usable_areas !== []) {
      foreach ($usable_indicators as $entry) {
        if ($entry->code !== NULL) {
          $requests[] = new DataRequest(DataKind::Observations, $request_areas, [$entry->code], $scope->periodFrom, $scope->periodTo, 1, $scope->perPage, $scope->options);
        }
      }
    }

    $periods = PeriodSpan::count($scope->periodFrom, $scope->periodTo);
    $expected = new ObservationScope(
      count($usable_indicators),
      count($usable_areas),
      $every_area,
      $scope->periodFrom,
      $scope->periodTo,
      $periods,
      count($requests),
      $periods === NULL ? NULL : count($usable_indicators) * count($usable_areas) * $periods,
    );

    $problems = count($areas) + count($indicators) - count($usable_areas) - count($usable_indicators);
    $status = match (TRUE) {
      $requests === [] => PlanStatus::Blocked,
      $problems > 0 => PlanStatus::Partial,
      default => PlanStatus::Ready,
    };

    return new ImportPlan(
      $provider,
      $scope,
      $status,
      $dryRun,
      $areas,
      $indicators,
      $requests,
      $expected,
      $description,
      array_values(array_unique([...$warnings, ...$description->warnings, ...$report->warnings])),
    );
  }

  /**
   * Returns text that is safe to show in a message.
   */
  private function printable(string $text): string {
    $clean = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    return strlen($clean) > 40 ? substr($clean, 0, 40) . '...' : $clean;
  }

}
