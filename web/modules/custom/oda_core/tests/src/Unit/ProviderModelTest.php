<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\IssueSeverity;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\Pagination;
use Drupal\oda_core\Model\Provenance;
use Drupal\oda_core\Model\ValidationResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the small value objects and exceptions that every provider shares.
 */
#[Group('oda_core')]
class ProviderModelTest extends UnitTestCase {

  /**
   * Tests that the named constructors of a request set what they should.
   */
  public function testRequestConstructors(): void {
    $observations = DataRequest::observations(['A.B'], ['BRA'], '2020', '2021', 2, 10, ['source' => 2]);
    $this->assertSame(DataKind::Observations, $observations->kind);
    $this->assertSame(['BRA'], $observations->areas);
    $this->assertSame(['A.B'], $observations->indicators);
    $this->assertSame(['2020', '2021', 2, 10], [
      $observations->periodFrom,
      $observations->periodTo,
      $observations->page,
      $observations->perPage,
    ]);
    $this->assertSame(['source' => 2], $observations->options);

    $areas = DataRequest::areas(['BRA']);
    $this->assertSame(DataKind::Areas, $areas->kind);
    $this->assertSame([], $areas->indicators);
    $this->assertSame(1, $areas->page);
    $this->assertNull($areas->perPage);

    $indicators = DataRequest::indicators(['A.B']);
    $this->assertSame(DataKind::Indicators, $indicators->kind);
    $this->assertSame([], $indicators->areas);
  }

  /**
   * Tests that a request cannot be changed after it was made.
   */
  public function testRequestIsReadOnly(): void {
    $request = DataRequest::areas();

    // Reflection is used because a plain assignment would not even be allowed
    // to be written. This is the attempt that code from outside could make.
    $this->expectException(\Error::class);
    (new \ReflectionProperty($request, 'page'))->setValue($request, 5);
  }

  /**
   * Tests the three kinds of data.
   */
  #[DataProvider('kinds')]
  public function testKinds(string $value, DataKind $kind): void {
    $this->assertSame($kind, DataKind::from($value));
    $this->assertSame($value, $kind->value);
  }

  /**
   * Provides each kind with its text form.
   *
   * @return array<string, array{0: string, 1: \Drupal\oda_core\Model\DataKind}>
   *   The text and the kind.
   */
  public static function kinds(): array {
    return [
      'observations' => ['observations', DataKind::Observations],
      'areas' => ['areas', DataKind::Areas],
      'indicators' => ['indicators', DataKind::Indicators],
    ];
  }

  /**
   * Tests that every kind is covered by the provider above.
   */
  public function testEveryKindIsListed(): void {
    $listed = array_map(static fn (array $row): DataKind => $row[1], self::kinds());
    $this->assertEqualsCanonicalizing(DataKind::cases(), array_values($listed));
  }

  /**
   * Tests that text which is not exactly a kind is refused.
   *
   * @param string $value
   *   The text.
   */
  #[DataProvider('unknownKinds')]
  public function testUnknownKindsAreRefused(string $value): void {
    $this->assertNull(DataKind::tryFrom($value));
  }

  /**
   * Provides text that is not a kind.
   *
   * @return array<string, array{0: string}>
   *   The text.
   */
  public static function unknownKinds(): array {
    return [
      'nonsense' => ['nonsense'],
      'empty' => [''],
      'wrong case' => ['Areas'],
      'with a space' => ['areas '],
    ];
  }

  /**
   * Tests the paging helper.
   */
  public function testPagination(): void {
    $this->assertTrue((new Pagination(1, 3, 50, 120))->hasNextPage());
    $this->assertTrue((new Pagination(2, 3, 50, 120))->hasNextPage());
    $this->assertFalse((new Pagination(3, 3, 50, 120))->hasNextPage());
    $this->assertFalse((new Pagination(0, 0, 50, 0))->hasNextPage());
    $this->assertFalse((new Pagination(1, 1, 50, 10))->hasNextPage());
  }

  /**
   * Tests that a validation result counts and keeps the right things.
   */
  public function testValidationResult(): void {
    $result = new ValidationResult();
    $this->assertTrue($result->isValid());

    $result->addWarning('a', 'only a warning');
    $this->assertTrue($result->isValid(), 'A warning does not make a response invalid.');
    $this->assertSame(1, $result->countWarnings());

    $result->addError('b', 'a real problem');
    $this->assertFalse($result->isValid());
    $this->assertSame(1, $result->countErrors());
    $this->assertSame(IssueSeverity::Error, $result->getErrors()[0]->severity);
    $this->assertSame(IssueSeverity::Warning, $result->getWarnings()[0]->severity);
    $this->assertSame('b: a real problem', (string) $result->getErrors()[0]);
  }

  /**
   * Tests that only the first issues are kept and the counts stay exact.
   */
  public function testValidationResultCapsWhatItKeeps(): void {
    $result = new ValidationResult();
    for ($i = 0; $i < ValidationResult::MAX_KEPT + 25; $i++) {
      $result->addError("e$i", 'x');
      $result->addWarning("w$i", 'x');
    }

    $this->assertCount(ValidationResult::MAX_KEPT, $result->getErrors());
    $this->assertCount(ValidationResult::MAX_KEPT, $result->getWarnings());
    $this->assertSame(ValidationResult::MAX_KEPT + 25, $result->countErrors());
    $this->assertSame(ValidationResult::MAX_KEPT + 25, $result->countWarnings());
    $this->assertSame('e0', $result->getErrors()[0]->path);
  }

  /**
   * Tests that a result counts its records.
   */
  public function testNormalizedResultCount(): void {
    $provenance = new Provenance('x', 'credit', NULL, NULL, NULL, 'u', 1);
    $result = new NormalizedResult(
      DataKind::Observations,
      $provenance,
      new Pagination(1, 1, 50, 2),
      [['code' => 'A', 'name' => 'A', 'type' => NULL]],
      [],
      [
        ['indicator' => 'I', 'area' => 'A', 'period' => '2020', 'value' => NULL, 'obs_status' => '', 'fetched' => 1],
        ['indicator' => 'I', 'area' => 'A', 'period' => '2021', 'value' => 0, 'obs_status' => '', 'fetched' => 1],
      ],
    );

    $this->assertSame(3, $result->count());
    $this->assertSame([], $result->warnings);
  }

  /**
   * Tests the exceptions and which ones say that a retry could work.
   */
  public function testExceptions(): void {
    $request = new InvalidRequestException(['The page is wrong.', 'The area is wrong.']);
    $this->assertSame(['The page is wrong.', 'The area is wrong.'], $request->problems);
    $this->assertSame('The request is not valid: The page is wrong. The area is wrong.', $request->getMessage());
    $this->assertFalse($request->isRetryable());

    $retry = new TransportException('down', 503, TRUE);
    $this->assertTrue($retry->isRetryable());
    $this->assertSame(503, $retry->statusCode);
    $this->assertFalse((new TransportException('gone', 404))->isRetryable(), 'A retry is not advised unless it is asked for.');

    $response = new InvalidResponseException('bad', new ValidationResult());
    $this->assertFalse($response->isRetryable());
    $this->assertNotNull($response->validation);
  }

}
