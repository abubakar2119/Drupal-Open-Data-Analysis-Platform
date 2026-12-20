<?php

declare(strict_types=1);

namespace Drupal\oda_core\Model;

/**
 * The kinds of data a provider can be asked for.
 *
 * Each kind corresponds to one oda_core entity type, so the list is about the
 * platform's data model and not about any one provider.
 */
enum DataKind: string {

  // Measured values: one number per indicator, area and period.
  case Observations = 'observations';

  // Places that data describes: countries and aggregates such as regions.
  case Areas = 'areas';

  // The definitions of the things that are measured.
  case Indicators = 'indicators';

}
