<?php

declare(strict_types=1);

namespace Drupal\oda_core\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Marks a class as a data provider plugin.
 *
 * Put it on a class in "src/Plugin/DataProvider/" of any module. The class must
 * implement \Drupal\oda_core\DataProviderInterface.
 *
 * @see \Drupal\oda_core\DataProviderManager
 * @see \Drupal\oda_core\DataProviderInterface
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class DataProvider extends Plugin {

  /**
   * Constructs the attribute.
   *
   * @param string $id
   *   The machine name of the provider, for example "weather". It is also
   *   stored in the "provider" field of every indicator the provider supplies,
   *   so it must not change once data exists.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $label
   *   The name shown to people.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   A short description of the source.
   * @param class-string|null $deriver
   *   An optional deriver class, as for any plugin.
   */
  public function __construct(
    public readonly string $id,
    public readonly TranslatableMarkup $label,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly ?string $deriver = NULL,
  ) {}

}
