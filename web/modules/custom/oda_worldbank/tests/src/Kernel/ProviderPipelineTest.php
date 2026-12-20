<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_worldbank\Support\FixtureTrait;
use Drupal\Tests\oda_worldbank\Support\MockHttpTrait;
use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_worldbank\Lookup\MetadataLookup;
use Drupal\oda_worldbank\Lookup\ReferenceMapper;
use Drupal\oda_worldbank\Metadata\MetadataAdapter;
use Drupal\oda_worldbank\WorldBank\Client;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;
use Drupal\oda_worldbank\WorldBank\Validator;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * Tests the World Bank provider as Drupal builds it, with answers made up.
 *
 * The real service container is used. Only the HTTP client is replaced, by one
 * that answers from a list and fails the test if it is asked for more.
 */
#[Group('oda_worldbank')]
#[RunTestsInSeparateProcesses]
class ProviderPipelineTest extends KernelTestBase {

  use FixtureTrait;
  use MockHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_worldbank'];

  /**
   * Makes the World Bank provider, answered from the given list.
   *
   * @param array<mixed> $queue
   *   Responses, or exceptions to throw.
   */
  private function provider(array $queue = []): DataProviderInterface {
    // Replace the client before anything that depends on it is created.
    $this->container->set('http_client', $this->mockClient($queue));
    $provider = $this->container->get('plugin.manager.oda_data_provider')->createInstance('worldbank');
    $this->assertInstanceOf(DataProviderInterface::class, $provider);
    return $provider;
  }

  /**
   * Tests that a service is registered and is of the expected class.
   *
   * @param string $id
   *   The service ID.
   * @param class-string $class
   *   The class or interface the service must have.
   */
  #[DataProvider('services')]
  public function testServicesAreRegistered(string $id, string $class): void {
    $this->container->set('http_client', $this->mockClient());

    $this->assertInstanceOf($class, $this->container->get($id));
  }

  /**
   * Provides the services of the module and what each must be.
   *
   * @return array<string, array{0: string, 1: class-string}>
   *   The service ID and its class.
   */
  public static function services(): array {
    return [
      'url builder' => ['oda_worldbank.url_builder', UrlBuilder::class],
      'validator' => ['oda_worldbank.validator', Validator::class],
      'normalizer' => ['oda_worldbank.normalizer', Normalizer::class],
      'client' => ['oda_worldbank.client', Client::class],
      'metadata lookup' => ['oda_worldbank.metadata_lookup', MetadataLookup::class],
      'reference mapper' => ['oda_worldbank.reference_mapper', ReferenceMapper::class],
      'metadata adapter' => ['oda_worldbank.metadata_adapter', MetadataAdapter::class],
      'logger' => ['logger.channel.oda_worldbank', LoggerInterface::class],
    ];
  }

  /**
   * Tests a full run: address, request, checking and normalizing.
   */
  public function testFetchesAndNormalizes(): void {
    $provider = $this->provider([self::jsonResponse(self::fixtureBody('observations-multi-country.json'))]);
    $request = DataRequest::observations(['NY.GDP.MKTP.CD'], ['BRA', 'IND'], '2019', '2022', 1, 100);

    $url = $provider->getRequestUrl($request);
    $result = $provider->normalize($provider->fetch($request));

    $sent = $this->mockHandler->getLastRequest();
    $this->assertSame($url, (string) $sent?->getUri(), 'The address that was shown is the address that was requested.');
    $this->assertSame('https://api.worldbank.org/v2/country/BRA;IND/indicator/NY.GDP.MKTP.CD?format=json&date=2019:2022&page=1&per_page=100', $url);
    $this->assertCount(8, $result->observations);
    $this->assertSame('The World Bank', $result->provenance->attribution);
    $this->assertSame($url, $result->provenance->url);
  }

  /**
   * Tests that all three kinds of data can be fetched.
   */
  public function testFetchesEveryKind(): void {
    $provider = $this->provider([
      self::jsonResponse(self::fixtureBody('areas-sample.json')),
      self::jsonResponse(self::fixtureBody('indicator-population.json')),
    ]);

    $areas = $provider->normalize($provider->fetch(DataRequest::areas(['ABW', 'AFE', 'AFG'])));
    $indicators = $provider->normalize($provider->fetch(DataRequest::indicators(['SP.POP.TOTL'])));

    $this->assertSame(['country', 'aggregate', 'country'], array_column($areas->areas, 'type'));
    $this->assertSame('Population, total', $indicators->indicators[0]['name']);
    $this->assertSame([DataKind::Observations, DataKind::Areas, DataKind::Indicators], $provider->getSupportedKinds());
  }

  /**
   * Tests that a request that is not acceptable sends nothing.
   */
  public function testRefusesAnInvalidRequestBeforeSendingAnything(): void {
    $provider = $this->provider([self::jsonResponse(self::fixtureBody('observations-single-country.json'))]);
    $request = DataRequest::observations(['SP.POP.TOTL'], ['bra/../etc']);

    foreach (['validateRequest', 'getRequestUrl', 'fetch'] as $method) {
      try {
        $provider->$method($request);
        $this->fail("$method must refuse the request.");
      }
      catch (InvalidRequestException $e) {
        $this->assertNotSame([], $e->problems);
      }
    }
    $this->assertNull($this->mockHandler->getLastRequest(), 'Nothing was sent.');
  }

  /**
   * Tests that an acceptable request passes validation.
   */
  public function testAcceptsValidRequest(): void {
    $provider = $this->provider();

    $provider->validateRequest(DataRequest::observations(['SP.POP.TOTL'], ['BRA']));

    $this->addToAssertionCount(1);
  }

  /**
   * Tests that the error sent with HTTP 200 is not turned into empty data.
   */
  public function testAnApiErrorIsNotAnEmptyResult(): void {
    $provider = $this->provider([self::jsonResponse(self::fixtureBody('error-invalid-value.json'))]);

    $this->expectException(InvalidResponseException::class);
    $this->expectExceptionMessage('The API reported error 120 (Invalid value)');
    $provider->fetch(DataRequest::observations(['NOT.A.REAL.CODE'], ['BRA']));
  }

  /**
   * Tests that a server fault is reported as a retryable transport failure.
   */
  public function testServerFaultIsRetryable(): void {
    $provider = $this->provider([new Response(502, [], '<html>Bad gateway</html>')]);

    try {
      $provider->fetch(DataRequest::observations(['SP.POP.TOTL'], ['BRA']));
      $this->fail('A server fault must not return data.');
    }
    catch (TransportException $e) {
      $this->assertSame(502, $e->statusCode);
      $this->assertTrue($e->isRetryable());
    }
  }

  /**
   * Tests that a valid empty result passes through as empty data.
   */
  public function testAnEmptyResultIsEmptyData(): void {
    $provider = $this->provider([self::jsonResponse(self::fixtureBody('observations-empty.json'))]);

    $result = $provider->normalize($provider->fetch(DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '1800')));

    $this->assertSame([], $result->observations);
    $this->assertSame(0, $result->pagination->total);
  }

  /**
   * Tests that a saved response can be replayed with no request at all.
   */
  public function testParsesSavedResponseWithoutTheNetwork(): void {
    $provider = $this->provider();

    $response = $provider->parseResponse(DataKind::Observations, self::fixtureBody('observations-forecast.json'), 'saved.json');
    $result = $provider->normalize($response);

    $this->assertNull($this->mockHandler->getLastRequest());
    $this->assertSame('saved.json', $result->provenance->url);
    $this->assertSame('F', $result->observations[0]['obs_status']);
  }

  /**
   * Tests that a saved response that is broken is refused the same way.
   */
  public function testRefusesBrokenSavedResponse(): void {
    $provider = $this->provider();

    $this->expectException(InvalidResponseException::class);
    $provider->parseResponse(DataKind::Observations, self::fixtureBody('malformed-truncated.json'), 'saved.json');
  }

  /**
   * Tests that results of several pages can be requested one after another.
   */
  public function testWalkingThroughPages(): void {
    $provider = $this->provider([
      self::jsonResponse(self::fixtureBody('observations-page-1-of-3.json')),
      self::jsonResponse(self::fixtureBody('observations-page-3-of-3.json')),
    ]);

    $first = $provider->normalize($provider->fetch(DataRequest::observations(['NY.GDP.MKTP.CD'], ['BRA'], NULL, NULL, 1, 2)));
    $this->assertTrue($first->pagination->hasNextPage());
    $this->assertStringContainsString('page=1&per_page=2', $first->provenance->url);

    // The answers are made up: the second one is the last page.
    $last = $provider->normalize($provider->fetch(DataRequest::observations(['NY.GDP.MKTP.CD'], ['BRA'], NULL, NULL, $first->pagination->page + 1, 2)));
    $this->assertStringContainsString('page=2&per_page=2', $last->provenance->url);
    $this->assertFalse($last->pagination->hasNextPage());
  }

}
