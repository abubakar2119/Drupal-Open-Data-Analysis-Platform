<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Lookup;

/**
 * Why an area reference could not be matched to an area of the list.
 */
enum ResolutionFailure: string {

  // The reference has neither a 3-letter nor a 2-letter code.
  case MissingIdentifier = 'missing_identifier';

  // The list has no area with this 3-letter code.
  case UnknownCode = 'unknown_code';

  // The list has no area with this 2-letter code.
  case UnknownIso2 = 'unknown_iso2';

  // The list has several different areas with this 3-letter code.
  case ConflictingCode = 'conflicting_code';

  // The list has several areas with this 2-letter code.
  case SharedIso2 = 'shared_iso2';

}
