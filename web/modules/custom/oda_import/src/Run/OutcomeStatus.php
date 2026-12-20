<?php

declare(strict_types=1);

namespace Drupal\oda_import\Run;

/**
 * What became of one import request.
 *
 * The four that are not failures are told apart on purpose: "nothing came
 * back" is a success and must not look like a fault, and "some rows could not
 * be placed" must not look like a clean run.
 */
enum OutcomeStatus: string {

  // Everything the source sent was stored.
  case Imported = 'imported';

  // Some rows were stored and some could not be placed. The ones that could
  // not are listed with their reason; none was dropped in silence.
  case PartiallyImported = 'partially_imported';

  // The source answered, and had nothing for this request. Nothing is wrong.
  case NothingToImport = 'nothing_to_import';

  // The request failed in a way that may pass. It is tried again if it has
  // attempts left, and nothing was stored.
  case Retry = 'retry';

  // The request failed in a way that trying again cannot fix. Nothing was
  // stored, and the item is dropped rather than tried for ever.
  case Failed = 'failed';

  /**
   * Tells whether anything was stored.
   */
  public function stored(): bool {
    return $this === self::Imported || $this === self::PartiallyImported;
  }

  /**
   * Tells whether the request is finished with, whether or not it went well.
   */
  public function isFinal(): bool {
    return $this !== self::Retry;
  }

}
