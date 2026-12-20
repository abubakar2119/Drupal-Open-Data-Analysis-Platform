<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_import\Support\ImportTestTrait;
use Drupal\Tests\oda_import\Support\RecordingLogger;
use Drupal\Tests\oda_worldbank\Support\LookupTrait;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_import\Plan\ImportPlan;
use Drupal\oda_import\Plan\PlanStatus;
use Drupal\oda_import\Run\DuplicateRunException;
use Drupal\oda_import\Run\OutcomeStatus;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Imports real World Bank answers, from planning to stored observations.
 *
 * Everything is the real code: the planner, the synchronizer, the queue, the
 * worker, the provider, the storage and the database. Only the HTTP client is
 * replaced, and it answers from the responses that were captured from the live
 * API on 2026-12-18 (see tests/fixtures/README.md in oda_worldbank). No test
 * here uses the network.
 *
 * This is where the income groups are proved end to end. Their rows carry no
 * 3-letter code, so nothing but the plan's own metadata description can say
 * which area they belong to, and nothing but these tests shows that the row
 * which came back as "XD" is stored against the area "HIC".
 */
#[Group('oda_import')]
#[RunTestsInSeparateProcesses]
class WorldBankImportTest extends KernelTestBase {

  use ImportTestTrait;
  use LookupTrait;

  /**
   * The five income groups, by the code the data uses.
   *
   * What the real answers say. No production code holds this.
   */
  private const INCOME_GROUPS = [
    'XD' => 'HIC',
    'XM' => 'LIC',
    'XN' => 'LMC',
    'XT' => 'UMC',
    'XY' => 'INX',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_import', 'oda_worldbank', 'oda_core_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installTables();
  }

  /**
   * Makes the API answer from the given fixtures, in order.
   *
   * The whole run shares one list of answers: the planner takes the areas list
   * and the indicator, and the import takes what follows.
   *
   * @param string ...$fixtures
   *   The fixtures, in the order they are fetched.
   */
  private function apiAnswers(string ...$fixtures): void {
    $answers = array_map(
      fn (string $fixture): Response => self::jsonResponse(self::fixtureBody($fixture)),
      $fixtures,
    );
    $this->container->set('http_client', $this->mockClient(array_values($answers)));
  }

  /**
   * Plans an import with the real planner.
   *
   * @param list<string> $areas
   *   The area codes to ask for.
   * @param string $indicator
   *   The indicator code.
   * @param string $period
   *   The period.
   */
  private function plan(array $areas, string $indicator = 'SP.POP.TOTL', string $period = '2022'): ImportPlan {
    $plan = $this->container->get('oda_import.planner')->plan(
      'worldbank',
      DataRequest::observations([$indicator], $areas, $period),
    );
    $this->assertSame(PlanStatus::Ready, $plan->status, 'The plan covers everything that was asked for.');
    return $plan;
  }

  /**
   * Runs every request of a plan through the queue and the worker.
   *
   * @param \Drupal\oda_import\Plan\ImportPlan $plan
   *   The plan.
   * @param \Drupal\Tests\oda_import\Support\RecordingLogger|null $logger
   *   The logger to record what the worker says.
   *
   * @return int
   *   How many items were run.
   */
  private function runQueue(ImportPlan $plan, ?RecordingLogger $logger = NULL): int {
    $queue = $this->importQueue();
    $queue->enqueue($plan);
    $worker = $this->workerFor($this->container->get('oda_import.observation_importer'), NULL, $logger);
    $run = 0;
    while (($item = $queue->queue()->claimItem()) !== FALSE) {
      $this->assertIsObject($item);
      $worker->processItem($this->payloadOf($item));
      $queue->queue()->deleteItem($item);
      $run++;
      if ($run > 10) {
        $this->fail('The queue did not empty.');
      }
    }
    return $run;
  }

  /**
   * Returns the real values of the five income groups, by 3-letter code.
   *
   * Read from the saved answer, so the numbers are the API's and not mine.
   *
   * @return array<string, float|null>
   *   The value of each group.
   */
  private static function incomeGroupValues(): array {
    $decoded = self::fixtureDecoded('observations-income-groups-live.json');
    $values = [];
    foreach ($decoded[1] as $row) {
      $code = self::INCOME_GROUPS[$row['country']['id']];
      $values['SP.POP.TOTL/' . $code . '/2022'] = $row['value'] === NULL ? NULL : (float) $row['value'];
    }
    ksort($values);
    return $values;
  }

  /**
   * Tests that the five income groups are imported under their stored codes.
   */
  public function testImportsTheFiveIncomeGroups(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'observations-income-groups-live.json');
    $plan = $this->plan(array_keys(self::INCOME_GROUPS));

    $this->assertSame(1, $this->runQueue($plan));

    $this->assertSame(self::incomeGroupValues(), $this->storedObservations(), 'Every group was stored, under the 3-letter code, with the value the API sent.');
    $this->assertCount(5, $this->rows('oda_observation'));
    foreach (self::INCOME_GROUPS as $iso2 => $code) {
      $this->assertArrayHasKey($code, $this->storedAreas(), "$iso2 was stored as $code.");
      $this->assertSame('aggregate', $this->storedAreas()[$code]['type']);
    }
    $this->assertNull($this->storedObservations()['SP.POP.TOTL/INX/2022'], 'The group with no value kept none.');
  }

  /**
   * Tests that either code of a group imports to the same observation.
   *
   * The live API accepts both and answers the same, so an import asked for by
   * "HIC" must put its row in the same place as one asked for by "XD".
   */
  public function testEitherCodeOfOneGroupImportsToTheSamePlace(): void {
    $this->apiAnswers(
      'areas-all.json',
      'indicator-population.json',
      'observations-income-group-single.json',
      'areas-all.json',
      'indicator-population.json',
      'observations-income-group-single.json',
    );

    $this->runQueue($this->plan(['XD']));
    $after_iso2 = $this->storedObservations();
    $this->runQueue($this->plan(['HIC']));

    $this->assertSame(['SP.POP.TOTL/HIC/2022' => 1398750706.0], $after_iso2);
    $this->assertSame($after_iso2, $this->storedObservations(), 'The second import changed nothing.');
    $this->assertCount(1, $this->rows('oda_observation'), 'And made no second row.');
  }

  /**
   * Tests that a country and an income group in one answer both arrive.
   */
  public function testCountryAndIncomeGroupInOneAnswer(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'observations-country-and-income-group.json');

    $this->runQueue($this->plan(['BRA', 'XD']));

    $this->assertSame([
      'SP.POP.TOTL/BRA/2022' => 210306415.0,
      'SP.POP.TOTL/HIC/2022' => 1398750706.0,
    ], $this->storedObservations());
  }

  /**
   * Tests that the real answer for every area is imported whole.
   *
   * 266 rows, five of them income groups with no 3-letter code. Every one of
   * them must end up against an area entity.
   */
  public function testImportsTheRealAnswerForEveryArea(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'observations-all-areas-2022.json');
    $plan = $this->plan(['all']);
    $rows = self::fixtureDecoded('observations-all-areas-2022.json')[1];
    $logger = new RecordingLogger();

    $this->runQueue($plan, $logger);

    $this->assertCount(count($rows), $this->rows('oda_observation'), 'No row of the real answer was lost.');
    $this->assertStringContainsString(sprintf('%d written (%d new, 0 updated), 0 unresolved', count($rows), count($rows)), $logger->records[0]['message']);
    $stored = $this->storedObservations();
    foreach (self::INCOME_GROUPS as $code) {
      $this->assertArrayHasKey('SP.POP.TOTL/' . $code . '/2022', $stored, "The row of $code is there.");
    }
    $this->assertSame('info', $logger->records[0]['level'], 'A whole import is not a warning.');
  }

  /**
   * Tests that importing the same answer twice stores nothing new.
   */
  public function testImportingTwiceStoresNothingNew(): void {
    $this->apiAnswers(
      'areas-all.json',
      'indicator-population.json',
      'observations-income-groups-live.json',
      'areas-all.json',
      'indicator-population.json',
      'observations-income-groups-live.json',
    );

    $this->runQueue($this->plan(array_keys(self::INCOME_GROUPS)));
    $after_first = $this->snapshot();
    $logger = new RecordingLogger();
    $this->runQueue($this->plan(array_keys(self::INCOME_GROUPS)), $logger);

    $this->assertSame($after_first, $this->snapshot(), 'The second import changed nothing at all.');
    $this->assertStringContainsString('5 written (0 new, 5 updated)', $logger->records[0]['message']);
    $this->assertCount(5, $this->rows('oda_observation'));
  }

  /**
   * Tests that an error sent with HTTP 200 is not retried.
   *
   * The API reports an unknown code in the body of a 200 response. That is a
   * fault in the request, so trying again would bring the same answer.
   */
  public function testApiErrorWithHttpTwoHundredIsNotRetried(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'error-invalid-value.json');
    $plan = $this->plan(['BRA']);
    $logger = new RecordingLogger();

    $this->runQueue($plan, $logger);

    $this->assertSame('error', $logger->records[0]['level']);
    $this->assertSame(0, $this->importQueue()->count(), 'It was not queued again.');
    $this->assertSame([], $this->storedObservations());
  }

  /**
   * The HTTP answers that mean "try again later", as seen or documented.
   *
   * @return array<string, array{int}>
   *   The status code.
   */
  public static function retryableStatuses(): array {
    return [
      'too many requests' => [429],
      'a fault on the server' => [500],
      'the gateway page seen on 2026-12-18' => [502],
      'the service is unavailable' => [503],
      'the gateway timed out' => [504],
    ];
  }

  /**
   * Tests that a server fault is tried again, with the plan kept whole.
   */
  #[DataProvider('retryableStatuses')]
  public function testServerFaultIsTriedAgain(int $status): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json');
    $plan = $this->plan(['BRA']);
    // The data request answers with the fault, as the live API did.
    $this->mockHandler->append(new Response($status, ['Content-Type' => 'text/html'], '<html>Bad gateway</html>'));
    $logger = new RecordingLogger();

    $queue = $this->importQueue();
    $queue->enqueue($plan);
    $item = $this->claimItem();
    $this->workerFor($this->container->get('oda_import.observation_importer'), $this->retryPolicy(), $logger)->processItem($this->payloadOf($item));
    $queue->queue()->deleteItem($item);

    $this->assertSame('warning', $logger->records[0]['level']);
    $this->assertStringContainsString(sprintf('HTTP %d', $status), $logger->records[0]['message']);
    $this->assertStringContainsString('Trying again in 30 seconds, as attempt 2 of 4', $logger->records[0]['message']);
    $this->assertSame(1, $queue->count(), 'The request is waiting for its next attempt.');
    $waiting = $this->container->get('oda_import.task_codec')->decode($this->payloadOf($this->claimItem()));
    $this->assertSame(2, $waiting->attempt);
    $this->assertEquals($plan->metadata, $waiting->plan->metadata, 'The metadata description was not lost on the way.');
    $this->assertSame([], $this->storedObservations());
  }

  /**
   * Tests that nothing is fetched for observations while planning.
   *
   * The plan is made from the areas list and the indicator only. If planning
   * asked for data as well, the list of answers would run out here.
   */
  public function testPlanningFetchesNoObservations(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json');

    $plan = $this->plan(['BRA']);

    $this->assertSame(0, $this->answersLeft(), 'Both answers were used, and no more were asked for.');
    $this->assertCount(1, $plan->requests);
    $this->assertSame([], $this->storedObservations(), 'And planning stored no observation.');
  }

  /**
   * Tests that the plan a queue item holds is the provider's own description.
   */
  public function testTheQueueCarriesTheProvidersDescription(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json');
    $plan = $this->plan(['XD', 'BRA']);

    $this->importQueue()->enqueue($plan);
    $task = $this->container->get('oda_import.task_codec')->decode($this->payloadOf($this->claimItem()));
    $this->assertSame('worldbank', $task->plan->metadata->provider);
    $aliases = [];
    foreach ($task->plan->metadata->areas as $area) {
      $aliases[$area->code] = $area->aliases;
    }
    $this->assertSame(['XD'], $aliases['HIC'], 'The code the data uses for the group travelled with the plan.');
    $this->assertSame(['BR'], $aliases['BRA']);
  }

  /**
   * Tests that an import writes observations and touches nothing else.
   */
  public function testAnImportOnlyAddsObservations(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'observations-income-groups-live.json');
    $plan = $this->plan(array_keys(self::INCOME_GROUPS));
    $areas = $this->rows('oda_area');
    $indicators = $this->rows('oda_indicator');

    $this->runQueue($plan);

    $this->assertSame($areas, $this->rows('oda_area'), 'The areas the plan created are as they were.');
    $this->assertSame($indicators, $this->rows('oda_indicator'));
  }

  /**
   * Returns the real answer for an indicator, made to describe another one.
   *
   * No saved answer describes a second indicator, so the real one for
   * SP.POP.TOTL is copied with the code and the name of another.
   *
   * @param string $code
   *   The code of the indicator.
   * @param string $name
   *   Its name.
   */
  private static function indicatorAnswer(string $code, string $name): Response {
    $decoded = self::fixtureDecoded('indicator-population.json');
    $decoded[1][0]['id'] = $code;
    $decoded[1][0]['name'] = $name;

    return self::jsonResponse(json_encode($decoded, JSON_THROW_ON_ERROR));
  }

  /**
   * Tests that a real import is recorded as one run that completed.
   *
   * The five income groups, from the real saved answer: one request, one run,
   * and the run says what was written, from the record of that request.
   */
  public function testRealImportIsRecordedAsCompletedRun(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'observations-income-groups-live.json');
    $plan = $this->plan(array_keys(self::INCOME_GROUPS));

    $this->runQueue($plan);

    $runs = $this->database()->select('oda_import_run', 'r')->fields('r')->execute()?->fetchAll() ?? [];
    $this->assertCount(1, $runs);
    $run = (array) $runs[0];
    $this->assertSame('worldbank', $run['provider']);
    $this->assertSame('completed', $run['status']);
    $this->assertSame(1, (int) $run['requests_total']);
    $this->assertSame(1, (int) $run['requests_done']);
    $this->assertSame(0, (int) $run['requests_failed']);
    $this->assertSame(5, (int) $run['rows_written'], 'All five income groups.');
    $this->assertSame(0, (int) $run['rows_unresolved']);
    $this->assertNotNull($run['finished']);
    $this->assertNull($run['open_key'], 'The work may be imported again.');
    $this->assertNull($run['last_error']);
    $records = $this->importQueue()->runStorage()->requestRecords((int) $run['id']);
    $this->assertSame('imported', $records[0]['status']);
    $this->assertSame(1, $records[0]['attempts']);
    $this->assertSame(5, $records[0]['rows_written']);
  }

  /**
   * Tests that the run holds neither the plan nor the response.
   */
  public function testRunOfRealImportIsSmall(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'observations-all-areas-2022.json');
    $plan = $this->plan(['all']);

    $this->runQueue($plan);

    $row = (array) $this->database()->select('oda_import_run', 'r')->fields('r')->execute()?->fetchObject();
    $this->assertSame(266, (int) $row['rows_written']);
    $this->assertLessThan(500, strlen(implode('', array_map(strval(...), $row))), 'Whatever the size of the plan or of the answer, a run is a few hundred bytes.');
  }

  /**
   * Tests that one indicator the source refuses makes the run partial.
   *
   * Two requests: the real answer for the income groups, and an error for an
   * indicator the source does not know, sent with HTTP 200 as the API does.
   */
  public function testOneIndicatorRefusedMakesThePlanPartial(): void {
    $this->container->set('http_client', $this->mockClient([
      self::jsonResponse(self::fixtureBody('areas-all.json')),
      self::indicatorAnswer('SP.POP.TOTL', 'Population, total'),
      self::indicatorAnswer('NY.GDP.MKTP.CD', 'GDP (current US$)'),
      self::jsonResponse(self::fixtureBody('observations-income-groups-live.json')),
      self::jsonResponse(self::fixtureBody('error-invalid-value.json')),
    ]));
    $plan = $this->container->get('oda_import.planner')->plan(
      'worldbank',
      DataRequest::observations(['SP.POP.TOTL', 'NY.GDP.MKTP.CD'], array_keys(self::INCOME_GROUPS), '2022'),
    );
    $this->assertCount(2, $plan->requests);

    $this->runQueue($plan);

    $row = (array) $this->database()->select('oda_import_run', 'r')->fields('r')->execute()?->fetchObject();
    $this->assertSame('partial', $row['status']);
    $this->assertSame(2, (int) $row['requests_total']);
    $this->assertSame(1, (int) $row['requests_done']);
    $this->assertSame(1, (int) $row['requests_failed']);
    $this->assertSame(5, (int) $row['rows_written'], 'What the good request brought is kept.');
    $this->assertStringContainsString('120', (string) $row['last_error'], 'And the run says why the other failed.');
    $this->assertCount(5, $this->rows('oda_observation'));
    $records = $this->importQueue()->runStorage()->requestRecords((int) $row['id']);
    $this->assertSame(['imported', 'failed'], array_column($records, 'status'));
    $this->assertSame(0, $this->importQueue()->count(), 'Nothing is waiting: an API error is not retried.');
  }

  /**
   * Tests that a request that needed a retry is recorded with its attempts.
   *
   * The real 502 of 2026-12-18, and then the real answer.
   */
  public function testRetriedRequestIsRecordedWithItsAttempts(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json');
    $plan = $this->plan(array_keys(self::INCOME_GROUPS));
    $this->mockHandler->append(new Response(502, ['Content-Type' => 'text/html'], '<html>Bad gateway</html>'));
    $this->mockHandler->append(self::jsonResponse(self::fixtureBody('observations-income-groups-live.json')));
    $queue = $this->importQueue();
    $worker = $this->workerFor($this->container->get('oda_import.observation_importer'), $this->retryPolicy());
    $run = $queue->enqueue($plan);

    $first = $this->claimItem();
    $worker->processItem($this->payloadOf($first));
    $queue->queue()->deleteItem($first);
    $this->assertSame('running', $this->runRow((int) $run->id())['status'], 'A retry is waiting. Nothing has ended.');
    $waiting = $queue->runStorage()->requestRecords((int) $run->id());
    $this->assertSame([], $waiting);

    $retry = $this->claimItem();
    $worker->processItem($this->dueNow($this->payloadOf($retry)));
    $queue->queue()->deleteItem($retry);

    $row = $this->runRow((int) $run->id());
    $this->assertSame('completed', $row['status']);
    $this->assertSame(5, (int) $row['rows_written']);
    $records = $queue->runStorage()->requestRecords((int) $run->id());
    $this->assertCount(1, $records);
    $this->assertSame(2, $records[0]['attempts'], 'It took two attempts.');
    $this->assertSame(0, $this->answersLeft());
  }

  /**
   * Tests that the same import cannot be queued while it is running.
   */
  public function testSameImportCannotBeQueuedWhileItRuns(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'areas-all.json', 'indicator-population.json', 'observations-income-groups-live.json');
    $first = $this->plan(array_keys(self::INCOME_GROUPS));
    $again = $this->plan(array_keys(self::INCOME_GROUPS));
    $this->importQueue()->enqueue($first);

    try {
      $this->importQueue()->enqueue($again);
      $this->fail('The same import was queued while it was running.');
    }
    catch (DuplicateRunException) {
      $this->assertSame(1, $this->importQueue()->count(), 'Only the first one is waiting.');
    }

    // Run it, and the same work may be queued again.
    $worker = $this->workerFor($this->container->get('oda_import.observation_importer'));
    $worker->processItem($this->payloadOf($this->claimItem()));
    $this->assertSame('completed', $this->runRow(1)['status']);
    $this->assertNotNull($this->importQueue()->enqueue($again)->id(), 'Free again.');
  }

  /**
   * Tests that an import of an unknown area never reaches the API.
   *
   * The planner leaves a code the areas list does not know out of the request,
   * which matters because one unknown code makes the live API refuse the whole
   * request and send back none of the rows that were valid.
   */
  public function testAnUnknownAreaNeverReachesTheRequest(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'observations-country-and-income-group.json');
    $plan = $this->container->get('oda_import.planner')->plan(
      'worldbank',
      DataRequest::observations(['SP.POP.TOTL'], ['BRA', 'XD', 'ZZZ'], '2022'),
    );

    $this->assertSame(PlanStatus::Partial, $plan->status);
    $this->assertSame(['BRA', 'XD'], $plan->requests[0]->areas, 'The code the list does not know was left out.');
    $this->runQueue($plan);
    $this->assertCount(2, $this->storedObservations(), 'And the rows that were valid were imported.');
  }

  /**
   * Tests that the outcome of a real import reads as plain numbers.
   */
  public function testOutcomeOfTheRealImportReadsAsNumbers(): void {
    $this->apiAnswers('areas-all.json', 'indicator-population.json', 'observations-income-groups-live.json');
    $plan = $this->plan(array_keys(self::INCOME_GROUPS));

    $outcome = $this->container->get('oda_import.observation_importer')->run($this->taskFor($plan));

    $this->assertSame(OutcomeStatus::Imported, $outcome->status);
    $this->assertSame('worldbank', $outcome->provider);
    $this->assertSame(5, $outcome->received, 'The API said the request holds five rows.');
    $this->assertSame(5, $outcome->normalized);
    $this->assertSame(5, $outcome->written);
    $this->assertSame(5, $outcome->inserted);
    $this->assertSame(0, $outcome->updated);
    $this->assertSame(0, $outcome->unresolved);
    $this->assertSame([], $outcome->problems);
    $this->assertSame(1, $outcome->pages);
  }

}
