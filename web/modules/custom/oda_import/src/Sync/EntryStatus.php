<?php

declare(strict_types=1);

namespace Drupal\oda_import\Sync;

/**
 * What became of one area or indicator that a provider described.
 *
 * Three of the cases mean the entity can be used (Reused, Created and
 * WouldCreate). The others mean it cannot, and each says why. In every case
 * the answer is explicit: nothing is mapped to an entity by guessing.
 */
enum EntryStatus: string {

  // An entity with this code was already stored. It is used as it is.
  case Reused = 'reused';

  // The entity was missing, and this run stored it.
  case Created = 'created';

  // The entity is missing and could be stored. A dry run stores nothing.
  case WouldCreate = 'would_create';

  // The source does not know the code, or answered with an error for it.
  case Unknown = 'unknown';

  // The code or its details cannot be stored.
  //
  // For example the code has the wrong form, an area has no known type, or the
  // entity does not pass its own validation. Nothing is created.
  case Invalid = 'invalid';

  // There are several candidates and none is chosen.
  //
  // The source describes the code in several different ways, or several stored
  // entities have the code.
  case Ambiguous = 'ambiguous';

  // No entity has exactly this code, but one differs only in case.
  //
  // It is reported and not used, and no entity is created beside it: whether
  // "abc" and "ABC" are the same code is not for this run to decide.
  case CaseMismatch = 'case_mismatch';

  /**
   * Tells whether the entity exists, or would exist once it is stored.
   */
  public function isUsable(): bool {
    return match ($this) {
      self::Reused, self::Created, self::WouldCreate => TRUE,
      default => FALSE,
    };
  }

  /**
   * Tells whether an entity with this code is stored, and has an ID.
   */
  public function hasEntity(): bool {
    return $this === self::Reused || $this === self::Created;
  }

}
