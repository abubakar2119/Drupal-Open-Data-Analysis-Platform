<?php

declare(strict_types=1);

namespace Drupal\oda_core;

use Drupal\Component\Plugin\PluginInspectionInterface;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\RawResponse;

/**
 * The contract between the platform and a source of open data.
 *
 * A provider knows one outside source, such as a statistics API. It can say
 * what it would ask for, ask for it, and turn the answer into the platform's
 * own shape (\Drupal\oda_core\Model\NormalizedResult). Whoever calls a
 * provider never needs to know the source's addresses or JSON layout.
 *
 * A provider never stores anything. Writing to the database is the job of the
 * importer, which calls the provider and then saves what it gets back.
 *
 * To add a provider, create a class with the DataProvider attribute in
 * "src/Plugin/DataProvider/" of a module, implement this interface and
 * \Drupal\Core\Plugin\ContainerFactoryPluginInterface (so the services it needs
 * are injected), and enable the module. No other module changes.
 *
 * The flow for a caller is:
 * 1. validateRequest() to find out early whether the request is acceptable.
 * 2. fetch() to get a checked response, or parseResponse() to check a response
 *    that was saved earlier.
 * 3. normalize() to get the platform's shape.
 *
 * Failures are reported with exceptions that extend
 * \Drupal\oda_core\Exception\DataProviderException.
 *
 * @see \Drupal\oda_core\Attribute\DataProvider
 * @see \Drupal\oda_core\DataProviderManager
 */
interface DataProviderInterface extends PluginInspectionInterface {

  /**
   * Returns the credit line that must be shown with this provider's data.
   */
  public function getAttribution(): string;

  /**
   * Returns the kinds of data this provider can supply.
   *
   * @return list<\Drupal\oda_core\Model\DataKind>
   *   The supported kinds.
   */
  public function getSupportedKinds(): array;

  /**
   * Checks that the provider accepts a request, without contacting the source.
   *
   * @param \Drupal\oda_core\Model\DataRequest $request
   *   The request to check.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If anything in the request is not acceptable. The exception lists every
   *   problem, not only the first.
   */
  public function validateRequest(DataRequest $request): void;

  /**
   * Returns the address a request would be sent to.
   *
   * Nothing is sent. This lets a person see exactly what a request would do.
   *
   * @param \Drupal\oda_core\Model\DataRequest $request
   *   The request.
   *
   * @return string
   *   The full address.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If the request is not acceptable.
   */
  public function getRequestUrl(DataRequest $request): string;

  /**
   * Fetches the data from the source.
   *
   * This is the only method that uses the network.
   *
   * @param \Drupal\oda_core\Model\DataRequest $request
   *   The request.
   *
   * @return \Drupal\oda_core\Model\RawResponse
   *   A response that has been checked and found usable.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If the request is not acceptable. Nothing was sent.
   * @throws \Drupal\oda_core\Exception\TransportException
   *   If the source could not be reached or answered with an HTTP error.
   * @throws \Drupal\oda_core\Exception\InvalidResponseException
   *   If the source answered but the answer cannot be used, including an error
   *   reported inside a successful HTTP response.
   */
  public function fetch(DataRequest $request): RawResponse;

  /**
   * Checks a response body that was obtained earlier, without the network.
   *
   * This is the offline twin of fetch(): the same checks run on text that was
   * saved before. It is used to replay saved responses in tests and previews.
   *
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   The kind of data the body is supposed to hold.
   * @param string $body
   *   The response body, exactly as the source sent it.
   * @param string $origin
   *   Where the body came from, for example a file path. Shown to people and
   *   kept in the provenance of the result.
   *
   * @return \Drupal\oda_core\Model\RawResponse
   *   A response that has been checked and found usable.
   *
   * @throws \Drupal\oda_core\Exception\InvalidResponseException
   *   If the body cannot be used.
   */
  public function parseResponse(DataKind $kind, string $body, string $origin): RawResponse;

  /**
   * Turns a checked response into the platform's shape.
   *
   * @param \Drupal\oda_core\Model\RawResponse $response
   *   A response returned by fetch() or parseResponse() of this same provider.
   *
   * @return \Drupal\oda_core\Model\NormalizedResult
   *   The data, with its provenance and paging information.
   */
  public function normalize(RawResponse $response): NormalizedResult;

}
