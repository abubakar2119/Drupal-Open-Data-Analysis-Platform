<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Metadata;

use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Metadata\AreaDescriptor;
use Drupal\oda_core\Metadata\IndicatorDescriptor;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Metadata\MetadataFailure;
use Drupal\oda_core\Metadata\MetadataProblem;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_worldbank\Lookup\AreaDirectory;
use Drupal\oda_worldbank\Lookup\AreaMetadata;
use Drupal\oda_worldbank\Lookup\AreaReference;
use Drupal\oda_worldbank\Lookup\IndicatorLookupFailure;
use Drupal\oda_worldbank\Lookup\LookupDiagnostics;
use Drupal\oda_worldbank\Lookup\MetadataLookup;
use Drupal\oda_worldbank\Lookup\ResolutionFailure;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;

/**
 * Says in the platform's terms what the World Bank says about its metadata.
 *
 * It is the bridge between the World Bank's lists and the neutral contract of
 * oda_core (MetadataAwareProviderInterface), so that the importer never needs
 * to know how the World Bank names a country, an aggregate or an income group.
 * It coordinates three things that already exist: the lookup that fetches the
 * lists, the areas directory that finds an area from either of its codes, and
 * the normalizer. It fetches and stores nothing of its own accord, and it does
 * not touch entities: connecting codes to stored entities is the importer's job
 * (through oda_core's mapper), once an area has the code it is stored under.
 *
 * The income groups are why it exists. A response for them has no 3-letter code
 * and the 2-letter codes XD, XM, XN, XT and XY. The areas list holds them as
 * the aggregates HIC, LIC, LMC, UMC and INX. Nothing here knows those pairs:
 * the list is asked, for any area, and an area the list does not have is
 * reported.
 *
 * What an area descriptor carries:
 * - the code is the 3-letter code of the list, which is what is stored;
 * - the alias is the 2-letter code that the data uses, when the list has one;
 * - the type is the one the list gives, never a guess.
 */
final class MetadataAdapter {

  /**
   * Constructs the adapter.
   *
   * @param \Drupal\oda_worldbank\Lookup\MetadataLookup $lookup
   *   Fetches the areas list and the indicators.
   * @param \Drupal\oda_worldbank\WorldBank\Normalizer $normalizer
   *   Normalizes observations, given the areas.
   */
  public function __construct(
    private readonly MetadataLookup $lookup,
    private readonly Normalizer $normalizer,
  ) {}

  /**
   * Describes the areas and indicators of a scope of observations.
   *
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   The observations that are wanted, in all.
   *
   * @return \Drupal\oda_core\Metadata\MetadataDescription
   *   An area descriptor for each area that the list knows, an indicator
   *   descriptor for each indicator the API describes, and a problem for each
   *   one that it does not.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If the scope is not for observations, or names too many indicators.
   * @throws \Drupal\oda_core\Exception\TransportException
   *   If the API could not be reached. Nothing was kept.
   * @throws \Drupal\oda_core\Exception\InvalidResponseException
   *   If the areas list cannot be used.
   */
  public function describe(DataRequest $scope): MetadataDescription {
    if ($scope->kind !== DataKind::Observations) {
      throw new InvalidRequestException(['Only a request for observations can be described.']);
    }
    // Too many indicators is known without asking anyone, so it is refused
    // before the areas list is fetched, which only to refuse would be wasted.
    $distinct = count(array_unique($scope->indicators));
    if ($distinct > MetadataLookup::MAX_INDICATORS) {
      throw new InvalidRequestException([sprintf('At most %d indicators can be described at once, but %d were asked for.', MetadataLookup::MAX_INDICATORS, $distinct)]);
    }

    // The whole areas list is read, whichever areas are wanted: the 2-letter
    // codes that data uses are connected to the stored codes only by the list.
    // A list that cannot be read in full is an exception, as it is not a list.
    $directory = $this->lookup->areas();
    $indicator_lookup = $this->lookup->indicators($scope->indicators);

    $warnings = [...$directory->warnings, ...$indicator_lookup->diagnostics->warnings];
    $problems = [];
    $areas = $scope->areas === [UrlBuilder::ALL_AREAS]
      ? $this->everyArea($directory, $problems)
      : $this->namedAreas($directory, $scope->areas, $problems, $warnings);

    $indicators = [];
    foreach ($indicator_lookup->entries as $entry) {
      $metadata = $entry->metadata;
      if ($metadata === NULL) {
        $problems[] = new MetadataProblem(DataKind::Indicators, $entry->requested, $this->indicatorFailure($entry->failure), $entry->message);
        continue;
      }
      $indicators[] = new IndicatorDescriptor($metadata->code, $metadata->name, $metadata->description, $metadata->sourceName);
      array_push($warnings, ...$entry->warnings);
    }

    return new MetadataDescription(Normalizer::PROVIDER_ID, $areas, $indicators, $problems, array_values(array_unique($warnings)));
  }

  /**
   * Normalizes observations, keeping those that name their area by an alias.
   *
   * The areas of the description make up the directory that the normalizer
   * looks an observation without a 3-letter code up in, so no list is fetched.
   *
   * @param \Drupal\oda_core\Model\RawResponse $response
   *   A response that passed validation.
   * @param \Drupal\oda_core\Metadata\MetadataDescription $metadata
   *   A description made by describe().
   *
   * @return \Drupal\oda_core\Model\NormalizedResult
   *   The result. An observation whose area the description does not name is
   *   left out and counted in the warnings, as ever.
   *
   * @throws \LogicException
   *   If the description was made by another provider.
   */
  public function normalize(RawResponse $response, MetadataDescription $metadata): NormalizedResult {
    if ($metadata->provider !== Normalizer::PROVIDER_ID) {
      throw new \LogicException(sprintf('A description made by "%s" cannot be used for World Bank data.', $metadata->provider));
    }
    return $this->normalizer->normalize($response, $this->directoryOf($metadata));
  }

  /**
   * Describes every area of the list.
   *
   * @param \Drupal\oda_worldbank\Lookup\AreaDirectory $directory
   *   The areas list.
   * @param list<\Drupal\oda_core\Metadata\MetadataProblem> $problems
   *   Receives a problem for each code that the list describes in several ways.
   *
   * @return list<\Drupal\oda_core\Metadata\AreaDescriptor>
   *   One descriptor for each usable area.
   */
  private function everyArea(AreaDirectory $directory, array &$problems): array {
    foreach ($directory->conflictingCodes() as $code) {
      $problems[] = new MetadataProblem(DataKind::Areas, $code, MetadataFailure::Conflict, sprintf('The areas list has %d different records for the code %s, so none was used.', count($directory->conflictingRecords($code)), $code));
    }
    return array_map(fn (AreaMetadata $area): AreaDescriptor => $this->areaDescriptor($area, NULL), $directory->all());
  }

  /**
   * Describes the areas that were asked for by name.
   *
   * @param \Drupal\oda_worldbank\Lookup\AreaDirectory $directory
   *   The areas list.
   * @param list<string> $names
   *   The codes the scope used, in 2 or 3 letters.
   * @param list<\Drupal\oda_core\Metadata\MetadataProblem> $problems
   *   Receives a problem for each code the list cannot give an area for.
   * @param list<string> $warnings
   *   Receives what is odd about the areas that were found.
   *
   * @return list<\Drupal\oda_core\Metadata\AreaDescriptor>
   *   One descriptor for each area, once, in the order of the scope.
   */
  private function namedAreas(AreaDirectory $directory, array $names, array &$problems, array &$warnings): array {
    $descriptors = [];
    $found = [];
    foreach ($names as $name) {
      $resolution = $directory->resolve(AreaReference::fromCode($name));
      $area = $resolution->area;
      if ($area === NULL) {
        $problems[] = new MetadataProblem(DataKind::Areas, $name, $this->areaFailure($resolution->failure), $resolution->message);
        continue;
      }

      // Two names for one area (XD and HIC) are one area. The first is used.
      if (isset($found[$area->code])) {
        $warnings[] = sprintf('%s and %s are the same area, %s. It was described once, as %s.', $found[$area->code], $name, $area->code, $found[$area->code]);
        continue;
      }
      $found[$area->code] = $name;
      array_push($warnings, ...$resolution->warnings);
      $descriptors[] = $this->areaDescriptor($area, $name);
    }
    return $descriptors;
  }

  /**
   * Describes an area of the list.
   */
  private function areaDescriptor(AreaMetadata $area, ?string $requested): AreaDescriptor {
    return new AreaDescriptor($area->code, $area->name, $area->type, $area->iso2 === NULL ? [] : [$area->iso2], $requested);
  }

  /**
   * Makes an areas directory from what a description says about areas.
   *
   * The description holds the code, name, type and alias of each area, which is
   * all the normalizer looks at. The region and income level of the list are
   * not needed, so they are left out.
   */
  private function directoryOf(MetadataDescription $metadata): AreaDirectory {
    $areas = [];
    foreach ($metadata->areas as $area) {
      $iso2 = NULL;
      foreach ($area->aliases as $alias) {
        if (strlen($alias) === 2) {
          $iso2 = $alias;
          break;
        }
      }
      $areas[] = new AreaMetadata($area->code, $iso2, $area->name, $area->type, NULL, NULL);
    }
    return new AreaDirectory($areas, new LookupDiagnostics(NULL, 0, count($areas), count($areas), [], []));
  }

  /**
   * Returns what a failure to find an area means to the platform.
   */
  private function areaFailure(?ResolutionFailure $failure): MetadataFailure {
    return match ($failure) {
      ResolutionFailure::ConflictingCode, ResolutionFailure::SharedIso2 => MetadataFailure::Conflict,
      ResolutionFailure::MissingIdentifier => MetadataFailure::Invalid,
      default => MetadataFailure::Unknown,
    };
  }

  /**
   * Returns what a failure to find an indicator means to the platform.
   */
  private function indicatorFailure(?IndicatorLookupFailure $failure): MetadataFailure {
    return match ($failure) {
      IndicatorLookupFailure::Invalid => MetadataFailure::Invalid,
      IndicatorLookupFailure::Conflict => MetadataFailure::Conflict,
      default => MetadataFailure::Unknown,
    };
  }

}
