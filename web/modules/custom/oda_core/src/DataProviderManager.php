<?php

declare(strict_types=1);

namespace Drupal\oda_core;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\oda_core\Attribute\DataProvider;

/**
 * Finds the data provider plugins of all enabled modules.
 *
 * Plugins are found by their attribute, in "src/Plugin/DataProvider/" of each
 * module. The list is cached. Other modules can change it by implementing
 * hook_oda_data_provider_info_alter().
 *
 * @see \Drupal\oda_core\Attribute\DataProvider
 * @see \Drupal\oda_core\DataProviderInterface
 */
class DataProviderManager extends DefaultPluginManager {

  /**
   * Constructs the manager.
   *
   * @param \Traversable<string, string> $namespaces
   *   The namespaces of all enabled modules, where plugins are searched.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The cache for the plugin definitions.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    parent::__construct('Plugin/DataProvider', $namespaces, $module_handler, DataProviderInterface::class, DataProvider::class);
    $this->alterInfo('oda_data_provider_info');
    $this->setCacheBackend($cache_backend, 'oda_data_provider_plugins');
  }

}
