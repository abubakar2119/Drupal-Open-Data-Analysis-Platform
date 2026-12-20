<?php

declare(strict_types=1);

namespace Drupal\oda_core\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Refuses page numbers too large for a pager to handle.
 *
 * A Views pager takes the page number from the address (`?page=`) and
 * multiplies it by the page size to find where to start. A number too large
 * for PHP's integers, such as 99999999999999999999, is turned into a float by
 * that multiplication. Views then fails with a type error and an HTTP 500
 * page. The problem is in Drupal core, so it is handled here, before Views
 * sees the number: a page beyond MAX_PAGE is answered as a page that does not
 * exist.
 *
 * A page number above a million is not a page anyone visits, so the limit is
 * far above any real use. Negative and non-numeric values are left alone,
 * because Views already treats them as the first page.
 */
final class PageNumberGuard implements EventSubscriberInterface {

  /**
   * The largest page number that is answered.
   */
  public const MAX_PAGE = 1000000;

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Before routing (priority 32), so no route or view sees the value.
    return [KernelEvents::REQUEST => ['refuseUnusablePage', 300]];
  }

  /**
   * Refuses a page number that is too large.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The request.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   If the page number is above MAX_PAGE.
   */
  public function refuseUnusablePage(RequestEvent $event): void {
    if (!$event->isMainRequest()) {
      return;
    }

    $page = $event->getRequest()->query->get('page');
    if (!is_string($page) || !is_numeric($page)) {
      return;
    }

    if ((float) $page > self::MAX_PAGE) {
      throw new NotFoundHttpException('There is no such page.');
    }
  }

}
