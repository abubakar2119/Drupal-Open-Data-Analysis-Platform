<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * What the World Bank areas list says about one area.
 *
 * It keeps the codes as the API sent them and adds nothing:
 * - "code" is the "id" of the record. It is the code that data responses give
 *   as "countryiso3code", and the code the platform stores for the area.
 * - "iso2" is the "iso2Code" of the record, which is the "country.id" of data
 *   responses. It is NULL when the API sent none.
 *
 * The areas list has no separate 3-letter field. Its "id" has three characters
 * in every record seen, so threeLetterCode() gives it back when it does, and
 * NULL when it does not. Nothing is made up.
 *
 * Details that nothing in the platform uses yet are not kept: the
 * "adminregion", "lendingType", capital city and coordinates.
 */
final readonly class AreaMetadata {

  /**
   * The area type for a single country or territory.
   *
   * It has the same value as the Area entity's type, which a test checks.
   */
  public const TYPE_COUNTRY = 'country';

  /**
   * The area type for a group of countries.
   *
   * It has the same value as the Area entity's type, which a test checks.
   */
  public const TYPE_AGGREGATE = 'aggregate';

  /**
   * Constructs the metadata of an area.
   *
   * @param string $code
   *   The World Bank code (the "id" of the record).
   * @param string|null $iso2
   *   The 2-letter code, or NULL when the API sent none.
   * @param string $name
   *   The name, without surrounding spaces.
   * @param string|null $type
   *   "country" or "aggregate", from the region. NULL when the API did not send
   *   a region, because then it cannot be known.
   * @param \Drupal\oda_worldbank\Lookup\Classification|null $region
   *   The region, or NULL when the API sent none.
   * @param \Drupal\oda_worldbank\Lookup\Classification|null $incomeLevel
   *   The income level, or NULL when the API sent none.
   */
  public function __construct(
    public string $code,
    public ?string $iso2,
    public string $name,
    public ?string $type,
    public ?Classification $region,
    public ?Classification $incomeLevel,
  ) {}

  /**
   * Returns the code when it is a 3-letter code, otherwise NULL.
   */
  public function threeLetterCode(): ?string {
    return strlen($this->code) === 3 ? $this->code : NULL;
  }

  /**
   * Tells whether another record says exactly the same.
   *
   * Every detail is compared, as text. PHP's own loose comparison would call
   * the codes "1E3" and "1000" equal.
   */
  public function sameAs(self $other): bool {
    return json_encode($this, JSON_THROW_ON_ERROR) === json_encode($other, JSON_THROW_ON_ERROR);
  }

}
