<?php

declare(strict_types=1);

namespace Drupal\oda_core\Metadata;

/**
 * What a provider says about one indicator, in the platform's own terms.
 *
 * The optional parts are NULL when the source did not send them. Nothing is
 * invented to fill them.
 */
final readonly class IndicatorDescriptor {

  /**
   * Constructs a descriptor.
   *
   * @param string $code
   *   The provider's own code, exactly as the provider writes it.
   * @param string $name
   *   The name to show.
   * @param string|null $description
   *   The definition, as plain text from an outside source.
   * @param string|null $source
   *   The name of the dataset the indicator is published in, for attribution.
   */
  public function __construct(
    public string $code,
    public string $name,
    public ?string $description = NULL,
    public ?string $source = NULL,
  ) {}

}
