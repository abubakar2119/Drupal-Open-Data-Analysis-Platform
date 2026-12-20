<?php

declare(strict_types=1);

namespace Drupal\oda_import\Run;

/**
 * The same work is already being imported, so a second run was not started.
 *
 * The database decides this, through the unique key on an open run's key, so
 * two schedulers asking at the same moment cannot both be told yes. A caller
 * that catches this has not failed at anything: the import it wanted is
 * already under way.
 */
final class DuplicateRunException extends \RuntimeException {

}
