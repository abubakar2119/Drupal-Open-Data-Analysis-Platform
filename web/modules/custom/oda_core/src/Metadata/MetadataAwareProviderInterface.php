<?php

declare(strict_types=1);

namespace Drupal\oda_core\Metadata;

use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\RawResponse;

/**
 * A data provider that can also say what its areas and indicators are.
 *
 * Observations name areas and indicators by codes. Before they can be stored,
 * the platform needs an area and an indicator entity for each code, and some
 * sources cannot be understood without their own lists: a source may send a
 * group of countries under a short code that only its areas list connects to
 * the code the platform stores.
 *
 * This is an optional capability, a second interface that a provider plugin
 * may implement next to DataProviderInterface, which it extends and does not
 * change. A provider that does not implement it still works for everything
 * else. The importer asks a provider for it with "instanceof" and reports a
 * provider that does not have it, so nothing about one source is known outside
 * its module.
 *
 * The rules:
 * - Nothing is stored here. Entities are created by the importer, from what a
 *   provider describes.
 * - Nothing is guessed. What the source does not say stays unsaid: an unknown
 *   area type is NULL, a missing description is NULL.
 * - Failures are reported as DataProviderInterface reports them.
 */
interface MetadataAwareProviderInterface extends DataProviderInterface {

  /**
   * Describes the areas and indicators that a scope of observations involves.
   *
   * This may use the network, as fetch() does, because only the source knows
   * its areas and indicators. It stores nothing.
   *
   * Every area and indicator the scope names is either described or reported as
   * a problem with its reason. A request for every area is described with every
   * area the source has. The codes of the descriptors are the codes the
   * platform stores, each once, even when the source's data names an area by
   * another code (an alias).
   *
   * @param \Drupal\oda_core\Model\DataRequest $scope
   *   The observations that are wanted, in all: the indicators, the areas and
   *   the period. It may name several indicators even if the source accepts
   *   one for each request.
   *
   * @return \Drupal\oda_core\Metadata\MetadataDescription
   *   What the source says about them.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If the scope is not acceptable. Nothing was sent.
   * @throws \Drupal\oda_core\Exception\TransportException
   *   If the source could not be reached or answered with an HTTP error.
   * @throws \Drupal\oda_core\Exception\InvalidResponseException
   *   If an answer that is needed as a whole cannot be used.
   */
  public function describeMetadata(DataRequest $scope): MetadataDescription;

  /**
   * Turns a checked observations response into the platform's shape.
   *
   * This is normalize() with the metadata at hand, so that nothing is left out
   * for want of context: an observation that names its area by an alias is
   * given the code the area is stored under. It uses no network.
   *
   * @param \Drupal\oda_core\Model\RawResponse $response
   *   A response returned by fetch() or parseResponse() of this same provider.
   * @param \Drupal\oda_core\Metadata\MetadataDescription $metadata
   *   A description made by describeMetadata() of this same provider.
   *
   * @return \Drupal\oda_core\Model\NormalizedResult
   *   The data, with its provenance and paging information.
   */
  public function normalizeWithMetadata(RawResponse $response, MetadataDescription $metadata): NormalizedResult;

}
