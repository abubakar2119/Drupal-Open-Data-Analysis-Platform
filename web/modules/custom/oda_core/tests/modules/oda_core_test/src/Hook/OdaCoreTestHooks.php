<?php

declare(strict_types=1);

namespace Drupal\oda_core_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hooks of the test module.
 */
final class OdaCoreTestHooks {

  /**
   * Marks every provider definition, to show they can be altered.
   *
   * @param array<string, array<string, mixed>> $definitions
   *   The provider plugin definitions.
   */
  #[Hook('oda_data_provider_info_alter')]
  public function alterProviders(array &$definitions): void {
    foreach ($definitions as &$definition) {
      $definition['altered_by_test_module'] = TRUE;
    }
  }

}
