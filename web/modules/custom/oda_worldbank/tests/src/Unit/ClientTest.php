<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\oda_worldbank\Support\CollectingLogger;
use Drupal\Tests\oda_worldbank\Support\FixedTime;
use Drupal\Tests\oda_worldbank\Support\FixtureTrait;
use Drupal\Tests\oda_worldbank\Support\MockHttpTrait;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_worldbank\WorldBank\Client;
use Drupal\oda_worldbank\WorldBank\Validator;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\StreamInterface;

/**
 * Tests the HTTP client with answers made up by the test.
 *
 * Every request goes to a mock handler that answers from a list. A request that
 * the list has no answer for makes the handler throw, so nothing in this class
 * can reach the internet.
 */
#[Group('oda_worldbank')]
class ClientTest extends UnitTestCase {

  use FixtureTrait;
  use MockHttpTrait;

  /**
   * The address used by most tests.
   */
  private const URL = 'https://api.worldbank.org/v2/country/BRA/indicator/SP.POP.TOTL?format=json&page=1';

  /**
   * Collects what the client logs.
   */
  private CollectingLogger $logger;

  /**
   * Builds a client that is answered from the given list.
   *
   * @param array<mixed> $queue
   *   Responses, or exceptions to throw.
   */
  private function client(array $queue = []): Client {
    $this->logger = new CollectingLogger();
    return new Client($this->mockClient($queue), new Validator(), new FixedTime(), $this->logger);
  }

  /**
   * Tests a normal successful request.
   */
  public function testReturnsCheckedResponse(): void {
    $client = $this->client([self::jsonResponse(self::fixtureBody('observations-single-country.json'))]);

    $response = $client->request(self::URL, DataKind::Observations);

    $this->assertSame(DataKind::Observations, $response->kind);
    $this->assertSame(self::URL, $response->url);
    $this->assertSame(200, $response->statusCode);
    $this->assertSame(FixedTime::NOW, $response->fetchedAt);
    $this->assertSame(self::fixtureDecoded('observations-single-country.json'), $response->payload);
    $this->assertTrue($response->validation->isValid());
    $this->assertSame([], $this->logger->records, 'A good response is not logged as a problem.');
  }

  /**
   * Tests how the request is sent: address, headers and time limits.
   */
  public function testSendsTheRequestWithSafeSettings(): void {
    $client = $this->client([self::jsonResponse(self::fixtureBody('observations-single-country.json'))]);

    $client->request(self::URL, DataKind::Observations);

    $sent = $this->mockHandler->getLastRequest();
    $this->assertNotNull($sent);
    $this->assertSame('GET', $sent->getMethod());
    $this->assertSame(self::URL, (string) $sent->getUri());
    $this->assertSame('application/json', $sent->getHeaderLine('Accept'));
    $this->assertSame(Client::USER_AGENT, $sent->getHeaderLine('User-Agent'));

    $options = $this->mockHandler->getLastOptions();
    $this->assertSame(Client::CONNECT_TIMEOUT, $options['connect_timeout']);
    $this->assertSame(Client::TIMEOUT, $options['timeout']);
    $this->assertFalse($options['http_errors'], 'HTTP errors are handled by the client, which explains them.');
    $this->assertSame(['https'], $options['allow_redirects']['protocols']);
    $this->assertLessThanOrEqual(2, $options['allow_redirects']['max']);
  }

  /**
   * Tests that the time limits are sensible.
   *
   * @param float $connect
   *   The time allowed to open the connection.
   * @param float $total
   *   The time allowed for the whole request.
   */
  #[DataProvider('timeLimits')]
  public function testTimeLimitsAreSensible(float $connect, float $total): void {
    $this->assertGreaterThan(0, $connect);
    $this->assertLessThanOrEqual(30, $connect);
    $this->assertGreaterThanOrEqual(70, $total, 'The API took up to 67 seconds when measured.');
    $this->assertLessThanOrEqual(300, $total);
  }

  /**
   * Provides the limits the client really uses.
   *
   * They come through a provider so that they are read as values at run time.
   * A change of the constants is then judged by the test, not by the analyser.
   *
   * @return array<string, array{0: float, 1: float}>
   *   The connect and total time limits.
   */
  public static function timeLimits(): array {
    return ['the client' => [Client::CONNECT_TIMEOUT, Client::TIMEOUT]];
  }

  /**
   * Tests that the name sent to the API holds nothing about the site.
   */
  public function testUserAgentIsGeneric(): void {
    $this->assertStringNotContainsString('@', Client::USER_AGENT);
    $this->assertStringNotContainsString('localhost', Client::USER_AGENT);
    $this->assertStringNotContainsString('ddev', strtolower(Client::USER_AGENT));
  }

  /**
   * Tests that HTTP errors are reported with their status and whether to retry.
   *
   * @param int $status
   *   The HTTP status the API answers with.
   * @param bool $retryable
   *   Whether trying again could help.
   */
  #[DataProvider('httpErrors')]
  public function testReportsHttpErrors(int $status, bool $retryable): void {
    // The body is a web page and must not be read as data.
    $client = $this->client([new Response($status, ['Content-Type' => 'text/html'], '<html><body>Error</body></html>')]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('An HTTP error must not return data.');
    }
    catch (TransportException $e) {
      $this->assertSame($status, $e->statusCode);
      $this->assertSame($retryable, $e->isRetryable());
      $this->assertStringContainsString("HTTP $status", $e->getMessage());
    }
    $this->assertCount(1, $this->logger->records);
    $this->assertSame('warning', $this->logger->records[0]['level']);
  }

  /**
   * Provides HTTP statuses and whether they are worth retrying.
   *
   * @return array<string, array{0: int, 1: bool}>
   *   The cases.
   */
  public static function httpErrors(): array {
    return [
      '502 bad gateway, seen from this API' => [502, TRUE],
      '503 unavailable' => [503, TRUE],
      '504 gateway timeout' => [504, TRUE],
      '500 server error' => [500, TRUE],
      '429 too many requests' => [429, TRUE],
      '400 bad request' => [400, FALSE],
      '401 unauthorized' => [401, FALSE],
      '403 forbidden' => [403, FALSE],
      '404 not found' => [404, FALSE],
      '204 no content' => [204, FALSE],
    ];
  }

  /**
   * Tests that failures to reach the API are reported as worth retrying.
   *
   * @param \Throwable $exception
   *   What the HTTP client throws.
   * @param string $mentions
   *   Text the message must contain.
   */
  #[DataProvider('networkFailures')]
  public function testReportsFailuresToReachTheApi(\Throwable $exception, string $mentions): void {
    $client = $this->client([$exception]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('A failed connection must not return data.');
    }
    catch (TransportException $e) {
      $this->assertNull($e->statusCode);
      $this->assertTrue($e->isRetryable());
      $this->assertStringContainsString('could not be reached', $e->getMessage());
      $this->assertStringContainsString($mentions, $e->getMessage());
      $this->assertSame($exception, $e->getPrevious());
    }
    $this->assertCount(1, $this->logger->records);
  }

  /**
   * Provides network failures, as the HTTP client reports them.
   *
   * @return array<string, array{0: \Throwable, 1: string}>
   *   The cases.
   */
  public static function networkFailures(): array {
    $request = new Request('GET', self::URL);
    return [
      'a host that cannot be found' => [
        new ConnectException('cURL error 6: Could not resolve host', $request),
        'Could not resolve host',
      ],
      'no connection within the connect limit' => [
        new ConnectTimeoutException('cURL error 28: Connection timed out after 10001 milliseconds', $request),
        'Connection timed out',
      ],
      'no answer within the time limit' => [
        new NetworkTimeoutException('cURL error 28: Operation timed out after 90001 milliseconds with 0 bytes received', $request),
        'Operation timed out',
      ],
      'a connection that broke' => [new NetworkException('cURL error 56: Recv failure', $request), 'Recv failure'],
    ];
  }

  /**
   * Tests that an answer that was cut short is reported as worth retrying.
   */
  public function testReportsAnAnswerThatWasCutShort(): void {
    $request = new Request('GET', self::URL);
    $client = $this->client([new ResponseTimeoutException('Operation timed out while reading the body', $request, new Response(200))]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('A cut-short answer must not return data.');
    }
    catch (TransportException $e) {
      $this->assertTrue($e->isRetryable());
      $this->assertStringContainsString('cut short', $e->getMessage());
    }
  }

  /**
   * Tests that failures that are not understood are not advised to be retried.
   *
   * @param \Throwable $exception
   *   What the HTTP client throws.
   */
  #[DataProvider('unknownFailures')]
  public function testOtherClientErrorsAreNotRetryable(\Throwable $exception): void {
    $client = $this->client([$exception]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('A failed request must not return data.');
    }
    catch (TransportException $e) {
      $this->assertFalse($e->isRetryable());
      $this->assertStringContainsString('failed', $e->getMessage());
    }
  }

  /**
   * Provides failures that carry no useful hint.
   *
   * @return array<string, array{0: \Throwable}>
   *   The cases.
   */
  public static function unknownFailures(): array {
    $request = new Request('GET', self::URL);
    return [
      'a general transfer error' => [new TransferException('Something else went wrong', $request)],
      'a request that could not be completed' => [new RequestException('Error completing request', $request)],
    ];
  }

  /**
   * Tests that a redirect to an address that is not HTTPS is refused.
   */
  public function testRefusesRedirectAwayFromHttps(): void {
    $client = $this->client([new Response(302, ['Location' => 'http://evil.example/data'])]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('The redirect must not be followed.');
    }
    catch (TransportException $e) {
      $this->assertFalse($e->isRetryable(), 'The API did answer. Asking again gives the same answer.');
      $this->assertSame(302, $e->statusCode);
    }
    $this->assertSame('api.worldbank.org', $this->mockHandler->getLastRequest()?->getUri()->getHost(), 'The other address was never requested.');
  }

  /**
   * Tests that a 200 response that is not JSON is refused with a clear reason.
   */
  public function testRefusesPageThatIsNotJson(): void {
    $client = $this->client([new Response(200, ['Content-Type' => 'text/html'], "<!DOCTYPE html>\n<html><head><title>Just a moment...</title></head></html>")]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('A page that is not JSON must not return data.');
    }
    catch (InvalidResponseException $e) {
      $this->assertStringContainsString('not valid JSON', $e->getMessage());
      $this->assertStringContainsString('<!DOCTYPE html> <html><head>', $e->getMessage(), 'The start of the body helps to tell what was sent.');
      $this->assertNull($e->validation);
      $this->assertFalse($e->isRetryable());
      $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
    }
  }

  /**
   * Tests that JSON that stops in the middle is refused.
   */
  public function testRefusesTruncatedJson(): void {
    $client = $this->client([self::jsonResponse(self::fixtureBody('malformed-truncated.json'))]);

    $this->expectException(InvalidResponseException::class);
    $this->expectExceptionMessage('not valid JSON');
    $client->request(self::URL, DataKind::Observations);
  }

  /**
   * Tests that an empty body is refused and is not read as "no data".
   */
  public function testRefusesAnEmptyBody(): void {
    foreach (['', "  \n"] as $body) {
      $client = $this->client([new Response(200, [], $body)]);
      try {
        $client->request(self::URL, DataKind::Observations);
        $this->fail('An empty body must not return data.');
      }
      catch (InvalidResponseException $e) {
        $this->assertStringContainsString('empty', $e->getMessage());
      }
    }
  }

  /**
   * Tests that the error sent inside a successful HTTP response is detected.
   */
  public function testDetectsAnApiErrorSentWithStatus200(): void {
    $client = $this->client([self::jsonResponse(self::fixtureBody('error-invalid-value.json'), 200)]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('An error payload must not be turned into an empty result.');
    }
    catch (InvalidResponseException $e) {
      $this->assertStringContainsString('The API reported error 120 (Invalid value)', $e->getMessage());
      $this->assertNotNull($e->validation);
      $this->assertFalse($e->validation->isValid());
      $this->assertFalse($e->isRetryable());
    }
    $this->assertCount(1, $this->logger->records);
    $this->assertStringContainsString(self::URL, $this->logger->records[0]['context']['@url']);
  }

  /**
   * Tests that an empty but valid result is data, and not a failure.
   */
  public function testValidEmptyResultIsNotAnError(): void {
    $client = $this->client([self::jsonResponse(self::fixtureBody('observations-empty.json'))]);

    $response = $client->request(self::URL, DataKind::Observations);

    $this->assertTrue($response->validation->isValid());
    $this->assertSame(0, $response->payload[0]['total']);
    $this->assertNull($response->payload[1]);
  }

  /**
   * Tests that a response that is not in the documented structure is refused.
   */
  public function testRefusesAnUnexpectedStructure(): void {
    $client = $this->client([self::jsonResponse('{"unexpected":"object"}')]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('An unexpected structure must not return data.');
    }
    catch (InvalidResponseException $e) {
      $this->assertStringContainsString('not a paging header followed by a list of records', $e->getMessage());
      $this->assertNotNull($e->validation);
    }
  }

  /**
   * Tests that the message says how many problems there were.
   */
  public function testTheMessageCountsTheProblems(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $decoded[1][0]['date'] = 'x';
    $decoded[1][1]['date'] = 'y';
    $decoded[1][2]['date'] = 'z';
    $client = $this->client([self::jsonResponse(json_encode($decoded, JSON_THROW_ON_ERROR))]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('Broken records must not return data.');
    }
    catch (InvalidResponseException $e) {
      $this->assertStringContainsString('and 2 more problems', $e->getMessage());
      $this->assertSame(3, $e->validation?->countErrors());
    }
  }

  /**
   * Tests that a response that is far too large is refused unread.
   */
  public function testRefusesAnOversizedBody(): void {
    $stream = $this->createStub(StreamInterface::class);
    $stream->method('getSize')->willReturn(Client::MAX_BODY_BYTES + 1);
    $stream->method('__toString')->willThrowException(new \LogicException('The body must not be read.'));
    $client = $this->client([new Response(200, [], $stream)]);

    $this->expectException(TransportException::class);
    $this->expectExceptionMessage('more than the');
    $client->request(self::URL, DataKind::Observations);
  }

  /**
   * Tests that nothing is sent to an address outside the World Bank API.
   *
   * @param string $url
   *   An address that is not an address built for the API.
   */
  #[DataProvider('foreignAddresses')]
  public function testNeverSendsToAnotherAddress(string $url): void {
    $client = $this->client([self::jsonResponse(self::fixtureBody('observations-single-country.json'))]);

    try {
      $client->request($url, DataKind::Observations);
      $this->fail('A foreign address must be refused.');
    }
    catch (InvalidRequestException) {
      $this->assertNull($this->mockHandler->getLastRequest(), 'No request was made.');
    }
  }

  /**
   * Provides addresses that must never be requested.
   *
   * @return array<string, array{0: string}>
   *   The cases.
   */
  public static function foreignAddresses(): array {
    return [
      'another host' => ['https://evil.example/v2/country/BRA'],
      'the host as a prefix of another' => ['https://api.worldbank.org.evil.example/v2/country'],
      'the host inside a user name' => ['https://api.worldbank.org@evil.example/v2/country'],
      'plain http' => ['http://api.worldbank.org/v2/country/BRA'],
      'another version of the API' => ['https://api.worldbank.org/v1/country/BRA'],
      'no path after the version' => ['https://api.worldbank.org/v2'],
      'a local file' => ['file:///etc/passwd'],
      'an internal address' => ['http://169.254.169.254/latest/meta-data'],
      'nothing' => [''],
    ];
  }

  /**
   * Tests that the client never retries by itself.
   *
   * It is given a failure followed by a success. A client that retried would
   * use up both answers and succeed.
   */
  public function testDoesNotRetryByItself(): void {
    $client = $this->client([
      new Response(502, [], '<html>Bad gateway</html>'),
      self::jsonResponse(self::fixtureBody('observations-single-country.json')),
    ]);

    try {
      $client->request(self::URL, DataKind::Observations);
      $this->fail('The first failure must be reported.');
    }
    catch (TransportException $e) {
      $this->assertTrue($e->isRetryable());
    }
    $this->assertCount(1, $this->mockHandler, 'The second answer was not used: no automatic retry.');
  }

  /**
   * Tests parse() on its own, as used to replay saved responses.
   */
  public function testParsesSavedBodyWithoutTheNetwork(): void {
    $client = $this->client([]);

    $response = $client->parse(self::fixtureBody('areas-sample.json'), '/saved/areas.json', DataKind::Areas);

    $this->assertSame('/saved/areas.json', $response->url);
    $this->assertSame(200, $response->statusCode);
    $this->assertSame(0.0, $response->elapsed);
    $this->assertSame(FixedTime::NOW, $response->fetchedAt);
    $this->assertNull($this->mockHandler->getLastRequest(), 'No request was made.');
  }

  /**
   * Tests that a body is checked as the kind it is said to be.
   */
  public function testParseChecksTheKind(): void {
    $client = $this->client([]);

    $this->expectException(InvalidResponseException::class);
    $client->parse(self::fixtureBody('observations-single-country.json'), 'x', DataKind::Areas);
  }

  /**
   * Tests that the oversize limit is above what the API served in testing.
   *
   * @param int $limit
   *   The largest body the client accepts, in bytes.
   */
  #[DataProvider('bodyLimits')]
  public function testBodyLimitIsAboveWhatWasSeen(int $limit): void {
    // A page of 20,000 records measured about 1.3 MB.
    $this->assertGreaterThan(5 * 1024 * 1024, $limit);
  }

  /**
   * Provides the body limit the client really uses.
   *
   * @return array<string, array{0: int}>
   *   The limit.
   */
  public static function bodyLimits(): array {
    return ['the client' => [Client::MAX_BODY_BYTES]];
  }

}
