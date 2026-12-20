<?php

declare(strict_types=1);

namespace Drupal\oda_core\Mapping;

/**
 * Why a code could not be mapped to an entity ID.
 *
 * Every reason means the same thing for the caller: no ID was returned, and the
 * caller must not guess one.
 */
enum MappingFailure: string {

  // The code cannot be a code: it is empty, has spaces or is too long.
  case InvalidCode = 'invalid_code';

  // No stored entity has this code.
  case NotFound = 'not_found';

  // No stored entity has exactly this code, but one differs only in case.
  //
  // It is reported and not used. Whether "abc" and "ABC" are the same code is
  // not for the mapper to decide.
  case CaseMismatch = 'case_mismatch';

  // More than one stored entity has this code.
  //
  // The unique keys make this impossible, so it means the table was changed
  // behind the application's back. Any choice between the entities would be a
  // guess, so none is made.
  case Ambiguous = 'ambiguous';

}
