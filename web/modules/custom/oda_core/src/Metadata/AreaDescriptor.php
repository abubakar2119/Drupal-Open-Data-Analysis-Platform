<?php

declare(strict_types=1);

namespace Drupal\oda_core\Metadata;

/**
 * What a provider says about one area, in the platform's own terms.
 *
 * The code is the one the area is stored under (the "code" of an oda_area
 * entity), which is not always the code the source's data uses for it. That
 * other code is an alias. The descriptor carries both, so that data that names
 * the area by its alias can still be matched to it.
 *
 * Nothing here is checked: a descriptor may be incomplete, and the type may be
 * unknown. Whether it can be stored is decided where it is stored.
 */
final readonly class AreaDescriptor {

  /**
   * Constructs a descriptor.
   *
   * @param string $code
   *   The code the area is stored under, in capital letters and digits.
   * @param string $name
   *   The name to show.
   * @param string|null $type
   *   "country" or "aggregate" (the types of oda_area), or NULL when the source
   *   does not say. It is never guessed.
   * @param list<string> $aliases
   *   Other codes the source's data uses for the same area. They are never
   *   stored as the area's code.
   * @param string|null $requested
   *   The code the request used to ask for this area, when the request named
   *   it. NULL when the area was not asked for by name (a request for every
   *   area).
   */
  public function __construct(
    public string $code,
    public string $name,
    public ?string $type,
    public array $aliases = [],
    public ?string $requested = NULL,
  ) {}

}
