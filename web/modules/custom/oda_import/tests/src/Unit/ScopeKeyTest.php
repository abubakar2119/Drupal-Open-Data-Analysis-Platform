<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Plan\ObservationScope;
use Drupal\oda_import\Plan\PlanStatus;
use Drupal\oda_import\Run\ScopeKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the name of the work a plan covers.
 *
 * Two imports of the same work must not run at once, and two imports of
 * different work must. That rests on this name, so it is tested from both
 * sides: what must not change it, and what must.
 */
#[Group('oda_import')]
class ScopeKeyTest extends UnitTestCase {

  /**
   * Builds a plan from its requests, with nothing else that could matter.
   *
   * @param list<\Drupal\oda_core\Model\DataRequest> $requests
   *   The requests of the plan.
   * @param string $provider
   *   The provider's ID.
   */
  private static function plan(array $requests, string $provider = 'stub'): ImportPlan {
    return new ImportPlan(
      $provider,
      DataRequest::observations(['SP.POP.TOTL'], ['BRA'], '2022'),
      PlanStatus::Ready,
      FALSE,
      [],
      [],
      $requests,
      new ObservationScope(1, 1, FALSE, '2022', '2022', 1, count($requests), 1),
      new MetadataDescription($provider),
    );
  }

  /**
   * Returns the usual request, which the others vary.
   *
   * @param list<string> $indicators
   *   The indicators.
   * @param list<string> $areas
   *   The areas.
   * @param string|null $from
   *   The first period.
   * @param string|null $to
   *   The last period.
   * @param int $page
   *   The page.
   * @param int|null $perPage
   *   The page size.
   * @param array<string, string|int> $options
   *   The provider's options.
   */
  private static function request(array $indicators = ['SP.POP.TOTL'], array $areas = ['BRA', 'IND'], ?string $from = '2020', ?string $to = '2022', int $page = 1, ?int $perPage = NULL, array $options = []): DataRequest {
    return DataRequest::observations($indicators, $areas, $from, $to, $page, $perPage, $options);
  }

  /**
   * Tests that the name is a full SHA-256 digest.
   */
  public function testNameIsFullDigest(): void {
    $key = ScopeKey::of(self::plan([self::request()]));

    $this->assertSame(ScopeKey::LENGTH, strlen($key));
    $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
  }

  /**
   * Tests that the same plan always has the same name.
   */
  public function testSamePlanHasTheSameName(): void {
    $this->assertSame(
      ScopeKey::of(self::plan([self::request()])),
      ScopeKey::of(self::plan([self::request()])),
    );
  }

  /**
   * Changes that must NOT change the name, because the work is the same.
   *
   * @return array<string, array{\Drupal\oda_core\Model\DataRequest}>
   *   A request that covers the same work as the usual one.
   */
  public static function sameWork(): array {
    return [
      'areas in another order' => [self::request(areas: ['IND', 'BRA'])],
      'a later page of the same request' => [self::request(page: 4)],
      'another page size' => [self::request(perPage: 500)],
      'a page and a page size together' => [self::request(page: 2, perPage: 50)],
    ];
  }

  /**
   * Tests that what does not change the work does not change the name.
   */
  #[DataProvider('sameWork')]
  public function testNameIgnoresWhatDoesNotChangeTheWork(DataRequest $request): void {
    $this->assertSame(
      ScopeKey::of(self::plan([self::request()])),
      ScopeKey::of(self::plan([$request])),
    );
  }

  /**
   * Changes that MUST change the name, because the work is different.
   *
   * @return array<string, array{\Drupal\oda_core\Model\DataRequest}>
   *   A request that covers different work from the usual one.
   */
  public static function otherWork(): array {
    return [
      'another indicator' => [self::request(indicators: ['NY.GDP.MKTP.CD'])],
      'one indicator more' => [self::request(indicators: ['SP.POP.TOTL', 'NY.GDP.MKTP.CD'])],
      'another area' => [self::request(areas: ['BRA', 'CHN'])],
      'one area fewer' => [self::request(areas: ['BRA'])],
      'one area more' => [self::request(areas: ['BRA', 'IND', 'CHN'])],
      'a first period that differs' => [self::request(from: '2019')],
      'a last period that differs' => [self::request(to: '2023')],
      'no period at all' => [self::request(from: NULL, to: NULL)],
      'an option' => [self::request(options: ['source' => 2])],
      'the same area by another name' => [self::request(areas: ['BR', 'IND'])],
    ];
  }

  /**
   * Tests that anything that changes the work changes the name.
   */
  #[DataProvider('otherWork')]
  public function testNameSeparatesDifferentWork(DataRequest $request): void {
    $this->assertNotSame(
      ScopeKey::of(self::plan([self::request()])),
      ScopeKey::of(self::plan([$request])),
    );
  }

  /**
   * Tests that the provider is part of the name.
   */
  public function testProviderIsPartOfTheName(): void {
    $this->assertNotSame(
      ScopeKey::of(self::plan([self::request()], 'one')),
      ScopeKey::of(self::plan([self::request()], 'two')),
      'The same codes at two sources are two imports.',
    );
  }

  /**
   * Tests that the order of the requests does not change the name.
   */
  public function testOrderOfRequestsDoesNotMatter(): void {
    $a = self::request(['SP.POP.TOTL']);
    $b = self::request(['NY.GDP.MKTP.CD']);

    $this->assertSame(
      ScopeKey::of(self::plan([$a, $b])),
      ScopeKey::of(self::plan([$b, $a])),
    );
  }

  /**
   * Tests that every request counts, not only the first.
   */
  public function testEveryRequestIsPartOfTheName(): void {
    $one = ScopeKey::of(self::plan([self::request(['SP.POP.TOTL'])]));
    $two = ScopeKey::of(self::plan([self::request(['SP.POP.TOTL']), self::request(['NY.GDP.MKTP.CD'])]));
    $other = ScopeKey::of(self::plan([self::request(['SP.POP.TOTL']), self::request(['SE.XPD.TOTL.GD.ZS'])]));

    $this->assertNotSame($one, $two, 'A second request is more work.');
    $this->assertNotSame($two, $other, 'Which second request it is matters.');
  }

  /**
   * Tests that the options are compared by name and not by the order given.
   */
  public function testOptionsAreComparedByNameNotOrder(): void {
    $this->assertSame(
      ScopeKey::of(self::plan([self::request(options: ['source' => 2, 'frequency' => 'Y'])])),
      ScopeKey::of(self::plan([self::request(options: ['frequency' => 'Y', 'source' => 2])])),
    );
  }

  /**
   * Tests that text which only looks alike does not collide.
   *
   * Joining codes with a separator would make "A,B" and "A" plus "B" the same.
   * The name is made from structured data, so they differ.
   */
  public function testCodesThatLookAlikeWhenJoinedDoNotCollide(): void {
    $this->assertNotSame(
      ScopeKey::of(self::plan([self::request(areas: ['BRA,IND'])])),
      ScopeKey::of(self::plan([self::request(areas: ['BRA', 'IND'])])),
    );
    $this->assertNotSame(
      ScopeKey::of(self::plan([self::request(['A', 'B'], ['X'])])),
      ScopeKey::of(self::plan([self::request(['A'], ['B', 'X'])])),
      'Moving a code from one list to the other is different work.',
    );
  }

}
