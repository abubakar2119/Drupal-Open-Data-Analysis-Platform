<?php

declare(strict_types=1);

namespace Drupal\oda_gdp_dashboard\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\oda_gdp_dashboard\WorldBankGdpClient;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Controller for the live World Bank dashboard.
 */
final class GdpDashboardController extends ControllerBase {

  public function __construct(
    private readonly WorldBankGdpClient $worldBank,
  ) {}

  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('oda_gdp_dashboard.world_bank'),
    );
  }

  /**
   * Displays the dashboard.
   */
  public function page(Request $request): array {
    $currentYear = (int) date('Y');
    $startYear = (int) $request->query->get('start_year', '2015');
    $endYear = (int) $request->query->get('end_year', '2024');
    $selectedCountry = strtoupper((string) $request->query->get('country', 'PAK'));
    $selectedIndicator = (string) $request->query->get('indicator', 'gdp');

    $indicators = [
      'gdp' => [
        'label' => 'GDP (current US$)',
        'heading' => 'GDP by year',
        'description' => 'Current US dollars, shown in billions',
        'column' => 'GDP (current US$)',
        'source_code' => 'NY.GDP.MKTP.CD',
      ],
      'population' => [
        'label' => 'Population, total',
        'heading' => 'Population by year',
        'description' => 'Total population (people)',
        'column' => 'Population, total',
        'source_code' => 'SP.POP.TOTL',
      ],
    ];

    if (!isset($indicators[$selectedIndicator])) {
      $selectedIndicator = 'gdp';
    }

    if ($startYear < 1960 || $startYear > $currentYear) {
      $startYear = 2015;
    }
    if ($endYear < 1960 || $endYear > $currentYear) {
      $endYear = min(2024, $currentYear);
    }
    if ($startYear > $endYear) {
      [$startYear, $endYear] = [$endYear, $startYear];
    }

    $countries = [];
    $rows = [];
    $error = NULL;

    try {
      $countries = $this->worldBank->getCountries();

      $validCodes = array_column($countries, 'iso3');
      if (!in_array($selectedCountry, $validCodes, TRUE)) {
        $selectedCountry = 'PAK';
      }

      $rows = $this->worldBank->getIndicator(
        $selectedCountry,
        $selectedIndicator,
        $startYear,
        $endYear,
      );
    }
    catch (\Throwable $exception) {
      $error = 'The World Bank service is temporarily unavailable. Please try again.';
      $this->getLogger('oda_gdp_dashboard')->error(
        'World Bank API error: @message',
        ['@message' => $exception->getMessage()],
      );
    }

    $maxValue = 0.0;
    foreach ($rows as $row) {
      if ($row['value'] !== NULL) {
        $maxValue = max($maxValue, (float) $row['value']);
      }
    }

    foreach ($rows as &$row) {
      $value = $row['value'];

      if ($value === NULL) {
        $row['formatted_value'] = 'No data';
      }
      elseif ($selectedIndicator === 'gdp') {
        $row['formatted_value'] = '$' . number_format((float) $value / 1_000_000_000, 2) . ' billion';
      }
      else {
        $row['formatted_value'] = number_format((float) $value, 0);
      }

      $row['width'] = ($value !== NULL && $maxValue > 0)
        ? round(((float) $value / $maxValue) * 100, 2)
        : 0;
    }
    unset($row);

    return [
      '#theme' => 'oda_gdp_dashboard',
      '#countries' => $countries,
      '#selected_country' => $selectedCountry,
      '#selected_indicator' => $selectedIndicator,
      '#indicators' => $indicators,
      '#indicator_info' => $indicators[$selectedIndicator],
      '#start_year' => $startYear,
      '#end_year' => $endYear,
      '#years' => range($currentYear, 1960),
      '#rows' => $rows,
      '#error' => $error,
      '#attached' => [
        'library' => [
          'oda_gdp_dashboard/dashboard',
        ],
      ],
      '#cache' => [
        'max-age' => 0,
      ],
    ];
  }

}
