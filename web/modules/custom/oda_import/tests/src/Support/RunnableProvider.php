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
 * A provider the importer can run, which is no real source.
 *
 * It answers fetch() from a list, in order, and each answer is either a
 * response or something to throw. A test can therefore make the source fail
 * exactly as the real one does, without a network and without the World Bank:
 * the importer must behave the same for any provider.
 *
 * StubProvider is its opposite number for planning, where fetching is a fault.
 */
final class RunnableProvider implements MetadataAwareProviderInterface {

  /**
   * The requests fetch() was given, in order.
   *
   * @var list<\Drupal\oda_core\Model\DataRequest>
   */
  public array $fetched = [];

  /**
   * The descriptions normalizeWithMetadata() was given.
   *
   * @var list<\Drupal\oda_core\Metadata\MetadataDescription>
   */
  public array $normalizedWith = [];

  /**
   * The answers still to give.
   *
   * @var list<\Drupal\oda_core\Model\RawResponse|\Throwable>
   */
  private array $answers;

  /**
   * Constructs the provider.
   *
   * @param string $id
   *   The plugin ID.
   * @param list<\Drupal\oda_core\Model\RawResponse|\Throwable> $answers
   *   What fetch() returns or throws, in order.
   * @param \Closure(\Drupal\oda_core\Model\RawResponse, \Drupal\oda_core\Metadata\MetadataDescription): \Drupal\oda_core\Model\NormalizedResult|null $normalize
   *   Makes what normalizeWithMetadata() returns. It may throw. By default it
   *   returns an empty observations result.
   * @param bool $capable
   *   Whether the provider supplies observations at all.
   */
  public function __construct(
    private readonly string $id,
    array $answers = [],
    private readonly ?\Closure $normalize = NULL,
    private readonly bool $capable = TRUE,
  ) {
    $this->answers = $answers;
  }

  /**
   * Returns how many answers have not been asked for.
   */
  public function answersLeft(): int {
    return count($this->answers);
  }

  /**
   * {@inheritdoc}
   */
  public function fetch(DataRequest $request): RawResponse {
    $this->fetched[] = $request;
    if ($this->answers === []) {
      throw new \LogicException(sprintf('The provider "%s" was asked for more answers than the test gave it.', $this->id));
    }
    $answer = array_shift($this->answers);
    if ($answer instanceof \Throwable) {
      throw $answer;
    }
    return $answer;
  }

  /**
   * {@inheritdoc}
   */
  public function normalizeWithMetadata(RawResponse $response, MetadataDescription $metadata): NormalizedResult {
    $this->normalizedWith[] = $metadata;
    if ($this->normalize === NULL) {
      return ProviderAnswers::observations([]);
    }
    return ($this->normalize)($response, $metadata);
  }

  /**
   * {@inheritdoc}
   */
  public function describeMetadata(DataRequest $scope): MetadataDescription {
    return new MetadataDescription($this->id);
  }

  /**
   * {@inheritdoc}
   */
  public function getAttribution(): string {
    return 'A provider that only tests use';
  }

  /**
   * {@inheritdoc}
   */
  public function getSupportedKinds(): array {
    return $this->capable ? [DataKind::Observations] : [DataKind::Areas];
  }

  /**
   * {@inheritdoc}
   */
  public function validateRequest(DataRequest $request): void {
    if (!in_array($request->kind, $this->getSupportedKinds(), TRUE)) {
      throw new InvalidRequestException([sprintf('This provider does not supply %s.', $request->kind->value)]);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestUrl(DataRequest $request): string {
    return sprintf('test://%s/%s?page=%d', $this->id, implode(',', $request->indicators), $request->page);
  }

  /**
   * {@inheritdoc}
   */
  public function parseResponse(DataKind $kind, string $body, string $origin): RawResponse {
    throw new \LogicException('No test replays a saved answer through this provider.');
  }

  /**
   * {@inheritdoc}
   */
  public function normalize(RawResponse $response): NormalizedResult {
    throw new \LogicException('An import places rows with the plan, so normalizeWithMetadata() is used.');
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
   * @return array<string, mixed>
   *   The definition.
   */
  public function getPluginDefinition(): array {
    return ['id' => $this->id, 'label' => 'Test provider', 'description' => 'Used by tests only.'];
  }

}
