<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * A region or an income level of an area, as the areas list describes it.
 *
 * The API sends both as an object with an ID, a 2-letter code and a name:
 * `{"id": "UMC", "iso2code": "XT", "value": "Upper middle income"}`. The values
 * are kept as they are, apart from the spaces around the name, which the API
 * sometimes sends. The API's own "NA" (Aggregates) is kept too, as the value it
 * is.
 */
final readonly class Classification {

  /**
   * Constructs a classification.
   *
   * @param string $id
   *   The World Bank ID, for example "LCN" or "UMC".
   * @param string|null $iso2
   *   The 2-letter code, or NULL when the API sent none.
   * @param string|null $name
   *   The name, or NULL when the API sent none.
   */
  public function __construct(
    public string $id,
    public ?string $iso2,
    public ?string $name,
  ) {}

}
