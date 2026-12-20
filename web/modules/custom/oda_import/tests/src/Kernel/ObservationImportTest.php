<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\Tests\oda_import\Support\ProviderAnswers;
use Drupal\Tests\oda_import\Support\RunnableProvider;
use Drupal\Tests\oda_import\Support\SpyMapper;
use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_import\Run\ObservationImporter;
use Drupal\oda_import\Run\OutcomeStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the import of observations, with a provider that is no real source.
 *
 * The importer must work for any provider, so these tests use one that answers
 * from a list: it can return rows, say it has none, or fail in each of the ways
 * the neutral contract allows. The World Bank is tested on top of this in
 * WorldBankImportTest, with its real saved answers.
 *
 * The storage, the mapper and the entity schemas are the real ones, so what the
 * importer writes is written to the test database and read back from it.
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class ObservationImportTest extends KernelTestBase {

  use ImportTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_import'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTables();
  }

  /**
   * Returns a provider that answers once with the given rows.
   *
   * @param list<array{indicator: string, area: string, period: string, value: int|float|null, obs_status: string, fetched: int}> $rows
   *   The rows it has.
   * @param list<string> $warnings
   *   What it found odd.
   */
  private function providerWith(array $rows, array $warnings = []): RunnableProvider {
    return new RunnableProvider(
      'stub',
      [ProviderAnswers::response()],
      static fn (): NormalizedResult => ProviderAnswers::observations($rows, warnings: $warnings),
    );
  }

  /**
   * Tests that the rows a provider sends are stored.
   */
  public function testImportsWhatTheProviderSends(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND'], ['SP.POP.TOTL']);
    $provider = $this->providerWith([
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 210306415),
      ProviderAnswers::row('SP.POP.TOTL', 'IND', '2022', 1417173173),
    ]);

    $outcome = $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Imported, $outcome->status);
    $this->assertSame(2, $outcome->written);
    $this->assertSame(2, $outcome->inserted);
    $this->assertSame(0, $outcome->updated);
    $this->assertSame(0, $outcome->unresolved);
    $this->assertSame(1, $outcome->pages);
    $this->assertSame([
      'SP.POP.TOTL/BRA/2022' => 210306415.0,
      'SP.POP.TOTL/IND/2022' => 1417173173.0,
    ], $this->storedObservations());
  }

  /**
   * Tests that a request the source has no data for is not a fault.
   */
  public function testEmptyAnswerIsNoFault(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);

    $outcome = $this->importerFor($this->providerWith([]))->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::NothingToImport, $outcome->status);
    $this->assertSame(0, $outcome->written);
    $this->assertNull($outcome->failure, 'Nothing went wrong.');
    $this->assertSame([], $this->storedObservations());
  }

  /**
   * Tests that every page of an answer is read, and all of it stored.
   */
  public function testReadsEveryPage(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $pages = [
      ProviderAnswers::observations([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2020', 1.0)], 1, 3, 3),
      ProviderAnswers::observations([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2021', 2.0)], 2, 3, 3),
      ProviderAnswers::observations([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 3.0)], 3, 3, 3),
    ];
    $provider = new RunnableProvider(
      'stub',
      [ProviderAnswers::response(1), ProviderAnswers::response(2), ProviderAnswers::response(3)],
      static function () use (&$pages): NormalizedResult {
        return array_shift($pages);
      },
    );

    $outcome = $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Imported, $outcome->status);
    $this->assertSame(3, $outcome->pages);
    $this->assertSame(3, $outcome->received, 'What the source said the request holds.');
    $this->assertSame(3, $outcome->written);
    $this->assertSame([1, 2, 3], array_column(array_map(static fn (DataRequest $r): array => ['page' => $r->page], $provider->fetched), 'page'));
    $this->assertCount(3, $this->storedObservations());
  }

  /**
   * Tests that an answer with more pages than allowed is refused.
   */
  public function testTooManyPagesIsRefused(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $answers = array_fill(0, ObservationImporter::MAX_PAGES + 1, ProviderAnswers::response());
    $provider = new RunnableProvider(
      'stub',
      $answers,
      // Every page says another follows, for ever.
      static fn (): NormalizedResult => ProviderAnswers::observations(
        [ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0)],
        1,
        999,
        999,
      ),
    );

    $outcome = $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Failed, $outcome->status);
    $this->assertStringContainsString('more than the 50 pages', (string) $outcome->failure);
    $this->assertSame([], $this->storedObservations(), 'Nothing is stored unless every page was read.');
  }

  /**
   * The ways a source can fail, and whether the request may be tried again.
   *
   * The statuses are the ones the live API was seen to give, or documents.
   *
   * @return array<string, array{string, bool}>
   *   A name for the failure, and whether it may be retried.
   */
  public static function sourceFailures(): array {
    return [
      'HTTP 429, too many requests' => ['429', TRUE],
      'HTTP 500' => ['500', TRUE],
      'HTTP 502, the gateway page' => ['502', TRUE],
      'HTTP 503' => ['503', TRUE],
      'HTTP 504' => ['504', TRUE],
      'the connection timed out' => ['timeout', TRUE],
      'the answer was cut short' => ['cut', TRUE],
      'HTTP 404' => ['404', FALSE],
      'the address was refused' => ['refused', FALSE],
      'the answer cannot be used' => ['unusable', FALSE],
      'the request is not acceptable' => ['invalid', FALSE],
    ];
  }

  /**
   * Tests that each failure of the source is told apart correctly.
   *
   * A failure that may pass is answered with Retry, and one that will not with
   * Failed. Nothing is stored either way.
   */
  #[DataProvider('sourceFailures')]
  public function testSourceFailureIsToldApart(string $failure, bool $retryable): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $thrown = match ($failure) {
      '429', '500', '502', '503', '504' => new TransportException(sprintf('The API answered with HTTP %s.', $failure), (int) $failure, TRUE),
      'timeout' => new TransportException('The API could not be reached: timed out.', NULL, TRUE),
      'cut' => new TransportException('The answer was cut short.', 200, TRUE),
      '404' => new TransportException('The API answered with HTTP 404.', 404, FALSE),
      'refused' => new TransportException('The address was refused.', NULL, FALSE),
      'unusable' => new InvalidResponseException('The answer is not valid JSON.'),
      'invalid' => new InvalidRequestException(['The request names no indicator.']),
      default => throw new \LogicException("The test has no failure called $failure."),
    };
    $provider = new RunnableProvider('stub', [$thrown]);

    $outcome = $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame($retryable ? OutcomeStatus::Retry : OutcomeStatus::Failed, $outcome->status);
    $this->assertNotNull($outcome->failure);
    $this->assertStringContainsString('Page 1 could not be fetched', (string) $outcome->failure);
    $this->assertSame([], $this->storedObservations(), 'A request that failed stores nothing.');
  }

  /**
   * Tests that a provider which does not exist is a failure, not a retry.
   */
  public function testUnknownProviderIsFinal(): void {
    $plan = $this->planFor('other', ['BRA'], ['SP.POP.TOTL']);

    $outcome = $this->importerFor($this->providerWith([]))->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Failed, $outcome->status);
    $this->assertStringContainsString('does not exist', (string) $outcome->failure);
  }

  /**
   * Tests that a provider which cannot place rows is a failure, not a retry.
   */
  public function testProviderWithoutTheCapabilityIsFinal(): void {
    $plan = $this->planFor('plain', ['BRA'], ['SP.POP.TOTL']);
    $plain = $this->createStub(DataProviderInterface::class);
    $plain->method('getPluginId')->willReturn('plain');

    $outcome = $this->importerFor($plain)->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Failed, $outcome->status);
    $this->assertStringContainsString('cannot place observations', (string) $outcome->failure);
  }

  /**
   * Tests that a provider answering with the wrong kind of data is refused.
   */
  public function testAnswerOfTheWrongKindIsRefused(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $provider = new RunnableProvider('stub', [ProviderAnswers::response()], static fn (): NormalizedResult => ProviderAnswers::wrongKind());

    $outcome = $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Failed, $outcome->status);
    $this->assertStringContainsString('instead of observations', (string) $outcome->failure);
    $this->assertSame([], $this->storedObservations());
  }

  /**
   * Tests that a provider refusing the plan's description is a failure.
   */
  public function testProviderRefusingTheDescriptionIsFinal(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $provider = new RunnableProvider('stub', [ProviderAnswers::response()], static function (): never {
      throw new \LogicException('A description made by "other" cannot be used here.');
    });

    $outcome = $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Failed, $outcome->status);
    $this->assertStringContainsString('could not use the plan', (string) $outcome->failure);
  }

  /**
   * Tests that running the same request twice changes nothing.
   */
  public function testRunningTwiceChangesNothing(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $rows = [ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 210306415)];

    $first = $this->importerFor($this->providerWith($rows))->run($this->taskFor($plan));
    $after_first = $this->storedObservations();
    $second = $this->importerFor($this->providerWith($rows))->run($this->taskFor($plan, 0, 2));

    $this->assertSame(1, $first->inserted);
    $this->assertSame(0, $first->updated);
    $this->assertSame(0, $second->inserted, 'The second run adds no row.');
    $this->assertSame(1, $second->updated, 'It writes the same value over the old one.');
    $this->assertSame($after_first, $this->storedObservations());
    $this->assertCount(1, $this->rows('oda_observation'), 'And there is still one row.');
  }

  /**
   * Tests that a value which changed at the source replaces the stored one.
   */
  public function testChangedValueReplacesTheStoredOne(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $this->importerFor($this->providerWith([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 100.0)]))->run($this->taskFor($plan));

    $outcome = $this->importerFor($this->providerWith([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 222.0)]))->run($this->taskFor($plan));

    $this->assertSame(1, $outcome->written);
    $this->assertSame(0, $outcome->inserted);
    $this->assertSame(1, $outcome->updated);
    $this->assertSame(['SP.POP.TOTL/BRA/2022' => 222.0], $this->storedObservations());
  }

  /**
   * Tests that a missing value stays missing, and a flag is kept.
   */
  public function testMissingValueAndFlagAreKept(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND'], ['SP.POP.TOTL']);
    $provider = $this->providerWith([
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', NULL),
      ProviderAnswers::row('SP.POP.TOTL', 'IND', '2022', 0.0, 'F'),
    ]);

    $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame([
      'SP.POP.TOTL/BRA/2022' => NULL,
      'SP.POP.TOTL/IND/2022' => 0.0,
    ], $this->storedObservations(), 'A missing value is not turned into zero, and a zero is not a missing value.');
    $this->assertSame([
      'SP.POP.TOTL/BRA/2022' => '',
      'SP.POP.TOTL/IND/2022' => 'F',
    ], $this->storedStatuses());
  }

  /**
   * Tests that the same row sent twice does not make two rows.
   */
  public function testTheSameRowTwiceMakesOneRow(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $provider = $this->providerWith([
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0),
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 2.0),
    ]);

    $outcome = $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Imported, $outcome->status);
    $this->assertSame(['SP.POP.TOTL/BRA/2022' => 2.0], $this->storedObservations(), 'The later row wins, as the storage promises.');
    $this->assertCount(1, $this->rows('oda_observation'));
  }

  /**
   * Tests that a row whose area has no entity is reported and left out.
   *
   * The plan held an ID for it; the entity was deleted after the plan was made.
   * The IDs are therefore looked up again, and a row that no longer has one is
   * named in the outcome instead of being written against a missing entity.
   */
  public function testRowWhoseAreaIsGoneIsReportedAndLeftOut(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND'], ['SP.POP.TOTL']);
    $this->assertNotNull($plan->areaId('IND'), 'The plan knew it.');
    $this->database()->delete('oda_area')->condition('code', 'IND')->execute();

    $outcome = $this->importerFor($this->providerWith([
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0),
      ProviderAnswers::row('SP.POP.TOTL', 'IND', '2022', 2.0),
    ]))->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::PartiallyImported, $outcome->status);
    $this->assertSame(1, $outcome->written, 'What could be placed was stored.');
    $this->assertSame(1, $outcome->unresolved);
    $this->assertCount(1, $outcome->problems);
    $this->assertStringContainsString('The area IND has no entity', $outcome->problems[0]);
    $this->assertSame(['SP.POP.TOTL/BRA/2022' => 1.0], $this->storedObservations());
  }

  /**
   * Tests that a row whose indicator has no entity is reported and left out.
   */
  public function testRowWhoseIndicatorIsGoneIsReportedAndLeftOut(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $this->database()->delete('oda_indicator')->condition('code', 'SP.POP.TOTL')->execute();

    $outcome = $this->importerFor($this->providerWith([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0)]))->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::PartiallyImported, $outcome->status);
    $this->assertSame(0, $outcome->written);
    $this->assertSame(1, $outcome->unresolved);
    $this->assertStringContainsString('The indicator SP.POP.TOTL has no entity', $outcome->problems[0]);
    $this->assertSame([], $this->storedObservations(), 'No observation was left pointing at nothing.');
  }

  /**
   * Tests that a code which cannot be placed is named once, not once a row.
   */
  public function testAnUnplaceableCodeIsNamedOnce(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $this->database()->delete('oda_area')->condition('code', 'BRA')->execute();
    $rows = [];
    foreach (['2018', '2019', '2020', '2021', '2022'] as $year) {
      $rows[] = ProviderAnswers::row('SP.POP.TOTL', 'BRA', $year, 1.0);
    }

    $outcome = $this->importerFor($this->providerWith($rows))->run($this->taskFor($plan));

    $this->assertSame(5, $outcome->unresolved, 'Every row is counted.');
    $this->assertCount(1, $outcome->problems, 'And the reason is given once.');
  }

  /**
   * Tests that a row the storage refuses stops the whole write.
   *
   * The storage validates every row first and writes in one transaction, which
   * this must not work around. So nothing is stored, and the request is not
   * tried again: the same answer would come back.
   */
  public function testRowTheStorageRefusesStopsTheWholeWrite(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND'], ['SP.POP.TOTL']);
    $provider = $this->providerWith([
      ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0),
      // A period of more than 16 characters: the storage refuses it.
      ProviderAnswers::row('SP.POP.TOTL', 'IND', str_repeat('2022', 5), 2.0),
    ]);

    $outcome = $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Failed, $outcome->status);
    $this->assertStringContainsString('A row cannot be stored, so none was', (string) $outcome->failure);
    $this->assertSame([], $this->storedObservations(), 'The good row was rolled back with the bad one.');
  }

  /**
   * Tests that a write the database refuses is tried again, not given up on.
   *
   * A database can be busy or locked for a moment, and the write is repeatable,
   * so another attempt is worth making. The table is taken away here to make
   * the write fail in a way that is not about the rows themselves. Nothing may
   * escape as an exception: one out of a worker would leave the item in the
   * queue to be run for ever.
   */
  public function testWriteTheDatabaseRefusesIsTriedAgain(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $importer = $this->importerFor($this->providerWith([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0)]));
    $this->database()->schema()->dropTable('oda_observation');

    $outcome = $importer->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Retry, $outcome->status, 'A database that cannot be written now may be writable later.');
    $this->assertStringContainsString('could not be written, and none was', (string) $outcome->failure);
    $this->assertSame(0, $outcome->written);
  }

  /**
   * Tests that the codes are looked up in bulk, not one row at a time.
   */
  public function testCodesAreLookedUpInBulk(): void {
    $plan = $this->planFor('stub', ['BRA', 'IND', 'CHN'], ['SP.POP.TOTL']);
    $rows = [];
    foreach (['BRA', 'IND', 'CHN'] as $area) {
      foreach (['2018', '2019', '2020', '2021', '2022'] as $year) {
        $rows[] = ProviderAnswers::row('SP.POP.TOTL', $area, $year, 1.0);
      }
    }
    $spy = new SpyMapper($this->container->get('oda_core.entity_id_mapper'));
    $importer = new ObservationImporter(
      $this->providerManager($this->providerWith($rows)),
      $spy,
      $this->container->get('entity_type.manager'),
      $this->database(),
    );

    $outcome = $importer->run($this->taskFor($plan));

    $this->assertSame(15, $outcome->written);
    $this->assertSame(1, $spy->callCount('areas'), 'One lookup for all three areas, not one a row.');
    $this->assertSame(1, $spy->callCount('indicators'));
    $this->assertCount(2, $spy->calls, 'Two lookups in all, for 15 rows.');
  }

  /**
   * Tests that nothing but the observation table is written.
   */
  public function testOnlyObservationsAreWritten(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $areas = $this->rows('oda_area');
    $indicators = $this->rows('oda_indicator');
    Database::startLog('import', 'default');

    $this->importerFor($this->providerWith([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0)]))->run($this->taskFor($plan));

    $written = [];
    foreach (Database::getLog('import', 'default') as $entry) {
      if (preg_match('/^\s*(INSERT INTO|UPDATE|DELETE FROM)\s+\{?"?([a-z0-9_]+)/i', (string) $entry['query'], $matches) === 1) {
        // A kernel test puts every table behind a prefix of its own.
        $written[strtolower(preg_replace('/^test\d+/', '', $matches[2]) ?? $matches[2])] = TRUE;
      }
    }

    $this->assertSame($areas, $this->rows('oda_area'), 'No area was touched.');
    $this->assertSame($indicators, $this->rows('oda_indicator'), 'No indicator was touched.');
    $this->assertSame(['oda_observation'], array_values(array_diff(array_keys($written), ['cachetags'])), 'Only observations were written.');
  }

  /**
   * Tests that the warnings of the provider are carried into the outcome.
   */
  public function testProviderWarningsAreCarried(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);
    $provider = $this->providerWith(
      [ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0)],
      ['2 rows had no area code and were left out.'],
    );

    $outcome = $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertSame(['2 rows had no area code and were left out.'], $outcome->warnings);
  }

  /**
   * Tests that the plan's own description is what the provider is given back.
   */
  public function testTheProviderIsGivenThePlansDescription(): void {
    $plan = $this->planFor('stub', ['XD' => ['XD']], ['SP.POP.TOTL']);
    $provider = $this->providerWith([ProviderAnswers::row('SP.POP.TOTL', 'XD', '2022', 1.0)]);

    $this->importerFor($provider)->run($this->taskFor($plan));

    $this->assertCount(1, $provider->normalizedWith);
    $this->assertEquals($plan->metadata, $provider->normalizedWith[0], 'The description travelled with the plan and came back to its provider.');
  }

  /**
   * Tests that the outcome can be read as plain data and in one sentence.
   */
  public function testOutcomeReadsAsDataAndAsSentence(): void {
    $plan = $this->planFor('stub', ['BRA'], ['SP.POP.TOTL']);

    $outcome = $this->importerFor($this->providerWith([ProviderAnswers::row('SP.POP.TOTL', 'BRA', '2022', 1.0)]))->run($this->taskFor($plan));

    $data = json_decode(json_encode($outcome->toArray(), JSON_THROW_ON_ERROR), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('imported', $data['status']);
    $this->assertSame('stub', $data['provider']);
    $this->assertSame(1, $data['written']);
    $this->assertStringContainsString('1 written (1 new, 0 updated)', $outcome->summary());
  }

}
