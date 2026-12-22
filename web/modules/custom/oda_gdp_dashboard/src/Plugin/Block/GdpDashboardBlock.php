<?php

declare(strict_types=1);

namespace Drupal\oda_gdp_dashboard\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\oda_gdp_dashboard\Controller\GdpDashboardController;

/**
 * Provides the live World Bank GDP dashboard block.
 *
 * @Block(
 *   id = "oda_gdp_dashboard_block",
 *   admin_label = @Translation("ODA: Live World Bank GDP Dashboard"),
 *   category = @Translation("ODA")
 * )
 */
final class GdpDashboardBlock extends BlockBase {

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $controller = GdpDashboardController::create(\Drupal::getContainer());

    return $controller->page(\Drupal::request());
  }

}
