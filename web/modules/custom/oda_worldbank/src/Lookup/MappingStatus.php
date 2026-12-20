<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * How far an area reference or an indicator code got on its way to an entity.
 *
 * Only Mapped carries an entity ID. Every other status says what is missing, so
 * that the caller can act on it (or leave it) and nothing is hidden.
 */
enum MappingStatus: string {

  // The World Bank knows it, and exactly one stored entity has its code.
  case Mapped = 'mapped';

  // The World Bank side could not name it.
  //
  // For an area: the areas list has no matching area, or it is ambiguous. For
  // an indicator: the lookup returned no usable description. No entity was
  // looked for.
  case Unresolved = 'unresolved';

  // The World Bank knows it, but no stored entity has its code yet.
  //
  // The entry carries the metadata, which is what a later step needs to create
  // the entity. This step does not create it.
  case MissingEntity = 'missing_entity';

  // The World Bank knows it, but several stored entities have its code.
  case Ambiguous = 'ambiguous';

  // The World Bank knows it, but the stored code differs, or cannot be a code.
  //
  // For example, the entity is stored as "abc" and the code is "ABC".
  case Rejected = 'rejected';

}
