<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Unit;

use Drupal\oda_core\EventSubscriber\PageNumberGuard;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Tests that page numbers too large for a pager are refused before Views.
 *
 * The page number that broke the table page on 2026-12-20 was
 * 99999999999999999999, which is larger than PHP's integers. Page numbers that
 * are ordinary, or that Views already handles, must keep working as before.
 */
#[Group('oda_core')]
class PageNumberGuardTest extends UnitTestCase {

  /**
   * Makes the request event Symfony would send for a request.
   *
   * @param string $query
   *   The query string, without the question mark.
   * @param int $type
   *   Main request, or a sub-request.
   */
  private static function eventFor(string $query, int $type = HttpKernelInterface::MAIN_REQUEST): RequestEvent {
    $kernel = new class implements HttpKernelInterface {

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        return new Response();
      }

    };

    return new RequestEvent($kernel, Request::create('/oda/poc/table?' . $query), $type);
  }

  /**
   * Page numbers that must be refused.
   *
   * @return array<string, array{string}>
   *   The query strings.
   */
  public static function refused(): array {
    return [
      'a number beyond PHP integers' => ['page=99999999999999999999'],
      'just above the limit' => ['page=1000001'],
      'a very large page' => ['page=9999999999'],
      'a decimal above the limit' => ['page=1000000.5'],
    ];
  }

  /**
   * Tests that a page number above the limit is answered as not found.
   */
  #[DataProvider('refused')]
  public function testPageAboveTheLimitIsNotFound(string $query): void {
    $this->expectException(NotFoundHttpException::class);
    (new PageNumberGuard())->refuseUnusablePage(self::eventFor($query));
  }

  /**
   * Page numbers that must keep working, as they did before the guard.
   *
   * @return array<string, array{string}>
   *   The query strings.
   */
  public static function allowed(): array {
    return [
      'the first page' => ['page=0'],
      'an ordinary page' => ['page=2'],
      'the limit itself' => ['page=1000000'],
      'a negative page, which Views treats as the first' => ['page=-1'],
      'a word, which Views treats as the first' => ['page=abc'],
      'no page at all' => [''],
      'other parameters only' => ['area[]=8&indicator=2'],
    ];
  }

  /**
   * Tests that ordinary page numbers pass through untouched.
   */
  #[DataProvider('allowed')]
  public function testOrdinaryPagesPassThrough(string $query): void {
    (new PageNumberGuard())->refuseUnusablePage(self::eventFor($query));
    $this->addToAssertionCount(1);
  }

  /**
   * Tests that sub-requests are left to the main request.
   */
  public function testSubRequestsAreNotChecked(): void {
    (new PageNumberGuard())->refuseUnusablePage(self::eventFor('page=99999999999999999999', HttpKernelInterface::SUB_REQUEST));
    $this->addToAssertionCount(1);
  }

  /**
   * Tests that the subscriber runs before routing and Views.
   */
  public function testRunsBeforeRouting(): void {
    $events = PageNumberGuard::getSubscribedEvents();
    $this->assertArrayHasKey('kernel.request', $events);
    $handler = $events['kernel.request'];
    $this->assertIsArray($handler);
    $this->assertSame('refuseUnusablePage', $handler[0]);
    $this->assertIsInt($handler[1]);
    $this->assertGreaterThan(32, $handler[1], 'The router listens at priority 32.');
  }

}
