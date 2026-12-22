<?php

declare(strict_types=1);

namespace Drupal\oda_gdp_dashboard;

use Drupal\Core\Cache\CacheBackendInterface;
use GuzzleHttp\ClientInterface;

/**
 * Retrieves live economic and population data from the World Bank API.
 */
final class WorldBankGdpClient {

  private const BASE_URL = 'https://api.worldbank.org/v2';

  private const INDICATORS = [
    'gdp' => 'NY.GDP.MKTP.CD',
    'population' => 'SP.POP.TOTL',
  ];

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly CacheBackendInterface $cache,
  ) {}

  /**
   * Gets available countries from the World Bank.
   */
  public function getCountries(): array {
    $cid = 'oda_gdp_dashboard:countries';
    $cached = $this->cache->get($cid);

    if ($cached !== FALSE) {
      return $cached->data;
    }

    $response = $this->httpClient->request('GET', self::BASE_URL . '/country', [
      'query' => [
        'format' => 'json',
        'per_page' => 400,
      ],
      'timeout' => 20,
    ]);

    $data = json_decode((string) $response->getBody(), TRUE);

    if (!is_array($data) || !isset($data[1]) || !is_array($data[1])) {
      throw new \RuntimeException('The World Bank country list could not be read.');
    }

    $countries = [];

    foreach ($data[1] as $country) {
      $iso3 = strtoupper($country['id'] ?? '');
      $name = $country['name'] ?? '';
      $region = $country['region']['id'] ?? 'NA';

      if (preg_match('/^[A-Z]{3}$/', $iso3) && $region !== 'NA' && $name !== '') {
        $countries[] = [
          'iso3' => $iso3,
          'name' => $name,
        ];
      }
    }

    usort(
      $countries,
      fn(array $a, array $b): int => strcasecmp($a['name'], $b['name'])
    );

    $this->cache->set($cid, $countries, time() + 86400);

    return $countries;
  }

  /**
   * Gets observations for a country and indicator.
   */
  public function getIndicator(
    string $country,
    string $indicator,
    int $startYear,
    int $endYear,
  ): array {
    if (!isset(self::INDICATORS[$indicator])) {
      throw new \InvalidArgumentException('Unsupported World Bank indicator.');
    }

    $country = strtoupper($country);
    $cid = sprintf(
      'oda_gdp_dashboard:indicator:%s:%s:%d:%d',
      $country,
      $indicator,
      $startYear,
      $endYear,
    );

    $cached = $this->cache->get($cid);

    if ($cached !== FALSE) {
      return $cached->data;
    }

    $indicatorCode = self::INDICATORS[$indicator];

    $response = $this->httpClient->request(
      'GET',
      self::BASE_URL . '/country/' . rawurlencode($country) . '/indicator/' . $indicatorCode,
      [
        'query' => [
          'date' => $startYear . ':' . $endYear,
          'format' => 'json',
          'per_page' => 100,
        ],
        'timeout' => 20,
      ],
    );

    $data = json_decode((string) $response->getBody(), TRUE);

    if (!is_array($data) || !isset($data[1]) || !is_array($data[1])) {
      throw new \RuntimeException('The World Bank indicator response could not be read.');
    }

    $rows = [];

    foreach ($data[1] as $item) {
      $rows[] = [
        'year' => (string) ($item['date'] ?? ''),
        'value' => $item['value'] ?? NULL,
      ];
    }

    usort(
      $rows,
      fn(array $a, array $b): int => (int) $a['year'] <=> (int) $b['year']
    );

    $this->cache->set($cid, $rows, time() + 3600);

    return $rows;
  }

  /**
   * Gets GDP observations for backward compatibility.
   */
  public function getGdp(string $country, int $startYear, int $endYear): array {
    return $this->getIndicator($country, 'gdp', $startYear, $endYear);
  }

}
