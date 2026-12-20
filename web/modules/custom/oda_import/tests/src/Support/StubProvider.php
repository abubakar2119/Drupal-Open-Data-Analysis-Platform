<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Support;

use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Metadata\MetadataAwareProviderInterface;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\RawResponse;

/**
 * A provider for the tests of the importer, which is no real source.
 *
 * The importer must work with any provider. This one is not the World Bank and
 * knows nothing about it: it says what it is told to say, so a test can show
 * that the importer only relies on the neutral contract.
 *
 * It can describe metadata, and it can refuse a request. Everything else a
 * provider can do, fetching and normalizing, fails the test when it is called:
 * planning must never fetch observations.
 */
final class StubProvider implements MetadataAwareProviderInterface {

  /**
   * The requests that validateRequest() was given.
   *
   * @var list<\Drupal\oda_core\Model\DataRequest>
   */
  public array $validated = [];

  /**
   * The scopes that describeMetadata() was given.
   *
   * @var list<\Drupal\oda_core\Model\DataRequest>
   */
  public array $described = [];

  /**
   * Constructs the provider.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Closure(\Drupal\oda_core\Model\DataRequest): \Drupal\oda_core\Metadata\MetadataDescription $describe
   *   Makes what describeMetadata() returns. It may throw.
   * @param array<string, string> $invalid
   *   Codes that validateRequest() refuses, each with its reason.
   * @param list<\Drupal\oda_core\Model\DataKind> $kinds
   *   What the provider says it supplies.
   */
  public function __construct(
    private readonly string $id,
    private readonly \Closure $describe,
    private readonly array $invalid = [],
    private readonly array $kinds = [DataKind::Observations],
  ) {}

  /**
   * Makes a provider that always gives the same description.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\oda_core\Metadata\MetadataDescription $description
   *   What describeMetadata() returns.
   * @param array<string, string> $invalid
   *   Codes that validateRequest() refuses, each with its reason.
   */
  public static function describing(string $id, MetadataDescription $description, array $invalid = []): self {
    return new self($id, static fn (): MetadataDescription => $description, $invalid);
  }

  /**
   * {@inheritdoc}
   */
  public function describeMetadata(DataRequest $scope): MetadataDescription {
    $this->described[] = $scope;
    return ($this->describe)($scope);
  }

  /**
   * {@inheritdoc}
   */
  public function normalizeWithMetadata(RawResponse $response, MetadataDescription $metadata): NormalizedResult {
    throw new \LogicException('Planning must not normalize observations.');
  }

  /**
   * {@inheritdoc}
   */
  public function getAttribution(): string {
    return 'Stub source';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedKinds(): array {
    return $this->kinds;
  }

  /**
   * {@inheritdoc}
   */
  public function validateRequest(DataRequest $request): void {
    $this->validated[] = $request;

    $problems = [];
    foreach ([...$request->indicators, ...$request->areas] as $code) {
      if (isset($this->invalid[$code])) {
        $problems[] = $this->invalid[$code];
      }
    }
    if ($problems !== []) {
      throw new InvalidRequestException($problems);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestUrl(DataRequest $request): string {
    return 'stub://' . $this->id;
  }

  /**
   * {@inheritdoc}
   */
  public function fetch(DataRequest $request): RawResponse {
    throw new \LogicException('Planning must not fetch observations.');
  }

  /**
   * {@inheritdoc}
   */
  public function parseResponse(DataKind $kind, string $body, string $origin): RawResponse {
    throw new \LogicException('Planning must not read responses.');
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(RawResponse $response): NormalizedResult {
    throw new \LogicException('Planning must not normalize observations.');
  }

  /**
   * {@inheritdoc}
   */
  public function getPluginId(): string {
    return $this->id;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, string>
   *   The definition, which holds only the ID.
   */
  public function getPluginDefinition(): array {
    return ['id' => $this->id];
  }

}
