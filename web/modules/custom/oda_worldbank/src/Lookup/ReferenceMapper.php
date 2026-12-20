<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

use Drupal\oda_core\Mapping\EntityIdMapperInterface;
use Drupal\oda_core\Mapping\MappingFailure;
use Drupal\oda_core\Mapping\MappingResult;
use Drupal\oda_worldbank\WorldBank\Normalizer;

/**
 * Joins what the World Bank says to what is stored, and reports the gaps.
 *
 * Two steps, for each area reference or indicator code:
 * 1. The World Bank side names it: the areas list finds the area (and, for an
 *    income group, its code), or the indicator lookup finds its description.
 * 2. The generic mapper of oda_core finds the entity ID of that code.
 *
 * Whatever goes wrong at either step ends up in the result with its reason:
 * nothing is dropped, nothing is guessed, and an unknown code never gets
 * another entity's ID. A code that the World Bank knows and the site does not
 * yet is "MissingEntity", with the metadata a later step would need to create
 * it. This class does not create it.
 *
 * It reads through the mapper and touches no storage of its own. It creates and
 * changes no entity.
 */
final class ReferenceMapper {

  /**
   * Constructs the mapper.
   *
   * @param \Drupal\oda_core\Mapping\EntityIdMapperInterface $mapper
   *   The generic code-to-ID mapper.
   */
  public function __construct(
    private readonly EntityIdMapperInterface $mapper,
  ) {}

  /**
   * Maps area references to the IDs of stored areas.
   *
   * @param \Drupal\oda_worldbank\Lookup\AreaDirectory $directory
   *   The areas list.
   * @param list<\Drupal\oda_worldbank\Lookup\AreaReference> $references
   *   The areas to map. Build them with AreaReference::fromCode() or from a
   *   data response with AreaReference::distinctIn().
   *
   * @return list<\Drupal\oda_worldbank\Lookup\MappingEntry>
   *   One entry for each reference, in order.
   */
  public function mapAreas(AreaDirectory $directory, array $references): array {
    $resolutions = [];
    $codes = [];
    foreach ($references as $reference) {
      $resolution = $directory->resolve($reference);
      $resolutions[] = $resolution;
      if ($resolution->area !== NULL) {
        $codes[] = $resolution->area->code;
      }
    }

    $result = $codes === [] ? NULL : $this->mapper->mapAreas(array_values(array_unique($codes)));

    $entries = [];
    foreach ($resolutions as $resolution) {
      $area = $resolution->area;
      if ($area === NULL || $result === NULL) {
        $entries[] = new MappingEntry($resolution->reference->label(), MappingStatus::Unresolved, $resolution->message);
        continue;
      }
      $entries[] = $this->entry($resolution->reference->label(), $area->code, $area, $result, $resolution->warnings);
    }
    return $entries;
  }

  /**
   * Maps looked-up indicators to the IDs of stored indicators.
   *
   * @param \Drupal\oda_worldbank\Lookup\IndicatorLookupResult $lookup
   *   What the indicator lookup returned.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\MappingEntry>
   *   One entry for each code of the lookup, in order.
   */
  public function mapIndicators(IndicatorLookupResult $lookup): array {
    $codes = [];
    foreach ($lookup->entries as $item) {
      if ($item->metadata !== NULL) {
        $codes[] = $item->metadata->code;
      }
    }
    $result = $codes === [] ? NULL : $this->mapper->mapIndicators(Normalizer::PROVIDER_ID, $codes);

    $entries = [];
    foreach ($lookup->entries as $item) {
      if ($item->metadata === NULL || $result === NULL) {
        $entries[] = new MappingEntry($item->requested, MappingStatus::Unresolved, $item->message);
        continue;
      }
      $entries[] = $this->entry($item->requested, $item->metadata->code, $item->metadata, $result, $item->warnings);
    }
    return $entries;
  }

  /**
   * Makes the entry of something the World Bank named, from the mapper.
   *
   * @param string $requested
   *   What was asked for.
   * @param string $code
   *   The code that was looked up.
   * @param \Drupal\oda_worldbank\Lookup\AreaMetadata|\Drupal\oda_worldbank\Lookup\IndicatorMetadata $metadata
   *   What the World Bank says about it.
   * @param \Drupal\oda_core\Mapping\MappingResult $result
   *   The mapper's answer for the code.
   * @param list<string> $warnings
   *   What was odd about the match so far.
   */
  private function entry(string $requested, string $code, AreaMetadata|IndicatorMetadata $metadata, MappingResult $result, array $warnings): MappingEntry {
    $id = $result->id($code);
    if ($id !== NULL) {
      return new MappingEntry($requested, MappingStatus::Mapped, sprintf('%s is %s, stored as entity %d.', $requested, $code, $id), $code, $metadata, $id, $warnings);
    }

    $problem = $result->problem($code);
    $status = match ($problem?->reason) {
      MappingFailure::NotFound => MappingStatus::MissingEntity,
      MappingFailure::Ambiguous => MappingStatus::Ambiguous,
      default => MappingStatus::Rejected,
    };
    return new MappingEntry($requested, $status, $problem->message ?? sprintf('The code %s was not mapped.', $code), $code, $metadata, NULL, $warnings);
  }

}
