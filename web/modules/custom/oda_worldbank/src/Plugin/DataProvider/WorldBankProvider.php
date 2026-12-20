<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Plugin\DataProvider;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\oda_core\Attribute\DataProvider;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Metadata\MetadataAwareProviderInterface;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_worldbank\Metadata\MetadataAdapter;
use Drupal\oda_worldbank\WorldBank\Client;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The World Bank Indicators API (version 2) as a data provider.
 *
 * This class only connects the generic provider contract to the services that
 * know the World Bank API. It holds no World Bank rules of its own:
 * - UrlBuilder: which address to call, and what is acceptable to ask for;
 * - Client: sending the request and checking the answer;
 * - Normalizer: turning the answer into the platform's shape;
 * - MetadataAdapter: saying what the areas and indicators are, and keeping the
 *   observations of the income groups, which need the areas list.
 *
 * The last is the optional capability MetadataAwareProviderInterface, which the
 * importer asks for. The generic contract, DataProviderInterface, is unchanged,
 * and normalize() still works without any areas list.
 */
#[DataProvider(
  id: Normalizer::PROVIDER_ID,
  label: new TranslatableMarkup('World Bank'),
  description: new TranslatableMarkup('Indicators of the World Bank Open Data API, version 2.'),
)]
class WorldBankProvider extends PluginBase implements MetadataAwareProviderInterface, ContainerFactoryPluginInterface {

  /**
   * Constructs the provider.
   *
   * @param array<string, mixed> $configuration
   *   The plugin configuration. Not used.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   * @param \Drupal\oda_worldbank\WorldBank\UrlBuilder $urlBuilder
   *   Builds addresses.
   * @param \Drupal\oda_worldbank\WorldBank\Client $client
   *   Sends requests.
   * @param \Drupal\oda_worldbank\WorldBank\Normalizer $normalizer
   *   Normalizes responses.
   * @param \Drupal\oda_worldbank\Metadata\MetadataAdapter $metadata
   *   Describes areas and indicators, and normalizes with them.
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected UrlBuilder $urlBuilder,
    protected Client $client,
    protected Normalizer $normalizer,
    protected MetadataAdapter $metadata,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container that supplies the services.
   * @param array<string, mixed> $configuration
   *   The plugin configuration. It is not used.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('oda_worldbank.url_builder'),
      $container->get('oda_worldbank.client'),
      $container->get('oda_worldbank.normalizer'),
      $container->get('oda_worldbank.metadata_adapter'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getAttribution(): string {
    return Normalizer::ATTRIBUTION;
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedKinds(): array {
    return [DataKind::Observations, DataKind::Areas, DataKind::Indicators];
  }

  /**
   * {@inheritdoc}
   */
  public function validateRequest(DataRequest $request): void {
    $problems = $this->urlBuilder->validate($request);
    if ($problems !== []) {
      throw new InvalidRequestException($problems);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestUrl(DataRequest $request): string {
    return $this->urlBuilder->build($request);
  }

  /**
   * {@inheritdoc}
   */
  public function fetch(DataRequest $request): RawResponse {
    return $this->client->request($this->urlBuilder->build($request), $request->kind);
  }

  /**
   * {@inheritdoc}
   */
  public function parseResponse(DataKind $kind, string $body, string $origin): RawResponse {
    return $this->client->parse($body, $origin, $kind);
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(RawResponse $response): NormalizedResult {
    return $this->normalizer->normalize($response);
  }

  /**
   * {@inheritdoc}
   */
  public function describeMetadata(DataRequest $scope): MetadataDescription {
    return $this->metadata->describe($scope);
  }

  /**
   * {@inheritdoc}
   */
  public function normalizeWithMetadata(RawResponse $response, MetadataDescription $metadata): NormalizedResult {
    return $this->metadata->normalize($response, $metadata);
  }

}
