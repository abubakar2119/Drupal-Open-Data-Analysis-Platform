<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * The World Bank areas list, indexed so that areas can be found by their codes.
 *
 * It is the authority for two questions:
 * - What is the area with this code, and is it a country or an aggregate?
 * - Which area is it, when a data response gives only a 2-letter code?
 *
 * The second question is the income groups. For "High income", a data response
 * says "country.id" is "XD" and "countryiso3code" is empty. The areas list says
 * that the area with "iso2Code" "XD" has the "id" "HIC" and the region "NA" (an
 * aggregate). Nothing here knows those five groups: the answer comes from the
 * list, for any area, and a group the list lacks is reported as unknown.
 *
 * What it does about doubtful records, so that nothing is guessed:
 * - The same code twice with identical details is kept once and mentioned.
 * - The same code twice with different details is a conflict. None of the
 *   records is used, and the code is listed in conflictingCodes().
 * - One 2-letter code on several areas cannot be told apart. It is listed in
 *   sharedIso2Codes(), and finding an area by it fails.
 *
 * It holds the whole list in memory, which is a few hundred small objects.
 */
final readonly class AreaDirectory {

  /**
   * The areas that can be used, once each, in the order the API sent them.
   *
   * @var list<\Drupal\oda_worldbank\Lookup\AreaMetadata>
   */
  private array $areas;

  /**
   * The usable areas by their code.
   *
   * @var array<array-key, \Drupal\oda_worldbank\Lookup\AreaMetadata>
   */
  private array $byCode;

  /**
   * The usable areas by their 2-letter code, when only one area has it.
   *
   * @var array<array-key, \Drupal\oda_worldbank\Lookup\AreaMetadata>
   */
  private array $byIso2;

  /**
   * The different records of each code that has conflicting records.
   *
   * @var array<array-key, list<\Drupal\oda_worldbank\Lookup\AreaMetadata>>
   */
  private array $conflicts;

  /**
   * The codes that share each 2-letter code that more than one area has.
   *
   * @var array<array-key, list<string>>
   */
  private array $sharedIso2;

  /**
   * The codes that came twice or more with identical details.
   *
   * @var list<string>
   */
  private array $repeated;

  /**
   * Everything that was odd, as sentences: the lookup's and the directory's.
   *
   * @var list<string>
   */
  public array $warnings;

  /**
   * Constructs the directory.
   *
   * @param list<\Drupal\oda_worldbank\Lookup\AreaMetadata> $received
   *   Every record of the list, in the order received.
   * @param \Drupal\oda_worldbank\Lookup\LookupDiagnostics $diagnostics
   *   What the lookup did.
   */
  public function __construct(array $received, public LookupDiagnostics $diagnostics) {
    $groups = [];
    foreach ($received as $area) {
      $groups[$area->code][] = $area;
    }

    $areas = [];
    $by_code = [];
    $conflicts = [];
    $repeated = [];
    foreach ($groups as $group) {
      $first = $group[0];
      $variants = [$first];
      foreach (array_slice($group, 1) as $other) {
        $known = FALSE;
        foreach ($variants as $variant) {
          $known = $known || $variant->sameAs($other);
        }
        if (!$known) {
          $variants[] = $other;
        }
      }

      if (count($variants) > 1) {
        $conflicts[$first->code] = $variants;
        continue;
      }
      if (count($group) > 1) {
        $repeated[] = $first->code;
      }
      $by_code[$first->code] = $first;
    }
    // Keep the order the API sent them in, which grouping by code lost for
    // nothing except the conflicts.
    foreach ($received as $area) {
      if (isset($by_code[$area->code]) && !isset($areas[$area->code])) {
        $areas[$area->code] = $area;
      }
    }

    $iso2_groups = [];
    foreach ($by_code as $area) {
      if ($area->iso2 !== NULL) {
        $iso2_groups[$area->iso2][] = $area;
      }
    }
    $by_iso2 = [];
    $shared = [];
    foreach ($iso2_groups as $iso2 => $group) {
      if (count($group) === 1) {
        $by_iso2[$iso2] = $group[0];
      }
      else {
        $shared[$iso2] = array_map(static fn (AreaMetadata $area): string => $area->code, $group);
      }
    }

    $this->areas = array_values($areas);
    $this->byCode = $by_code;
    $this->byIso2 = $by_iso2;
    $this->conflicts = $conflicts;
    $this->sharedIso2 = $shared;
    $this->repeated = $repeated;

    $warnings = $diagnostics->warnings;
    foreach ($repeated as $code) {
      $warnings[] = sprintf('The area %s came more than once with identical details. It was kept once.', $code);
    }
    foreach ($conflicts as $code => $variants) {
      $warnings[] = sprintf('The area %s came %d times with different details. None of them is used.', $code, count($variants));
    }
    foreach ($shared as $iso2 => $codes) {
      $warnings[] = sprintf('The 2-letter code %s belongs to %d areas (%s), so it cannot be used to find an area.', $iso2, count($codes), implode(', ', $codes));
    }
    if ($received === []) {
      $warnings[] = 'The areas list is empty.';
    }
    $this->warnings = $warnings;
  }

  /**
   * Returns the areas that can be used, once each, in the order received.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\AreaMetadata>
   *   The areas. Areas with conflicting records are not among them.
   */
  public function all(): array {
    return $this->areas;
  }

  /**
   * Returns the area with a World Bank code, matched exactly.
   *
   * @return \Drupal\oda_worldbank\Lookup\AreaMetadata|null
   *   The area, or NULL when there is none or its records conflict.
   */
  public function get(string $code): ?AreaMetadata {
    return $this->byCode[$code] ?? NULL;
  }

  /**
   * Returns the area with a 2-letter code, matched exactly.
   *
   * @return \Drupal\oda_worldbank\Lookup\AreaMetadata|null
   *   The area, or NULL when there is none or several areas share the code.
   */
  public function getByIso2(string $iso2): ?AreaMetadata {
    return $this->byIso2[$iso2] ?? NULL;
  }

  /**
   * Returns the codes that came with different details more than once.
   *
   * @return list<string>
   *   The codes.
   */
  public function conflictingCodes(): array {
    return array_map('strval', array_keys($this->conflicts));
  }

  /**
   * Returns the different records that came for one conflicting code.
   *
   * @return list<\Drupal\oda_worldbank\Lookup\AreaMetadata>
   *   The records, or an empty list when the code does not conflict.
   */
  public function conflictingRecords(string $code): array {
    return $this->conflicts[$code] ?? [];
  }

  /**
   * Returns the codes that came more than once with identical details.
   *
   * @return list<string>
   *   The codes.
   */
  public function repeatedCodes(): array {
    return $this->repeated;
  }

  /**
   * Returns the 2-letter codes that more than one area has.
   *
   * @return list<string>
   *   The 2-letter codes.
   */
  public function sharedIso2Codes(): array {
    return array_map('strval', array_keys($this->sharedIso2));
  }

  /**
   * Returns the codes of the areas that share a 2-letter code.
   *
   * @return list<string>
   *   The codes, or an empty list when the 2-letter code is not shared.
   */
  public function codesSharingIso2(string $iso2): array {
    return $this->sharedIso2[$iso2] ?? [];
  }

  /**
   * Tells whether the list holds anything that could not be used as it is.
   */
  public function hasConflicts(): bool {
    return $this->conflicts !== [] || $this->sharedIso2 !== [];
  }

  /**
   * Matches an area reference to an area of the list.
   *
   * The 3-letter code decides when the reference has one. Only a reference with
   * no 3-letter code is matched by its 2-letter code: that is the case of the
   * income groups. A reference with a 3-letter code that the list does not know
   * is not retried with its 2-letter code, because that could match another
   * area.
   *
   * The type of the area is the one the list gives. A reference is never turned
   * into a country because it has no better home.
   */
  public function resolve(AreaReference $reference): AreaResolution {
    if ($reference->iso3 !== '') {
      $area = $this->get($reference->iso3);
      if ($area === NULL) {
        if (isset($this->conflicts[$reference->iso3])) {
          return AreaResolution::failed(
            $reference,
            ResolutionFailure::ConflictingCode,
            sprintf('The areas list has %d different records for the code %s, so it is not clear which area it is.', count($this->conflicts[$reference->iso3]), $reference->iso3),
            [$reference->iso3],
          );
        }
        return AreaResolution::failed(
          $reference,
          ResolutionFailure::UnknownCode,
          sprintf('The areas list has no area with the code %s.', $reference->iso3),
        );
      }
      return AreaResolution::resolved($reference, $area, FALSE, $this->checks($reference, $area, FALSE));
    }

    if ($reference->iso2 === '') {
      return AreaResolution::failed(
        $reference,
        ResolutionFailure::MissingIdentifier,
        sprintf('%s has no 3-letter code and no 2-letter code, so no area can be found for it.', $reference->label()),
      );
    }

    $area = $this->getByIso2($reference->iso2);
    if ($area === NULL) {
      $sharing = $this->codesSharingIso2($reference->iso2);
      if ($sharing !== []) {
        return AreaResolution::failed(
          $reference,
          ResolutionFailure::SharedIso2,
          sprintf('The 2-letter code %s belongs to %d areas (%s), so it is not clear which one %s is.', $reference->iso2, count($sharing), implode(', ', $sharing), $reference->label()),
          $sharing,
        );
      }
      return AreaResolution::failed(
        $reference,
        ResolutionFailure::UnknownIso2,
        sprintf('The areas list has no area with the 2-letter code %s.', $reference->iso2),
      );
    }
    return AreaResolution::resolved($reference, $area, TRUE, $this->checks($reference, $area, TRUE));
  }

  /**
   * Finds what is odd about a match. A match is not refused for any of it.
   *
   * @return list<string>
   *   The warnings.
   */
  private function checks(AreaReference $reference, AreaMetadata $area, bool $via_iso2): array {
    $warnings = [];

    if ($area->type === NULL) {
      $warnings[] = sprintf('The areas list does not say whether %s is a country or an aggregate.', $area->code);
    }
    elseif ($via_iso2 && $area->type === AreaMetadata::TYPE_COUNTRY) {
      $warnings[] = sprintf('%s has no 3-letter code in the data, which only groups of countries have, but the areas list says %s is a country.', $reference->label(), $area->code);
    }

    if (!$via_iso2 && $reference->iso2 !== '' && $area->iso2 !== NULL && $reference->iso2 !== $area->iso2) {
      $warnings[] = sprintf('The data gives the 2-letter code %s for %s, but the areas list gives %s.', $reference->iso2, $area->code, $area->iso2);
    }

    if ($reference->name !== NULL && $reference->name !== $area->name) {
      $warnings[] = sprintf('The data calls the area %s "%s", but the areas list calls it "%s".', $area->code, $reference->name, $area->name);
    }

    return $warnings;
  }

}
