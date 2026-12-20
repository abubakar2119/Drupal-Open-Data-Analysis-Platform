<?php

declare(strict_types=1);

namespace Drupal\oda_core\Metadata;

use Drupal\oda_core\Model\DataKind;

/**
 * An area or an indicator that a provider could not describe, and why.
 *
 * A provider returns these next to the descriptions it could make, so that a
 * request for several things is not all lost because of one of them.
 */
final readonly class MetadataProblem {

  /**
   * Constructs a problem.
   *
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   What could not be described: DataKind::Areas or DataKind::Indicators.
   * @param string $requested
   *   The code exactly as the request named it.
   * @param \Drupal\oda_core\Metadata\MetadataFailure $failure
   *   Why there is no description.
   * @param string $message
   *   The reason in a sentence, with what the source said.
   *
   * @throws \InvalidArgumentException
   *   If the kind is not Areas or Indicators.
   */
  public function __construct(
    public DataKind $kind,
    public string $requested,
    public MetadataFailure $failure,
    public string $message,
  ) {
    if ($kind === DataKind::Observations) {
      throw new \InvalidArgumentException('Only areas and indicators can be described.');
    }
  }

}
