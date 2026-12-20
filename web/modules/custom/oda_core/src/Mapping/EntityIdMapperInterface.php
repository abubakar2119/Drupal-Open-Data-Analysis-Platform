<?php

declare(strict_types=1);

namespace Drupal\oda_core\Mapping;

/**
 * Finds the IDs of stored areas and indicators from their external codes.
 *
 * An external code, such as "BRA" or "SP.POP.TOTL", is what a data provider
 * calls a thing. An entity ID is what this site calls it. The two are not the
 * same and are never assumed to be: this is the one place that connects them.
 *
 * Implementations only read. They never create, change or delete an entity, so
 * a code that has no entity yet is reported, not fixed.
 */
interface EntityIdMapperInterface {

  /**
   * Maps area codes to the IDs of stored areas.
   *
   * Area codes are matched in capital letters: "bra" is looked up as "BRA".
   * That is the convention of the codes themselves, and the result keeps the
   * code as it was requested, so nothing is hidden.
   *
   * @param array<string> $codes
   *   The area codes. Repeated codes are looked up once.
   *
   * @return \Drupal\oda_core\Mapping\MappingResult
   *   One entry for every different code that was asked for.
   */
  public function mapAreas(array $codes): MappingResult;

  /**
   * Maps indicator codes of one provider to the IDs of stored indicators.
   *
   * Indicator codes are matched exactly, with no change of case: a provider's
   * codes can legitimately differ in case, so the mapper does not decide that
   * two of them are the same.
   *
   * @param string $provider
   *   The provider ID, for example "worldbank". The same code may exist at two
   *   providers, so a code is only meaningful together with its provider.
   * @param array<string> $codes
   *   The indicator codes. Repeated codes are looked up once.
   *
   * @return \Drupal\oda_core\Mapping\MappingResult
   *   One entry for every different code that was asked for.
   *
   * @throws \InvalidArgumentException
   *   If the provider ID is not usable. That is a mistake in the calling code,
   *   not a property of the data.
   */
  public function mapIndicators(string $provider, array $codes): MappingResult;

}
