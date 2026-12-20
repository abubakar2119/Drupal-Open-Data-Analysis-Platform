<?php

declare(strict_types=1);

namespace Drupal\oda_core\Metadata;

/**
 * Why a provider could not describe an area or an indicator.
 *
 * Every reason means the same to the caller: there is no description to use for
 * this code, and the caller must not make one up.
 */
enum MetadataFailure: string {

  // The source does not know this code, or answered with an error for it.
  case Unknown = 'unknown';

  // The code cannot be used as a code of this source: it has the wrong form.
  case Invalid = 'invalid';

  // The source describes the code in several different ways.
  //
  // None of the descriptions is used, because choosing one would be a guess.
  case Conflict = 'conflict';

}
