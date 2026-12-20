<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_worldbank\Support\FixtureTrait;
use Drupal\Tests\oda_worldbank\Support\MockHttpTrait;
use Drupal\oda_worldbank\Command\PreviewCommand;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests the preview command: what it prints, and that it stores nothing.
 *
 * The command is created by the real container. Its HTTP client is replaced by
 * one that answers from a list, and fails the test if asked for more, so no
 * test here can reach the internet. Most tests give it an empty list, which
 * means "no request may be made".
 */
#[Group('oda_worldbank')]
#[RunTestsInSeparateProcesses]
class PreviewCommandTest extends KernelTestBase {

  use FixtureTrait;
  use MockHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'oda_worldbank'];

  /**
   * The entity types of oda_core.
   */
  private const ENTITY_TYPES = ['oda_area', 'oda_indicator', 'oda_observation'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (self::ENTITY_TYPES as $type) {
      $this->installEntitySchema($type);
    }
  }

  /**
   * Runs the command and returns its exit code and what it printed.
   *
   * @param array<string, mixed> $input
   *   The options, with their dashes.
   * @param array<mixed> $answers
   *   What the HTTP client answers, in order.
   *
   * @return array{0: int, 1: string}
   *   The exit code and the output.
   */
  private function runCommand(array $input, array $answers = []): array {
    $this->container->set('http_client', $this->mockClient($answers));
    // The client of the provider keeps the HTTP client it was built with, so it
    // is dropped to make the next one use the answers given for this run.
    $this->container->set('oda_worldbank.client', NULL);
    $command = $this->container->get(PreviewCommand::class);
    $this->assertInstanceOf(PreviewCommand::class, $command);

    $tester = new CommandTester($command);
    $code = $tester->execute($input, ['interactive' => FALSE, 'decorated' => FALSE]);
    return [$code, $tester->getDisplay()];
  }

  /**
   * Counts the stored rows of each oda_core entity type.
   *
   * @return array<string, int>
   *   The counts, keyed by entity type.
   */
  private function counts(): array {
    $counts = [];
    foreach (self::ENTITY_TYPES as $type) {
      $counts[$type] = (int) $this->container->get('entity_type.manager')->getStorage($type)->getQuery()->accessCheck(FALSE)->count()->execute();
    }
    return $counts;
  }

  /**
   * Tells whether the container has a service.
   *
   * The command is added to the container while it is built, not by a services
   * file, so the analyser cannot see it there.
   */
  private function serviceExists(string $id): bool {
    return $this->container->has($id);
  }

  /**
   * Tests that the command is found by the console, with its options.
   */
  public function testIsRegisteredAsConsoleCommand(): void {
    $this->assertTrue($this->serviceExists(PreviewCommand::class), 'The console finds commands in src/Command.');
    $command = $this->container->get(PreviewCommand::class);
    $this->assertInstanceOf(Command::class, $command);

    $this->assertSame('oda:worldbank:preview', $command->getName());
    $this->assertNotSame('', $command->getDescription());
    $options = array_keys($command->getDefinition()->getOptions());
    foreach (['kind', 'indicators', 'areas', 'date', 'source', 'page', 'per-page', 'live', 'file'] as $name) {
      $this->assertContains($name, $options);
    }
    $this->assertFalse($command->getDefinition()->getOption('live')->acceptValue(), '--live is a switch.');
  }

  /**
   * Tests that without --live nothing is requested, and this is explained.
   */
  public function testWithoutLiveItOnlyShowsTheAddress(): void {
    [$code, $output] = $this->runCommand([
      '--indicators' => 'SP.POP.TOTL',
      '--areas' => 'BRA,IND',
      '--date' => '2020:2022',
    ]);

    $this->assertSame(Command::SUCCESS, $code);
    $this->assertStringContainsString('Address:  https://api.worldbank.org/v2/country/BRA;IND/indicator/SP.POP.TOTL?format=json&date=2020:2022&page=1&per_page=10', $output);
    $this->assertStringContainsString('Live fetching was not requested, so nothing was sent.', $output);
    $this->assertStringContainsString('Add --live', $output);
    $this->assertStringContainsString('--file=PATH', $output);
    $this->assertStringContainsString('Nothing was stored.', $output);
    $this->assertNull($this->mockHandler->getLastRequest(), 'No request was made.');
  }

  /**
   * Tests that area codes may be typed in lowercase.
   */
  public function testAreaCodesAreMadeCapitalForConvenience(): void {
    [$code, $output] = $this->runCommand(['--indicators' => 'SP.POP.TOTL', '--areas' => 'bra, ind']);

    $this->assertSame(Command::SUCCESS, $code);
    $this->assertStringContainsString('/country/BRA;IND/indicator/SP.POP.TOTL', $output);
  }

  /**
   * Tests the preview of a saved response.
   */
  public function testPreviewsSavedResponse(): void {
    [$code, $output] = $this->runCommand([
      '--indicators' => 'SP.POP.TOTL',
      '--areas' => 'BRA',
      '--file' => self::fixturePath('observations-single-country.json'),
    ]);

    $this->assertSame(Command::SUCCESS, $code, $output);
    $this->assertStringContainsString('Input:    saved file', $output);
    $this->assertStringContainsString('Read:     ', $output);
    $this->assertStringNotContainsString('Fetched:', $output, 'A saved file was not fetched.');
    $this->assertStringContainsString('(no network used)', $output);
    $this->assertStringContainsString('Check:    passed, 0 errors, 0 warnings', $output);
    $this->assertStringContainsString('Paging:   page 1 of 1, 50 per page, 3 records in total', $output);
    $this->assertStringContainsString('Credit:   The World Bank', $output);
    $this->assertStringContainsString('CC BY 4.0', $output);
    $this->assertStringContainsString('Source:   id 2, last updated 2026-12-16', $output);
    $this->assertMatchesRegularExpression('/\| SP\.POP\.TOTL\s+\| BRA\s+\| 2025\s+\| 212812405\s+\|/', $output);
    $this->assertMatchesRegularExpression('/\| SP\.POP\.TOTL\s+\| BRA\s+\| 2023\s+\| 211140729\s+\|/', $output);
    $this->assertStringContainsString('Nothing was stored', $output);
    $this->assertStringNotContainsString('Response: HTTP', $output, 'A file has no HTTP status.');
    $this->assertNull($this->mockHandler->getLastRequest());
  }

  /**
   * Tests a live run, answered by the mock.
   */
  public function testLiveRun(): void {
    [$code, $output] = $this->runCommand(
      [
        '--indicators' => 'NY.GDP.MKTP.CD',
        '--areas' => 'BRA,IND',
        '--date' => '2019:2022',
        '--per-page' => '100',
        '--live' => TRUE,
      ],
      [self::jsonResponse(self::fixtureBody('observations-multi-country.json'))],
    );

    $this->assertSame(Command::SUCCESS, $code, $output);
    $this->assertStringContainsString('Sending the request', $output);
    $this->assertStringContainsString('Fetched:  ', $output);
    $this->assertStringNotContainsString('Input:', $output);
    $this->assertMatchesRegularExpression('/Response: HTTP 200 in \d+\.\d{2} seconds/', $output);
    $this->assertStringContainsString('Paging:   page 1 of 1, 100 per page, 8 records in total', $output);
    $this->assertStringContainsString('1951923942083.32', $output, 'A value is shown as the API sent it.');

    $sent = (string) $this->mockHandler->getLastRequest()?->getUri();
    $this->assertSame('https://api.worldbank.org/v2/country/BRA;IND/indicator/NY.GDP.MKTP.CD?format=json&date=2019:2022&page=1&per_page=100', $sent);
    $this->assertStringContainsString("Address:  $sent", $output, 'The address shown is the address requested.');
    $this->assertCount(0, $this->mockHandler, 'Exactly one request was made.');
  }

  /**
   * Tests that a missing value is shown as null, and a status is shown.
   */
  public function testShowsNullAndStatus(): void {
    [, $null_output] = $this->runCommand([
      '--indicators' => 'SP.POP.TOTL',
      '--areas' => 'BRA',
      '--file' => self::fixturePath('observations-null-value.json'),
    ]);
    [, $forecast_output] = $this->runCommand([
      '--indicators' => 'SP.POP.TOTL',
      '--areas' => 'BRA',
      '--file' => self::fixturePath('observations-forecast.json'),
    ]);

    $this->assertMatchesRegularExpression('/\| 2024\s+\| null\s+\|/', $null_output);
    $this->assertMatchesRegularExpression('/\| 2025\s+\| 212812405\s+\| F\s+\|/', $forecast_output);
  }

  /**
   * Tests that results with a warning say so.
   */
  public function testShowsWarnings(): void {
    [$code, $output] = $this->runCommand([
      '--indicators' => 'SP.POP.TOTL',
      '--areas' => 'BRA,XD',
      '--file' => self::fixturePath('observations-income-groups.json'),
    ]);

    $this->assertSame(Command::SUCCESS, $code);
    $this->assertStringContainsString('Warning: 3 observations were left out', $output);
    $this->assertStringContainsString('XD (High income) x1', $output);
  }

  /**
   * Tests the preview of areas, with their type.
   */
  public function testPreviewsAreas(): void {
    [$code, $output] = $this->runCommand([
      '--kind' => 'areas',
      '--areas' => 'ABW,AFE,AFG',
      '--file' => self::fixturePath('areas-sample.json'),
    ]);

    $this->assertSame(Command::SUCCESS, $code, $output);
    $this->assertStringContainsString('World Bank preview: areas', $output);
    $this->assertStringContainsString('/country/ABW;AFE;AFG?format=json', $output);
    $this->assertStringContainsString('page 1 of 99, 3 per page, 296 records in total (more pages follow)', $output);
    $this->assertMatchesRegularExpression('/\| AFE\s+\| Africa Eastern and Southern\s+\| aggregate\s+\|/', $output);
    $this->assertMatchesRegularExpression('/\| ABW\s+\| Aruba\s+\| country\s+\|/', $output);
  }

  /**
   * Tests that an area of unknown type is shown as unknown.
   */
  public function testUnknownAreaTypeIsShownAsUnknown(): void {
    [, $output] = $this->runCommand(['--kind' => 'areas', '--file' => self::fixturePath('areas-incomplete.json')]);

    $this->assertMatchesRegularExpression('/\| ABW\s+\| Aruba\s+\| unknown\s+\|/', $output);
    $this->assertSame(2, substr_count($output, 'Warning:'));
  }

  /**
   * Tests the preview of an indicator.
   */
  public function testPreviewsAnIndicator(): void {
    [$code, $output] = $this->runCommand([
      '--kind' => 'indicators',
      '--indicators' => 'SP.POP.TOTL',
      '--file' => self::fixturePath('indicator-population.json'),
    ]);

    $this->assertSame(Command::SUCCESS, $code, $output);
    $this->assertStringContainsString('/indicator/SP.POP.TOTL?format=json', $output);
    $this->assertStringContainsString('Population, total', $output);
    $this->assertStringContainsString('World Development Indicators', $output);
    $this->assertStringContainsString('Total population is based on the de facto', $output);
  }

  /**
   * Tests that an empty result is said to be empty.
   */
  public function testAnEmptyResultIsSaidToBeEmpty(): void {
    [$code, $output] = $this->runCommand([
      '--indicators' => 'SP.POP.TOTL',
      '--areas' => 'BRA',
      '--date' => '1800',
      '--file' => self::fixturePath('observations-empty.json'),
    ]);

    $this->assertSame(Command::SUCCESS, $code, 'An empty result is not a failure.');
    $this->assertStringContainsString('The result is empty', $output);
    $this->assertStringContainsString('Check:    passed, 0 errors, 0 warnings', $output);
    $this->assertStringContainsString('0 records in total', $output);
  }

  /**
   * Tests that only the first rows are shown.
   */
  public function testShowsOnlyTheFirstRows(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $record = $decoded[1][0];
    $decoded[1] = [];
    foreach (range(2000, 2024) as $year) {
      $decoded[1][] = array_merge($record, ['date' => (string) $year]);
    }
    $decoded[0]['total'] = 25;
    $path = $this->writeTemp('many.json', json_encode($decoded, JSON_THROW_ON_ERROR));

    [$code, $output] = $this->runCommand(['--indicators' => 'SP.POP.TOTL', '--areas' => 'BRA', '--file' => $path]);

    $this->assertSame(Command::SUCCESS, $code);
    $this->assertSame(PreviewCommand::PREVIEW_ROWS, preg_match_all('/\| SP\.POP\.TOTL\s+\| BRA/', $output));
    $this->assertStringContainsString('... and 15 more records on this page.', $output);
  }

  /**
   * Tests that text from the API cannot act as console formatting.
   */
  public function testTextFromTheApiIsPrintedAsText(): void {
    $decoded = self::fixtureDecoded('areas-sample.json');
    $decoded[1][0]['name'] = '<error>boom</error> <info>x</info>';
    $path = $this->writeTemp('tags.json', json_encode($decoded, JSON_THROW_ON_ERROR));

    [$code, $output] = $this->runCommand(['--kind' => 'areas', '--file' => $path]);

    $this->assertSame(Command::SUCCESS, $code);
    $this->assertStringContainsString('<error>boom</error> <info>x</info>', $output);
  }

  /**
   * Tests that a response with problems is refused, and the problems listed.
   */
  public function testShowsValidationProblems(): void {
    $decoded = self::fixtureDecoded('observations-single-country.json');
    $decoded[1][0]['date'] = 'bad';
    $decoded[1][1]['value'] = 'text';
    $decoded[1][2]['country'] = NULL;
    $path = $this->writeTemp('bad.json', json_encode($decoded, JSON_THROW_ON_ERROR));

    [$code, $output] = $this->runCommand(['--indicators' => 'SP.POP.TOTL', '--areas' => 'BRA', '--file' => $path]);

    $this->assertSame(Command::FAILURE, $code);
    $this->assertStringContainsString('The response cannot be used.', $output);
    $this->assertStringContainsString('and 2 more problems', $output);
    $this->assertStringContainsString('- [1][0].date: The observation period is not valid', $output);
    $this->assertStringContainsString('- [1][1].value: The value must be a number or null', $output);
    $this->assertStringContainsString('- [1][2].country.id: The record has no valid area identifier', $output);
    $this->assertStringContainsString('Nothing was stored.', $output);
    $this->assertStringNotContainsString('Paging:', $output, 'Nothing is shown from a response that failed.');
  }

  /**
   * Tests that a saved file that is not JSON is refused with a reason.
   */
  public function testRefusesFileThatIsNotJson(): void {
    [$code, $output] = $this->runCommand([
      '--indicators' => 'SP.POP.TOTL',
      '--areas' => 'BRA',
      '--file' => self::fixturePath('malformed-truncated.json'),
    ]);

    $this->assertSame(Command::FAILURE, $code);
    $this->assertStringContainsString('not valid JSON', $output);
  }

  /**
   * Tests that the error the API sent with HTTP 200 is shown as an error.
   */
  public function testShowsAnApiError(): void {
    [$code, $output] = $this->runCommand(
      ['--indicators' => 'NOT.A.REAL.CODE', '--areas' => 'BRA', '--live' => TRUE],
      [self::jsonResponse(self::fixtureBody('error-invalid-value.json'))],
    );

    $this->assertSame(Command::FAILURE, $code);
    $this->assertStringContainsString('The response cannot be used.', $output);
    $this->assertStringContainsString('The API reported error 120 (Invalid value)', $output);
    $this->assertStringNotContainsString('The result is empty', $output, 'An error is never shown as empty data.');
    $this->assertStringNotContainsString('Paging:', $output);
  }

  /**
   * Tests that a server fault is shown with advice on retrying.
   */
  public function testShowsServerFault(): void {
    [$code, $output] = $this->runCommand(
      ['--indicators' => 'SP.POP.TOTL', '--areas' => 'BRA', '--live' => TRUE],
      [new Response(502, [], '<html>Bad gateway</html>')],
    );

    $this->assertSame(Command::FAILURE, $code);
    $this->assertStringContainsString('The request failed.', $output);
    $this->assertStringContainsString('HTTP 502', $output);
    $this->assertStringContainsString('Trying again later could work.', $output);
  }

  /**
   * Tests that a failed connection is shown with advice on retrying.
   */
  public function testShowsConnectionFailure(): void {
    [$code, $output] = $this->runCommand(
      ['--indicators' => 'SP.POP.TOTL', '--areas' => 'BRA', '--live' => TRUE],
      [new ConnectException('cURL error 28: Operation timed out', new Request('GET', 'https://api.worldbank.org/v2/x'))],
    );

    $this->assertSame(Command::FAILURE, $code);
    $this->assertStringContainsString('could not be reached', $output);
    $this->assertStringContainsString('Operation timed out', $output);
    $this->assertStringContainsString('Trying again later could work.', $output);
  }

  /**
   * Tests that a request that is not acceptable is refused with the reasons.
   *
   * @param array<string, mixed> $input
   *   The options.
   * @param string $message
   *   Text the output must contain.
   */
  #[DataProvider('refusedInput')]
  public function testRefusesBadInput(array $input, string $message): void {
    [$code, $output] = $this->runCommand($input);

    $this->assertSame(Command::INVALID, $code, $output);
    $this->assertStringContainsString($message, $output);
    $this->assertNull($this->mockHandler->getLastRequest(), 'Nothing was sent.');
    $this->assertStringNotContainsString('Nothing was stored', $output, 'The command stopped before it did anything.');
  }

  /**
   * Provides command lines that must be refused.
   *
   * @return array<string, array{0: array<string, mixed>, 1: string}>
   *   The cases.
   */
  public static function refusedInput(): array {
    $ok = ['--indicators' => 'SP.POP.TOTL', '--areas' => 'BRA'];
    return [
      'a path in an area code' => [
        ['--indicators' => 'SP.POP.TOTL', '--areas' => 'bra/../x'],
        'The area code "BRA/../X" is not valid',
      ],
      'a query in an indicator code' => [
        ['--indicators' => 'SP.POP.TOTL?x=1', '--areas' => 'BRA'],
        'The indicator code "SP.POP.TOTL?x=1" is not valid',
      ],
      'no indicator' => [['--areas' => 'BRA'], 'At least one indicator code is required'],
      'no area' => [['--indicators' => 'SP.POP.TOTL'], 'At least one area code is required'],
      'several indicators and no source' => [
        ['--indicators' => 'A.B,C.D', '--areas' => 'BRA'],
        'needs the "source" option',
      ],
      'a source that is not a number' => [$ok + ['--source' => 'two'], '--source must be a whole number'],
      'a page that is not a number' => [$ok + ['--page' => 'abc'], '--page must be a whole number'],
      'page 0' => [$ok + ['--page' => '0'], 'The page number must be between'],
      'a page size over the limit' => [$ok + ['--per-page' => '99999'], 'The page size must be between'],
      'an unknown kind' => [$ok + ['--kind' => 'weather'], 'The kind must be'],
      'a date with three parts' => [$ok + ['--date' => '2018:2019:2020'], 'one period or two periods'],
      'a date that is not a period' => [$ok + ['--date' => 'lastyear'], 'The first period "lastyear" is not valid'],
      'an empty item in a list' => [
        ['--indicators' => 'SP.POP.TOTL', '--areas' => 'BRA,,IND'],
        'The list for --areas has an empty item',
      ],
      'areas described with an indicator' => [
        ['--kind' => 'areas', '--indicators' => 'SP.POP.TOTL'],
        'A request for areas cannot name indicators',
      ],
      'both live and a file' => [$ok + ['--live' => TRUE, '--file' => 'x.json'], 'either --live or --file'],
      'a file that does not exist' => [$ok + ['--file' => '/no/such/response.json'], 'does not exist or cannot be read'],
      'a directory instead of a file' => [$ok + ['--file' => '/tmp'], 'does not exist or cannot be read'],
    ];
  }

  /**
   * Tests that no entity is created, changed or deleted by any outcome.
   */
  public function testNeverWritesAnEntity(): void {
    $before = $this->counts();
    $this->assertSame(['oda_area' => 0, 'oda_indicator' => 0, 'oda_observation' => 0], $before);

    $this->runCommand(['--indicators' => 'SP.POP.TOTL', '--areas' => 'BRA']);
    $this->runCommand([
      '--indicators' => 'SP.POP.TOTL',
      '--areas' => 'BRA',
      '--file' => self::fixturePath('observations-single-country.json'),
    ]);
    $this->runCommand(['--kind' => 'areas', '--file' => self::fixturePath('areas-sample.json')]);
    $this->runCommand([
      '--kind' => 'indicators',
      '--indicators' => 'SP.POP.TOTL',
      '--file' => self::fixturePath('indicator-population.json'),
    ]);
    $this->runCommand([
      '--indicators' => 'SP.POP.TOTL',
      '--areas' => 'BRA',
      '--file' => self::fixturePath('malformed-truncated.json'),
    ]);
    $this->runCommand(['--indicators' => 'x y', '--areas' => 'BRA']);
    $this->runCommand(
      ['--indicators' => 'NY.GDP.MKTP.CD', '--areas' => 'BRA,IND', '--live' => TRUE],
      [self::jsonResponse(self::fixtureBody('observations-multi-country.json'))],
    );
    $this->runCommand(['--indicators' => 'X.Y', '--areas' => 'BRA', '--live' => TRUE], [self::jsonResponse(self::fixtureBody('error-invalid-value.json'))]);

    $this->assertSame($before, $this->counts(), 'No area, indicator or observation was stored.');
  }

  /**
   * Writes a file in the test's own temporary directory.
   */
  private function writeTemp(string $name, string $contents): string {
    $path = $this->siteDirectory . '/' . $name;
    file_put_contents($path, $contents);
    return $path;
  }

}
