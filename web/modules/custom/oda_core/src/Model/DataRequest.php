<?php

declare(strict_types=1);

namespace Drupal\oda_core\Model;

/**
 * A provider-neutral description of the data that is wanted.
 *
 * This object only says WHAT is wanted, in the platform's own terms: which
 * indicators, which areas, which periods. A provider decides HOW to ask its
 * source for it, and which values it accepts. Nothing here is checked, because
 * what counts as valid differs per provider: see
 * DataProviderInterface::validateRequest().
 *
 * Periods use the same text format as the oda_observation "period" field:
 * "2022", "2022Q1" or "2022M01".
 */
final readonly class DataRequest {

  /**
   * Constructs a request.
   *
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   What is wanted.
   * @param list<string> $areas
   *   Area codes. For observations they are required. For areas an empty list
   *   means "all areas".
   * @param list<string> $indicators
   *   Indicator codes.
   * @param string|null $periodFrom
   *   The first period, or the only period when $periodTo is NULL.
   * @param string|null $periodTo
   *   The last period of a range.
   * @param int $page
   *   The page number, starting at 1.
   * @param int|null $perPage
   *   Records per page. NULL leaves the choice to the provider.
   * @param array<string, string|int> $options
   *   Provider-specific settings, for example a source ID. A
   *   provider rejects the names it does not know.
   */
  public function __construct(
    public DataKind $kind,
    public array $areas = [],
    public array $indicators = [],
    public ?string $periodFrom = NULL,
    public ?string $periodTo = NULL,
    public int $page = 1,
    public ?int $perPage = NULL,
    public array $options = [],
  ) {}

  /**
   * Creates a request for measured values.
   *
   * @param list<string> $indicators
   *   Indicator codes.
   * @param list<string> $areas
   *   Area codes.
   * @param string|null $periodFrom
   *   The first period, or the only one.
   * @param string|null $periodTo
   *   The last period of a range.
   * @param int $page
   *   The page number.
   * @param int|null $perPage
   *   Records per page.
   * @param array<string, string|int> $options
   *   Provider-specific settings.
   */
  public static function observations(array $indicators, array $areas, ?string $periodFrom = NULL, ?string $periodTo = NULL, int $page = 1, ?int $perPage = NULL, array $options = []): self {
    return new self(DataKind::Observations, $areas, $indicators, $periodFrom, $periodTo, $page, $perPage, $options);
  }

  /**
   * Creates a request for area descriptions.
   *
   * @param list<string> $areas
   *   Area codes, or an empty list for all areas.
   * @param int $page
   *   The page number.
   * @param int|null $perPage
   *   Records per page.
   */
  public static function areas(array $areas = [], int $page = 1, ?int $perPage = NULL): self {
    return new self(DataKind::Areas, $areas, [], NULL, NULL, $page, $perPage);
  }

  /**
   * Creates a request for indicator descriptions.
   *
   * @param list<string> $indicators
   *   Indicator codes.
   * @param int $page
   *   The page number.
   * @param int|null $perPage
   *   Records per page.
   * @param array<string, string|int> $options
   *   Provider-specific settings.
   */
  public static function indicators(array $indicators, int $page = 1, ?int $perPage = NULL, array $options = []): self {
    return new self(DataKind::Indicators, [], $indicators, NULL, NULL, $page, $perPage, $options);
  }

}
