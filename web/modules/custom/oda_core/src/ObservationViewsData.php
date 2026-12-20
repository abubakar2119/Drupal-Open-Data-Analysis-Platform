<?php

declare(strict_types=1);

namespace Drupal\oda_core;

use Drupal\views\EntityViewsData;

/**
 * Views integration for observations.
 *
 * Everything Views needs (tables, fields, sorts, relationships to the area and
 * indicator entities, contextual filters) comes from the parent class. The
 * only addition is the filter type for the two reference columns: Views would
 * otherwise offer a plain number box for them, while the "entity reference"
 * filter lets site builders expose a picker that lists areas or indicators by
 * name, optionally with multiple selection.
 */
class ObservationViewsData extends EntityViewsData {

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The Views data, keyed by table.
   */
  public function getViewsData(): array {
    $data = parent::getViewsData();
    $table = $this->entityType->getBaseTable();
    if ($table === NULL) {
      throw new \LogicException('The observation entity type has no base table.');
    }

    foreach (['indicator', 'area'] as $field_name) {
      $data[$table][$field_name]['filter'] = [
        'id' => 'entity_reference',
        'entity_type' => $this->entityType->id(),
        'field_name' => $field_name,
      ] + ($data[$table][$field_name]['filter'] ?? []);
    }

    return $data;
  }

}
