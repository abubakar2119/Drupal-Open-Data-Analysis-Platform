<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Support;

use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_worldbank\WorldBank\Validator;

/**
 * Reads the saved World Bank responses in tests/fixtures.
 *
 * Tests must use these files and never the live API.
 */
trait FixtureTrait {

  /**
   * Returns the path of a fixture.
   */
  protected static function fixturePath(string $name): string {
    return dirname(__DIR__, 2) . '/fixtures/' . $name;
  }

  /**
   * Returns the raw text of a fixture, exactly as saved.
   */
  protected static function fixtureBody(string $name): string {
    $body = file_get_contents(self::fixturePath($name));
    if ($body === FALSE) {
      throw new \RuntimeException("Fixture $name cannot be read.");
    }
    return $body;
  }

  /**
   * Returns a fixture decoded from JSON.
   */
  protected static function fixtureDecoded(string $name): mixed {
    return json_decode(self::fixtureBody($name), TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Builds the response object the normalizer receives, from a fixture.
   *
   * The fixture must pass validation, as it would in real use.
   *
   * @param string $fixture
   *   The file name in tests/fixtures.
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   The kind of data the fixture holds.
   * @param int $fetchedAt
   *   The time the response is said to have been received.
   */
  protected static function rawResponse(string $fixture, DataKind $kind, int $fetchedAt = FixedTime::NOW): RawResponse {
    return self::rawResponseFrom(self::fixtureDecoded($fixture), $kind, $fetchedAt);
  }

  /**
   * Builds a validated response object from already decoded data.
   *
   * @param mixed $decoded
   *   The decoded body.
   * @param \Drupal\oda_core\Model\DataKind $kind
   *   The kind of data the body holds.
   * @param int $fetchedAt
   *   The time the response is said to have been received.
   */
  protected static function rawResponseFrom(mixed $decoded, DataKind $kind, int $fetchedAt = FixedTime::NOW): RawResponse {
    $validation = (new Validator())->validate($decoded, $kind);
    if (!$validation->isValid()) {
      throw new \LogicException('The data does not pass validation: ' . $validation->getErrors()[0]);
    }
    return new RawResponse($kind, 'fixture://test', 200, $decoded, $fetchedAt, 0.0, $validation);
  }

}
