<?php

declare(strict_types=1);

namespace Drupal\oda_import\Plan;

/**
 * Whether a plan covers what was asked for.
 */
enum PlanStatus: string {

  // Every area and indicator that was asked for can be imported.
  case Ready = 'ready';

  // Some can be imported and some cannot. The plan covers only the ones that
  // can, and lists the rest with their reasons.
  case Partial = 'partial';

  // Nothing can be imported: no indicator or no area is usable.
  case Blocked = 'blocked';

}
