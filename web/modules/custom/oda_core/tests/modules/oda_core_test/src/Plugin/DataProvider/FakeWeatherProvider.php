<?php

declare(strict_types=1);

namespace Drupal\oda_core_test\Plugin\DataProvider;

use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\oda_core\Attribute\DataProvider;
use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\Pagination;
use Drupal\oda_core\Model\Provenance;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_core\Model\ValidationResult;

/**
 * A made-up weather source, to show how small a provider can be.
 *
 * It uses no network and knows nothing about the World Bank. It only
 * implements the contract.
 */
#[DataProvider(
  id: 'fake_weather',
  label: new TranslatableMarkup('Fake weather'),
  description: new TranslatableMarkup('A provider that exists only in tests.'),
)]
class FakeWeatherProvider extends PluginBase implements DataProviderInterface {

  /**
   * {@inheritdoc}
   */
  public function getAttribution(): string {
    return 'Fake Weather Service';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedKinds(): array {
    return [DataKind::Observations];
  }

  /**
   * {@inheritdoc}
   */
  public function validateRequest(DataRequest $request): void {
    if ($request->kind !== DataKind::Observations) {
      throw new InvalidRequestException(['Only observations are available.']);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestUrl(DataRequest $request): string {
    $this->validateRequest($request);
    return 'fake://weather/' . implode(',', $request->areas);
  }

  /**
   * {@inheritdoc}
   */
  public function fetch(DataRequest $request): RawResponse {
    return $this->parseResponse($request->kind, '{"temperature": 21.5}', $this->getRequestUrl($request));
  }

  /**
   * {@inheritdoc}
   */
  public function parseResponse(DataKind $kind, string $body, string $origin): RawResponse {
    return new RawResponse($kind, $origin, 200, json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR), 1800000000, 0.0, new ValidationResult());
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(RawResponse $response): NormalizedResult {
    $payload = is_array($response->payload) ? $response->payload : [];
    return new NormalizedResult(
      DataKind::Observations,
      new Provenance('fake_weather', $this->getAttribution(), NULL, NULL, NULL, $response->url, $response->fetchedAt),
      new Pagination(1, 1, 1, 1),
      observations: [
        [
          'indicator' => 'TEMP',
          'area' => 'LHR',
          'period' => '2026M01',
          'value' => $payload['temperature'] ?? NULL,
          'obs_status' => '',
          'fetched' => $response->fetchedAt,
        ],
      ],
    );
  }

}
