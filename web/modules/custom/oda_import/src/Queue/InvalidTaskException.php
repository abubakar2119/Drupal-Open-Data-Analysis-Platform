<?php

declare(strict_types=1);

namespace Drupal\oda_import\Queue;

/**
 * A queue item that cannot be run, and that trying again would not fix.
 *
 * It means the payload itself is wrong: it was written by another release, it
 * is damaged, or it does not hold the request it claims to. The worker reports
 * it and drops the item. It is never treated as a plan with nothing in it,
 * because "nothing to import" and "this cannot be read" are different answers
 * and only one of them is safe to ignore.
 */
final class InvalidTaskException extends \RuntimeException {

}
