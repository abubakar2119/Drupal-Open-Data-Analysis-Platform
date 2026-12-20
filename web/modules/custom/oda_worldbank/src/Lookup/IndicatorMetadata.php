<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * What the World Bank says about one indicator.
 *
 * Every detail the API did not send is NULL. Nothing is invented, and text is
 * kept as sent, apart from the spaces around it.
 *
 * The unit, the topics and the other things the API sends are not kept, because
 * nothing in the platform uses them yet.
 */
final readonly class IndicatorMetadata {

  /**
   * Constructs the metadata of an indicator.
   *
   * @param string $code
   *   The indicator code, for example "SP.POP.TOTL".
   * @param string $name
   *   The name.
   * @param string|null $description
   *   The definition (the API calls it "sourceNote").
   * @param string|null $sourceId
   *   The ID of the source dataset, for example "2".
   * @param string|null $sourceName
   *   The name of the source dataset, for example "World Development
   *   Indicators". It is what the Indicator entity stores as its source.
   * @param string|null $sourceOrganization
   *   The organizations the data comes from, as the API words it. It is the
   *   attribution text and can be long.
   */
  public function __construct(
    public string $code,
    public string $name,
    public ?string $description,
    public ?string $sourceId,
    public ?string $sourceName,
    public ?string $sourceOrganization,
  ) {}

  /**
   * Tells whether another record says exactly the same.
   *
   * Every detail is compared, as text.
   */
  public function sameAs(self $other): bool {
    return json_encode($this, JSON_THROW_ON_ERROR) === json_encode($other, JSON_THROW_ON_ERROR);
  }

}
