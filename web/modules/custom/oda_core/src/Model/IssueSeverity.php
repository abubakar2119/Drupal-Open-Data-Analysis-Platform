<?php

declare(strict_types=1);

namespace Drupal\oda_core\Model;

/**
 * How serious a problem found in a provider response is.
 */
enum IssueSeverity: string {

  // The response cannot be used.
  case Error = 'error';

  // The response can be used, but something expected is missing.
  case Warning = 'warning';

}
