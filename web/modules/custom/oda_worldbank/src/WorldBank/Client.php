<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\WorldBank;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_core\Model\ValidationResult;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Exception\ResponseTransferException;
use Psr\Log\LoggerInterface;

/**
 * Sends requests to the World Bank API and hands back a checked response.
 *
 * It uses Drupal's own HTTP client, so proxy settings and test doubles work as
 * everywhere else in Drupal. What it does:
 * - sends one GET request, with fixed time limits;
 * - tells apart "could not reach it", "answered with an HTTP error" and
 *   "answered but the answer is unusable";
 * - decodes the JSON and passes it to Validator, which also catches the errors
 *   the API reports inside a successful HTTP response.
 *
 * What it does not do: it does not retry. Whether to try again, and when, is
 * for the caller to decide, because only the caller knows how many attempts
 * were already made. A TransportException says whether trying again could help.
 * It also does not store anything.
 *
 * It only sends addresses that start with UrlBuilder::BASE_URL, so a wrong
 * address can never send a request to another server.
 */
final class Client {

  /**
   * Seconds allowed to open a connection.
   */
  public const CONNECT_TIMEOUT = 10.0;

  /**
   * Seconds allowed for the whole request.
   *
   * Requests that the API had not answered before took between 17 and 67
   * seconds when measured, and one stayed silent for over four minutes. 90
   * seconds leaves room for the usual slow case without waiting forever.
   */
  public const TIMEOUT = 90.0;

  /**
   * The largest response body, in bytes, that is decoded.
   *
   * A 20,000-record page measured about 1.3 MB, so this is generous.
   */
  public const MAX_BODY_BYTES = 25 * 1024 * 1024;

  /**
   * The name sent to the API. It holds nothing about the site or its owner.
   */
  public const USER_AGENT = 'OpenDataAnalysisPlatform/1.0 (+https://www.drupal.org)';

  /**
   * Constructs the client.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   Drupal's HTTP client.
   * @param \Drupal\oda_worldbank\WorldBank\Validator $validator
   *   Checks what comes back.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The clock.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger for this module.
   */
  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly Validator $validator,
    private readonly TimeInterface $time,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Sends a request and returns the checked response.
   *
   * @param string $url
   *   An address made by UrlBuilder.
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   The kind of data the response is supposed to hold.
   *
   * @return \Drupal\oda_core\Model\RawResponse
   *   The decoded and validated response.
   *
   * @throws \Drupal\oda_core\Exception\InvalidRequestException
   *   If the address does not belong to the World Bank API. Nothing was sent.
   * @throws \Drupal\oda_core\Exception\TransportException
   *   If the API could not be reached or answered with an HTTP error.
   * @throws \Drupal\oda_core\Exception\InvalidResponseException
   *   If the answer cannot be used.
   */
  public function request(string $url, DataKind $kind): RawResponse {
    if (!str_starts_with($url, UrlBuilder::BASE_URL . '/')) {
      throw new InvalidRequestException(['Only addresses of the World Bank API can be requested.']);
    }

    $started = $this->time->getCurrentMicroTime();
    try {
      $response = $this->httpClient->request('GET', $url, [
        'headers' => [
          'Accept' => 'application/json',
          'User-Agent' => self::USER_AGENT,
        ],
        'connect_timeout' => self::CONNECT_TIMEOUT,
        'timeout' => self::TIMEOUT,
        // HTTP errors are handled below, where the status can be explained.
        'http_errors' => FALSE,
        // The API address is HTTPS. A redirect must stay on HTTPS.
        'allow_redirects' => ['max' => 2, 'protocols' => ['https']],
      ]);
    }
    catch (ResponseTransferException $e) {
      // The API started to answer, and the transfer then broke or ran out of
      // time. Often temporary.
      throw $this->transportFailure(sprintf('The answer of the World Bank API was cut short: %s', $e->getMessage()), $e->getResponse()->getStatusCode(), TRUE, $url, $e);
    }
    catch (ResponseException $e) {
      // The API did answer, and the request was stopped for another reason,
      // for example a redirect to an address that is not HTTPS. Asking again
      // would give the same answer.
      throw $this->transportFailure(sprintf('The request to the World Bank API was stopped: %s', $e->getMessage()), $e->getResponse()->getStatusCode(), FALSE, $url, $e);
    }
    catch (NetworkException $e) {
      // No connection, or a time limit was hit. Often temporary.
      throw $this->transportFailure(sprintf('The World Bank API could not be reached: %s', $e->getMessage()), NULL, TRUE, $url, $e);
    }
    catch (GuzzleException $e) {
      // Anything else is not understood well enough to advise a retry.
      throw $this->transportFailure(sprintf('The request to the World Bank API failed: %s', $e->getMessage()), NULL, FALSE, $url, $e);
    }
    $elapsed = $this->time->getCurrentMicroTime() - $started;

    $status = $response->getStatusCode();
    if ($status === 429 || $status >= 500) {
      // Too many requests, or a fault on the server side. Often temporary: the
      // API has been seen answering 502 with an HTML page now and then.
      throw $this->transportFailure(sprintf('The World Bank API answered with HTTP %d.', $status), $status, TRUE, $url);
    }
    if ($status !== 200) {
      throw $this->transportFailure(sprintf('The World Bank API answered with HTTP %d.', $status), $status, FALSE, $url);
    }

    $size = $response->getBody()->getSize();
    if ($size !== NULL && $size > self::MAX_BODY_BYTES) {
      throw $this->transportFailure(sprintf('The response is %d bytes, more than the %d bytes accepted.', $size, self::MAX_BODY_BYTES), $status, FALSE, $url);
    }

    try {
      return $this->parse((string) $response->getBody(), $url, $kind, $status, $elapsed);
    }
    catch (InvalidResponseException $e) {
      $this->logger->warning('The World Bank API sent an unusable response for @url: @message', [
        '@url' => $url,
        '@message' => $e->getMessage(),
      ]);
      throw $e;
    }
  }

  /**
   * Decodes and validates a response body that is already in hand.
   *
   * This is what request() does after the network part, and it is used on its
   * own to replay a response that was saved earlier.
   *
   * @param string $body
   *   The response body.
   * @param string $origin
   *   The address or file the body came from.
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   The kind of data the body is supposed to hold.
   * @param int $statusCode
   *   The HTTP status that went with the body.
   * @param float $elapsed
   *   How many seconds the request took.
   *
   * @return \Drupal\oda_core\Model\RawResponse
   *   The decoded and validated response.
   *
   * @throws \Drupal\oda_core\Exception\InvalidResponseException
   *   If the body is empty, is not JSON, or does not have the documented
   *   structure, or holds an error reported by the API.
   */
  public function parse(string $body, string $origin, DataKind $kind, int $statusCode = 200, float $elapsed = 0.0): RawResponse {
    if (trim($body) === '') {
      throw new InvalidResponseException('The response body is empty.');
    }

    try {
      $decoded = json_decode($body, TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new InvalidResponseException(sprintf('The response is not valid JSON (%s). It begins with: "%s"', $e->getMessage(), $this->beginning($body)), NULL, $e);
    }

    $validation = $this->validator->validate($decoded, $kind);
    if (!$validation->isValid()) {
      throw new InvalidResponseException($this->summary($validation), $validation);
    }

    return new RawResponse($kind, $origin, $statusCode, $decoded, $this->time->getCurrentTime(), $elapsed, $validation);
  }

  /**
   * Logs a transport problem and returns the exception to throw.
   */
  private function transportFailure(string $message, ?int $status, bool $retryable, string $url, ?\Throwable $previous = NULL): TransportException {
    $this->logger->warning('@message (@url)', [
      '@message' => $message,
      '@url' => $url,
    ]);
    return new TransportException($message, $status, $retryable, $previous);
  }

  /**
   * Writes the first error, and how many more there are, as one sentence.
   */
  private function summary(ValidationResult $validation): string {
    $first = $validation->getErrors()[0];
    $more = $validation->countErrors() - 1;
    return $more > 0
      ? sprintf('%s (%s) and %d more problems.', $first->message, $first->path, $more)
      : sprintf('%s (%s)', $first->message, $first->path);
  }

  /**
   * Returns the start of a body as safe, short text for a message.
   */
  private function beginning(string $body): string {
    $clean = preg_replace('/\s+/', ' ', substr($body, 0, 80)) ?? '';
    return preg_replace('/[^\x20-\x7E]/', '?', $clean) ?? '';
  }

}
