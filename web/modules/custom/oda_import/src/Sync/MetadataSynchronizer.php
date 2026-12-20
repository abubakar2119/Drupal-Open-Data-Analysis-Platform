<?php

declare(strict_types=1);

namespace Drupal\oda_import\Sync;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\oda_core\Entity\Area;
use Drupal\oda_core\Mapping\EntityIdMapperInterface;
use Drupal\oda_core\Mapping\MappingFailure;
use Drupal\oda_core\Mapping\MappingResult;
use Drupal\oda_core\Metadata\AreaDescriptor;
use Drupal\oda_core\Metadata\IndicatorDescriptor;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Metadata\MetadataFailure;
use Drupal\oda_core\Metadata\MetadataProblem;
use Drupal\oda_core\Model\DataKind;
use Psr\Log\LoggerInterface;

/**
 * Stores the areas and indicators that a provider described, once each.
 *
 * This is the only place in the importer that creates Area and Indicator
 * entities. It does not know any provider: it takes the neutral description a
 * provider made and makes sure an entity exists for every area and indicator in
 * it.
 *
 * What it promises:
 * - It only creates. An entity that exists is used as it is, and none of its
 *   fields is changed, whatever the provider now says. Entities carry no record
 *   of who edited them, so a local edit cannot be told from stale data, and the
 *   code, the provider and the type of an area are what observations and charts
 *   rest on. What differs (a different name, a country that the source calls an
 *   aggregate) is reported as a warning of the entry, and left to a person.
 * - It never creates a second entity for a code. It looks codes up in bulk
 *   first, through the mapper, and creates only what is NotFound. Codes with
 *   several candidates, or that differ from a stored one only in case, are
 *   reported and nothing is created for them.
 * - It creates only what is complete. An area needs a type that the source
 *   gave: the entity's default is "country", and an area is never turned into
 *   a country because that is the default. Every new entity must also pass its
 *   own validation.
 * - It creates all of it or nothing. The new entities are saved in one
 *   transaction, and a failure rolls all of them back.
 * - It does what it is told and no more. It writes no observation, and it does
 *   not queue, schedule or fetch anything.
 *
 * Running it again with the same description creates nothing: the first run
 * made every entity, and the second finds each of them.
 */
final class MetadataSynchronizer {

  /**
   * Constructs the synchronizer.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   Gives the storage of areas and indicators.
   * @param \Drupal\oda_core\Mapping\EntityIdMapperInterface $mapper
   *   Finds the stored entities of codes, in bulk. It only reads.
   * @param \Drupal\Core\Database\Connection $database
   *   The connection, for the transaction.
   * @param \Psr\Log\LoggerInterface $logger
   *   Receives one line about each run that stored something or found a
   *   problem.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EntityIdMapperInterface $mapper,
    private readonly Connection $database,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Makes sure an entity exists for everything a provider described.
   *
   * @param \Drupal\oda_core\Metadata\MetadataDescription $description
   *   What the provider said.
   * @param bool $dryRun
   *   TRUE to find out what would be stored, and store nothing.
   *
   * @return \Drupal\oda_import\Sync\SyncReport
   *   One entry for every area and indicator of the description, and for every
   *   problem the provider reported.
   *
   * @throws \Drupal\oda_import\Sync\MetadataSyncException
   *   If saving failed. Nothing was stored.
   * @throws \InvalidArgumentException
   *   If the provider ID of the description cannot be one.
   */
  public function synchronize(MetadataDescription $description, bool $dryRun = FALSE): SyncReport {
    $warnings = [];

    [$areas, $rejected_areas] = $this->screenAreas($description->areas, $warnings);
    [$indicators, $rejected_indicators] = $this->screenIndicators($description->indicators, $warnings);

    // Both lookups are made before anything is stored, so what is found is what
    // was there at the start.
    $area_map = $areas === [] ? NULL : $this->mapper->mapAreas(array_map(static fn (AreaDescriptor $area): string => $area->code, $areas));
    $indicator_map = $indicators === [] ? NULL : $this->mapper->mapIndicators($description->provider, array_map(static fn (IndicatorDescriptor $indicator): string => $indicator->code, $indicators));

    $pending = [];
    $area_entries = $area_map === NULL ? [] : $this->classifyAreas($areas, $area_map, $pending);
    $indicator_entries = $indicator_map === NULL ? [] : $this->classifyIndicators($description->provider, $indicators, $indicator_map, $pending);

    $area_entries = [
      ...$area_entries,
      ...$rejected_areas,
      ...$this->problemEntries($description, DataKind::Areas),
    ];
    $indicator_entries = [
      ...$indicator_entries,
      ...$rejected_indicators,
      ...$this->problemEntries($description, DataKind::Indicators),
    ];

    // Nothing has been written up to here, and a dry run never writes.
    if (!$dryRun && $pending !== []) {
      [$area_entries, $indicator_entries] = $this->store($pending, $area_entries, $indicator_entries);
    }

    $report = new SyncReport($description->provider, $dryRun, $area_entries, $indicator_entries, $warnings);
    if (!$dryRun && ($report->createdCount() > 0 || $report->problemCount() > 0)) {
      $this->logger->log($report->problemCount() > 0 ? 'warning' : 'info', '@summary', ['@summary' => $report->summary()]);
    }
    return $report;
  }

  /**
   * Sets aside the areas that cannot be looked up, and joins repeated ones.
   *
   * @param list<\Drupal\oda_core\Metadata\AreaDescriptor> $descriptors
   *   The areas the provider described.
   * @param list<string> $warnings
   *   Receives a sentence for each thing that was odd but harmless.
   *
   * @return array{0: list<\Drupal\oda_core\Metadata\AreaDescriptor>, 1: list<\Drupal\oda_import\Sync\MetadataEntry>}
   *   The areas that can be looked up, each code once, and the entries of the
   *   ones that cannot.
   */
  private function screenAreas(array $descriptors, array &$warnings): array {
    $rejected = [];
    $groups = [];
    foreach ($descriptors as $area) {
      $problem = $this->areaCodeProblem($area->code);
      if ($problem !== NULL) {
        $rejected[] = $this->areaEntry($area, EntryStatus::Invalid, $problem);
        continue;
      }
      $groups[$area->code][] = $area;
    }

    $usable = [];
    foreach ($groups as $group) {
      $variants = $this->distinct($group, static fn (AreaDescriptor $a, AreaDescriptor $b): bool => $a->code === $b->code && $a->name === $b->name && $a->type === $b->type && $a->aliases === $b->aliases);
      if (count($variants) > 1) {
        $rejected[] = $this->areaEntry($group[0], EntryStatus::Ambiguous, sprintf('The provider described the area %s in %d different ways, so none was used.', $group[0]->code, count($variants)));
        continue;
      }
      if (count($group) > 1) {
        $warnings[] = sprintf('The area %s was described %d times with the same details. It was used once.', $group[0]->code, count($group));
      }
      $usable[] = $group[0];
    }
    return [$usable, $rejected];
  }

  /**
   * Sets aside indicators that cannot be looked up, and joins repeated ones.
   *
   * @param list<\Drupal\oda_core\Metadata\IndicatorDescriptor> $descriptors
   *   The indicators the provider described.
   * @param list<string> $warnings
   *   Receives a sentence for each thing that was odd but harmless.
   *
   * @return array{0: list<\Drupal\oda_core\Metadata\IndicatorDescriptor>, 1: list<\Drupal\oda_import\Sync\MetadataEntry>}
   *   The indicators that can be looked up, each code once, and the entries of
   *   the ones that cannot.
   */
  private function screenIndicators(array $descriptors, array &$warnings): array {
    $rejected = [];
    $groups = [];
    foreach ($descriptors as $indicator) {
      if (!$this->isPlainCode($indicator->code)) {
        $rejected[] = $this->indicatorEntry($indicator, EntryStatus::Invalid, sprintf('The indicator code "%s" is not a code: it is empty or has spaces or control characters.', $this->printable($indicator->code)));
        continue;
      }
      $groups[$indicator->code][] = $indicator;
    }

    // Codes that differ only in case are different codes to the mapper, but one
    // stored code would block the other where the database ignores case. So a
    // description that holds both cannot be stored: neither is created.
    $by_folded = [];
    foreach ($groups as $group) {
      $by_folded[mb_strtolower($group[0]->code)][] = $group;
    }

    $usable = [];
    foreach ($by_folded as $same_when_folded) {
      if (count($same_when_folded) > 1) {
        $codes = array_map(static fn (array $group): string => $group[0]->code, $same_when_folded);
        foreach ($same_when_folded as $group) {
          $rejected[] = $this->indicatorEntry($group[0], EntryStatus::Ambiguous, sprintf('The provider described codes that differ only in case (%s), so none was used.', implode(', ', $codes)));
        }
        continue;
      }
      $group = $same_when_folded[0];
      $variants = $this->distinct($group, static fn (IndicatorDescriptor $a, IndicatorDescriptor $b): bool => $a->code === $b->code && $a->name === $b->name && $a->description === $b->description && $a->source === $b->source);
      if (count($variants) > 1) {
        $rejected[] = $this->indicatorEntry($group[0], EntryStatus::Ambiguous, sprintf('The provider described the indicator %s in %d different ways, so none was used.', $group[0]->code, count($variants)));
        continue;
      }
      if (count($group) > 1) {
        $warnings[] = sprintf('The indicator %s was described %d times with the same details. It was used once.', $group[0]->code, count($group));
      }
      $usable[] = $group[0];
    }
    return [$usable, $rejected];
  }

  /**
   * Keeps one of each group of items that are the same.
   *
   * @param non-empty-list<T> $items
   *   The items.
   * @param \Closure(T, T): bool $same
   *   Tells whether two items are the same.
   *
   * @return non-empty-list<T>
   *   The items that differ from each other.
   *
   * @template T of object
   */
  private function distinct(array $items, \Closure $same): array {
    $variants = [$items[0]];
    foreach (array_slice($items, 1) as $item) {
      $known = FALSE;
      foreach ($variants as $variant) {
        $known = $known || $same($variant, $item);
      }
      if (!$known) {
        $variants[] = $item;
      }
    }
    return $variants;
  }

  /**
   * Decides what to do with each area, from what the mapper found.
   *
   * @param list<\Drupal\oda_core\Metadata\AreaDescriptor> $areas
   *   The areas, each code once.
   * @param \Drupal\oda_core\Mapping\MappingResult $map
   *   What is stored for their codes.
   * @param list<array{entity: \Drupal\Core\Entity\ContentEntityInterface, kind: \Drupal\oda_core\Model\DataKind, index: int}> $pending
   *   Receives the entities that are to be created.
   *
   * @return list<\Drupal\oda_import\Sync\MetadataEntry>
   *   One entry for each area.
   */
  private function classifyAreas(array $areas, MappingResult $map, array &$pending): array {
    $entries = [];
    $by_id = [];
    foreach ($areas as $area) {
      $id = $map->id($area->code);
      if ($id !== NULL) {
        $entries[] = $this->areaEntry($area, EntryStatus::Reused, sprintf('The area %s is stored as entity %d.', $area->code, $id), $id);
        $by_id[$id] = count($entries) - 1;
        continue;
      }
      $failure = $map->problem($area->code);
      if ($failure !== NULL && $failure->reason !== MappingFailure::NotFound) {
        $entries[] = $this->areaEntry($area, $this->statusOf($failure->reason), $failure->message);
        continue;
      }

      // The area does not exist. It can be created if it is complete.
      if ($area->type !== Area::TYPE_COUNTRY && $area->type !== Area::TYPE_AGGREGATE) {
        $said = $area->type === NULL ? 'The source does not say whether it is a country or an aggregate' : sprintf('The source gives the type "%s", which is neither a country nor an aggregate', $this->printable($area->type));
        $entries[] = $this->areaEntry($area, EntryStatus::Invalid, sprintf('The area %s was not created. %s, and the type is never guessed.', $area->code, $said));
        continue;
      }
      $entity = $this->newEntity('oda_area', ['code' => $area->code, 'name' => $area->name, 'type' => $area->type]);
      $invalid = $this->violations($entity, sprintf('The area %s', $area->code));
      if ($invalid !== NULL) {
        $entries[] = $this->areaEntry($area, EntryStatus::Invalid, $invalid);
        continue;
      }
      $entries[] = $this->areaEntry($area, EntryStatus::WouldCreate, sprintf('The area %s is missing. It would be created as %s.', $area->code, $area->type));
      $pending[] = ['entity' => $entity, 'kind' => DataKind::Areas, 'index' => count($entries) - 1];
    }

    return $this->withDrift($entries, $by_id, 'oda_area', $areas);
  }

  /**
   * Decides what to do with each indicator, from what the mapper found.
   *
   * @param string $provider
   *   The provider ID, stored with every new indicator.
   * @param list<\Drupal\oda_core\Metadata\IndicatorDescriptor> $indicators
   *   The indicators, each code once.
   * @param \Drupal\oda_core\Mapping\MappingResult $map
   *   What is stored for their codes.
   * @param list<array{entity: \Drupal\Core\Entity\ContentEntityInterface, kind: \Drupal\oda_core\Model\DataKind, index: int}> $pending
   *   Receives the entities that are to be created.
   *
   * @return list<\Drupal\oda_import\Sync\MetadataEntry>
   *   One entry for each indicator.
   */
  private function classifyIndicators(string $provider, array $indicators, MappingResult $map, array &$pending): array {
    $entries = [];
    $by_id = [];
    foreach ($indicators as $indicator) {
      $id = $map->id($indicator->code);
      if ($id !== NULL) {
        $entries[] = $this->indicatorEntry($indicator, EntryStatus::Reused, sprintf('The indicator %s is stored as entity %d.', $indicator->code, $id), $id);
        $by_id[$id] = count($entries) - 1;
        continue;
      }
      $failure = $map->problem($indicator->code);
      if ($failure !== NULL && $failure->reason !== MappingFailure::NotFound) {
        $entries[] = $this->indicatorEntry($indicator, $this->statusOf($failure->reason), $failure->message);
        continue;
      }

      $entity = $this->newEntity('oda_indicator', [
        'provider' => $provider,
        'code' => $indicator->code,
        'name' => $indicator->name,
        'description' => $indicator->description,
        'source' => $indicator->source,
      ]);
      $invalid = $this->violations($entity, sprintf('The indicator %s', $indicator->code));
      if ($invalid !== NULL) {
        $entries[] = $this->indicatorEntry($indicator, EntryStatus::Invalid, $invalid);
        continue;
      }
      $entries[] = $this->indicatorEntry($indicator, EntryStatus::WouldCreate, sprintf('The indicator %s is missing. It would be created.', $indicator->code));
      $pending[] = ['entity' => $entity, 'kind' => DataKind::Indicators, 'index' => count($entries) - 1];
    }

    return $this->withDrift($entries, $by_id, 'oda_indicator', $indicators);
  }

  /**
   * Adds a warning to each reused entry whose stored values differ.
   *
   * The stored entities of all reused entries are loaded together, one query
   * for the whole kind, and nothing is changed.
   *
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $entries
   *   The entries.
   * @param array<int, int> $positions
   *   The position in $entries of the entry of each reused entity ID.
   * @param string $entity_type_id
   *   The entity type: "oda_area" or "oda_indicator".
   * @param list<\Drupal\oda_core\Metadata\AreaDescriptor>|list<\Drupal\oda_core\Metadata\IndicatorDescriptor> $descriptors
   *   The descriptors the entries were made from, in the same order as the
   *   entries that are not rejected.
   *
   * @return list<\Drupal\oda_import\Sync\MetadataEntry>
   *   The entries, with the warnings.
   */
  private function withDrift(array $entries, array $positions, string $entity_type_id, array $descriptors): array {
    if ($positions === []) {
      return $entries;
    }

    $by_code = [];
    foreach ($descriptors as $descriptor) {
      $by_code[$descriptor->code] = $descriptor;
    }

    $drifts = [];
    foreach ($this->storage($entity_type_id)->loadMultiple(array_keys($positions)) as $id => $entity) {
      $position = $positions[$id] ?? NULL;
      if ($position === NULL || !$entity instanceof ContentEntityInterface) {
        continue;
      }
      $code = $entries[$position]->code;
      $descriptor = $code === NULL ? NULL : ($by_code[$code] ?? NULL);
      $drifts[$position] = match (TRUE) {
        $descriptor instanceof AreaDescriptor => $this->areaDrift($entity, $descriptor),
        $descriptor instanceof IndicatorDescriptor => $this->indicatorDrift($entity, $descriptor),
        default => [],
      };
    }

    $with_drift = [];
    foreach ($entries as $position => $entry) {
      $drift = $drifts[$position] ?? [];
      $with_drift[] = $drift === [] ? $entry : $entry->with($entry->status, $entry->message, $entry->entityId, $drift);
    }
    return $with_drift;
  }

  /**
   * Finds what differs between a stored area and what the source says.
   *
   * @return list<string>
   *   One sentence for each difference.
   */
  private function areaDrift(ContentEntityInterface $entity, AreaDescriptor $area): array {
    $drift = [];
    $stored_type = $this->text($entity->get('type')->value);
    if ($area->type !== NULL && $stored_type !== $area->type) {
      $drift[] = sprintf('The stored area %s has the type "%s", but the source says "%s". It was left as it is.', $area->code, $stored_type, $area->type);
    }
    $stored_name = trim($this->text($entity->get('name')->value));
    if ($stored_name !== trim($area->name)) {
      $drift[] = sprintf('The stored area %s is named "%s", but the source calls it "%s". It was left as it is.', $area->code, $stored_name, trim($area->name));
    }
    return $drift;
  }

  /**
   * Finds what differs between a stored indicator and what the source says.
   *
   * @return list<string>
   *   One sentence for each difference.
   */
  private function indicatorDrift(ContentEntityInterface $entity, IndicatorDescriptor $indicator): array {
    $stored_name = trim($this->text($entity->get('name')->value));
    if ($stored_name !== trim($indicator->name)) {
      return [sprintf('The stored indicator %s is named "%s", but the source calls it "%s". It was left as it is.', $indicator->code, $stored_name, trim($indicator->name))];
    }
    return [];
  }

  /**
   * Saves the new entities, all or none.
   *
   * @param list<array{entity: \Drupal\Core\Entity\ContentEntityInterface, kind: \Drupal\oda_core\Model\DataKind, index: int}> $pending
   *   The entities, and where their entries are.
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $area_entries
   *   The area entries.
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $indicator_entries
   *   The indicator entries.
   *
   * @return array{0: list<\Drupal\oda_import\Sync\MetadataEntry>, 1: list<\Drupal\oda_import\Sync\MetadataEntry>}
   *   The area and indicator entries, with the new entities' IDs.
   *
   * @throws \Drupal\oda_import\Sync\MetadataSyncException
   *   If an entity cannot be saved. Nothing was stored.
   */
  private function store(array $pending, array $area_entries, array $indicator_entries): array {
    $transaction = $this->database->startTransaction();
    $saved = [];
    try {
      foreach ($pending as $item) {
        $item['entity']->save();
        $id = $item['entity']->id();
        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
          throw new \UnexpectedValueException('A saved entity has no numeric ID.');
        }
        $saved[] = ['item' => $item, 'id' => (int) $id];
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      // The entities that were saved are gone. Forget them, so that nobody
      // finds them in the memory of the storage.
      foreach ($saved as $done) {
        $this->storage($done['item']['entity']->getEntityTypeId())->resetCache([$done['id']]);
      }
      throw new MetadataSyncException(sprintf('The metadata could not be stored, and nothing was stored: %s', $e->getMessage()), 0, $e);
    }
    // Everything becomes permanent at once.
    $transaction->commitOrRelease();

    $created = [DataKind::Areas->value => [], DataKind::Indicators->value => []];
    foreach ($saved as $done) {
      $created[$done['item']['kind']->value][$done['item']['index']] = $done['id'];
    }
    return [
      $this->withCreated($area_entries, $created[DataKind::Areas->value], 'area'),
      $this->withCreated($indicator_entries, $created[DataKind::Indicators->value], 'indicator'),
    ];
  }

  /**
   * Marks the entries whose entity was just stored.
   *
   * @param list<\Drupal\oda_import\Sync\MetadataEntry> $entries
   *   The entries.
   * @param array<int, int> $ids
   *   The ID of the new entity of each entry that has one, by its position.
   * @param string $noun
   *   What the entries are, for the message: "area" or "indicator".
   *
   * @return list<\Drupal\oda_import\Sync\MetadataEntry>
   *   The entries, with the new ones created.
   */
  private function withCreated(array $entries, array $ids, string $noun): array {
    $marked = [];
    foreach ($entries as $position => $entry) {
      $id = $ids[$position] ?? NULL;
      $marked[] = $id === NULL ? $entry : $entry->with(
        EntryStatus::Created,
        sprintf('The %s %s was missing. It was created as entity %d.', $noun, $entry->code ?? $entry->requested, $id),
        $id,
      );
    }
    return $marked;
  }

  /**
   * Turns what the provider could not describe into entries.
   *
   * @return list<\Drupal\oda_import\Sync\MetadataEntry>
   *   One entry for each problem about the kind.
   */
  private function problemEntries(MetadataDescription $description, DataKind $kind): array {
    return array_map(
      static fn (MetadataProblem $problem): MetadataEntry => new MetadataEntry(
        $kind,
        $problem->requested,
        match ($problem->failure) {
          MetadataFailure::Unknown => EntryStatus::Unknown,
          MetadataFailure::Invalid => EntryStatus::Invalid,
          MetadataFailure::Conflict => EntryStatus::Ambiguous,
        },
        $problem->message,
      ),
      $description->problemsAbout($kind),
    );
  }

  /**
   * Returns the status that a mapper failure means for a code.
   */
  private function statusOf(MappingFailure $failure): EntryStatus {
    return match ($failure) {
      MappingFailure::Ambiguous => EntryStatus::Ambiguous,
      MappingFailure::CaseMismatch => EntryStatus::CaseMismatch,
      MappingFailure::InvalidCode, MappingFailure::NotFound => EntryStatus::Invalid,
    };
  }

  /**
   * Checks an unsaved entity with its own validation.
   *
   * @return string|null
   *   A sentence naming the problems, or NULL when the entity is valid.
   */
  private function violations(ContentEntityInterface $entity, string $subject): ?string {
    $violations = $entity->validate();
    if ($violations->count() === 0) {
      return NULL;
    }
    $messages = [];
    foreach ($violations as $violation) {
      $messages[] = sprintf('%s: %s', $violation->getPropertyPath(), strip_tags((string) $violation->getMessage()));
      if (count($messages) === 3) {
        break;
      }
    }
    return sprintf('%s was not created, because it is not valid (%s).', $subject, implode(' ', $messages));
  }

  /**
   * Finds what is wrong with the code of an area, if anything.
   *
   * @return string|null
   *   A sentence, or NULL when the code can be looked up.
   */
  private function areaCodeProblem(string $code): ?string {
    if (!$this->isPlainCode($code)) {
      return sprintf('The area code "%s" is not a code: it is empty or has spaces or control characters.', $this->printable($code));
    }
    // The mapper looks area codes up in capitals. An area created under a code
    // in lower case would be stored where it can never be found again.
    if ($code !== strtoupper($code)) {
      return sprintf('The area code "%s" is not in capital letters, which is how area codes are stored. The provider must give the code the area is stored under.', $this->printable($code));
    }
    return NULL;
  }

  /**
   * Tells whether text can be a code: not empty, and no spaces or controls.
   */
  private function isPlainCode(string $code): bool {
    return $code !== '' && preg_match('/^[^\s\p{C}]+$/u', $code) === 1;
  }

  /**
   * Returns text that is safe to show in a message.
   */
  private function printable(string $text): string {
    $clean = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
    return strlen($clean) > 40 ? substr($clean, 0, 40) . '...' : $clean;
  }

  /**
   * Returns a value as text, for comparing it.
   */
  private function text(mixed $value): string {
    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * Makes an area entry.
   */
  private function areaEntry(AreaDescriptor $area, EntryStatus $status, string $message, ?int $id = NULL): MetadataEntry {
    return new MetadataEntry(DataKind::Areas, $area->requested ?? $area->code, $status, $message, $area->code, $area->name, $area->type, $area->aliases, $id);
  }

  /**
   * Makes an indicator entry.
   */
  private function indicatorEntry(IndicatorDescriptor $indicator, EntryStatus $status, string $message, ?int $id = NULL): MetadataEntry {
    return new MetadataEntry(DataKind::Indicators, $indicator->code, $status, $message, $indicator->code, $indicator->name, NULL, [], $id);
  }

  /**
   * Makes a new entity, which is not saved.
   *
   * @param string $entity_type_id
   *   The entity type: "oda_area" or "oda_indicator".
   * @param array<string, mixed> $values
   *   The field values.
   */
  private function newEntity(string $entity_type_id, array $values): ContentEntityInterface {
    $entity = $this->storage($entity_type_id)->create($values);
    if (!$entity instanceof ContentEntityInterface) {
      throw new \LogicException('The storage did not create a content entity.');
    }
    return $entity;
  }

  /**
   * Returns the storage of an entity type of oda_core.
   */
  private function storage(string $entity_type_id): EntityStorageInterface {
    return $this->entityTypeManager->getStorage($entity_type_id);
  }

}
