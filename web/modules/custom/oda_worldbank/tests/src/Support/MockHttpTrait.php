<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * Gives tests an HTTP client that answers from a list and never uses the net.
 *
 * With an empty list, any request fails the test: the mock handler throws when
 * it is asked for an answer it does not have. That is how "no request is made"
 * is checked.
 */
trait MockHttpTrait {

  /**
   * The mock handler of the last client made.
   */
  protected MockHandler $mockHandler;

  /**
   * Makes an HTTP client that returns the given answers, in order.
   *
   * @param array<mixed> $queue
   *   Responses, or exceptions to throw.
   */
  protected function mockClient(array $queue = []): Client {
    $this->mockHandler = new MockHandler($queue);
    return new Client(['handler' => HandlerStack::create($this->mockHandler)]);
  }

  /**
   * Makes a JSON response from a fixture.
   */
  protected static function jsonResponse(string $body, int $status = 200): Response {
    return new Response($status, ['Content-Type' => 'application/json;charset=utf-8'], $body);
  }

}
