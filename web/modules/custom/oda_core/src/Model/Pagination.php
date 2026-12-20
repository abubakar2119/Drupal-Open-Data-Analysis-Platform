<?php

declare(strict_types=1);

namespace Drupal\oda_core\Model;

/**
 * Where one page sits in a result that is split over several pages.
 */
final readonly class Pagination {

  /**
   * Constructs the paging information.
   *
   * @param int $page
   *   The number of this page, starting at 1.
   * @param int $pages
   *   How many pages there are in total. 0 when the result is empty.
   * @param int $perPage
   *   How many records a full page holds.
   * @param int $total
   *   How many records there are in total, over all pages.
   */
  public function __construct(
    public int $page,
    public int $pages,
    public int $perPage,
    public int $total,
  ) {}

  /**
   * Tells whether another page follows this one.
   */
  public function hasNextPage(): bool {
    return $this->page < $this->pages;
  }

}
