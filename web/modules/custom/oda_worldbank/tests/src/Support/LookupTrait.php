<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Support;

use Drupal\oda_core\Model\DataKind;
use Drupal\oda_worldbank\Lookup\AreaDirectory;
use Drupal\oda_worldbank\Lookup\LookupDiagnostics;
use Drupal\oda_worldbank\Lookup\MetadataLookup;
use Drupal\oda_worldbank\WorldBank\Client;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;
use Drupal\oda_worldbank\WorldBank\Validator;

/**
 * Builds the lookup from the real classes, answered from a list.
 *
 * Only the HTTP client is made up. Everything else is the code that runs on a
 * site, so these tests check how the parts work together. They cannot reach
 * the internet: a request the list has no answer for makes the handler throw.
 */
trait LookupTrait {

  use FixtureTrait;
  use MockHttpTrait;

  /**
   * Builds the lookup, answered from the given list.
   *
   * @param array<mixed> $queue
   *   Responses, or exceptions to throw.
   */
  protected function lookup(array $queue = []): MetadataLookup {
    $client = new Client($this->mockClient($queue), new Validator(), new FixedTime(), new CollectingLogger());
    return new MetadataLookup(new UrlBuilder(), $client, new Normalizer());
  }

  /**
   * Builds the areas directory from a saved areas response, without a request.
   */
  protected static function directoryFrom(string $fixture): AreaDirectory {
    $response = self::rawResponse($fixture, DataKind::Areas);
    $areas = (new Normalizer())->areaMetadata($response);
    return new AreaDirectory($areas, new LookupDiagnostics(NULL, 0, count($areas), count($areas), [], []));
  }

  /**
   * Returns how many answers are left in the list of the last lookup.
   *
   * A lookup that sent fewer requests than it had answers for leaves some.
   */
  protected function answersLeft(): int {
    return $this->mockHandler->count();
  }

}
