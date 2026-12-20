<?php

declare(strict_types=1);

namespace Drupal\oda_import\Sync;

/**
 * Storing the missing entities failed, and none of them was stored.
 *
 * The entities are stored in one transaction. When one cannot be saved, for
 * example because another process stored the same code a moment earlier, all
 * of them are rolled back, so a failed run leaves nothing half done. Running
 * the synchronization again is safe: it finds what exists and stores the rest.
 */
final class MetadataSyncException extends \RuntimeException {
}
