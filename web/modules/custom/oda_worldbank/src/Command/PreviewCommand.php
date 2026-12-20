<?php

declare(strict_types=1);

namespace Drupal\oda_worldbank\Command;

use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\DataProviderManager;
use Drupal\oda_core\Exception\DataProviderException;
use Drupal\oda_core\Exception\InvalidRequestException;
use Drupal\oda_core\Exception\InvalidResponseException;
use Drupal\oda_core\Exception\TransportException;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\DataRequest;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\RawResponse;
use Drupal\oda_worldbank\WorldBank\Client;
use Drupal\oda_worldbank\WorldBank\Normalizer;
use Drupal\oda_worldbank\WorldBank\UrlBuilder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows what the World Bank provider would fetch and how it normalizes it.
 *
 * It is a read-only tool for looking at data. It never creates or changes an
 * area, indicator or observation, and it does not start an import.
 *
 * Nothing is requested from the internet unless --live is given. Without it,
 * the command prints the address it would use and explains how to continue.
 * With --file it replays a response that was saved earlier, offline.
 */
#[AsCommand(
  name: 'oda:worldbank:preview',
  description: 'Preview World Bank data: the address, the response and the normalized result. Stores nothing.',
)]
final class PreviewCommand extends Command {

  /**
   * How many records of the result are shown.
   */
  public const PREVIEW_ROWS = 10;

  /**
   * How many validation problems are listed.
   */
  public const PREVIEW_PROBLEMS = 10;

  /**
   * The largest saved response file that is read, in bytes.
   */
  public const MAX_FILE_BYTES = Client::MAX_BODY_BYTES;

  /**
   * Constructs the command.
   *
   * @param \Drupal\oda_core\DataProviderManager $providers
   *   The data provider plugin manager.
   */
  public function __construct(private readonly DataProviderManager $providers) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->setHelp(<<<'TEXT'
        Shows the address that would be requested, and, with --live or --file, the
        response and what it becomes after validation and normalization.

        Nothing is stored. Nothing is requested from the internet unless --live is
        given.

          # Only show the address:
          oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA,IND --date=2020:2022

          # Send the request to the World Bank API (it can take a minute):
          oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA,IND --date=2020:2022 --live

          # Replay a saved response, offline:
          oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA --file=response.json

          # Area descriptions (countries and aggregates), or one indicator's description:
          oda:worldbank:preview --kind=areas --areas=BRA,WLD --live
          oda:worldbank:preview --kind=indicators --indicators=SP.POP.TOTL --live

        Several indicators in one request need --source (2 is World Development
        Indicators).
        TEXT)
      ->addOption('kind', NULL, InputOption::VALUE_REQUIRED, 'What to preview: observations, areas or indicators.', 'observations')
      ->addOption('indicators', NULL, InputOption::VALUE_REQUIRED, 'Indicator codes, separated by commas, for example SP.POP.TOTL.')
      ->addOption('areas', NULL, InputOption::VALUE_REQUIRED, 'Area codes, separated by commas, for example BRA,IND, or "all". For --kind=areas they are optional.')
      ->addOption('date', NULL, InputOption::VALUE_REQUIRED, 'A year such as 2022, a range such as 2018:2022, or quarters and months such as 2022Q1, 2022M01.')
      ->addOption('source', NULL, InputOption::VALUE_REQUIRED, 'The World Bank source ID, for example 2. Needed for more than one indicator.')
      ->addOption('page', NULL, InputOption::VALUE_REQUIRED, 'The page number.', '1')
      ->addOption('per-page', NULL, InputOption::VALUE_REQUIRED, 'Records per page.', '10')
      ->addOption('live', NULL, InputOption::VALUE_NONE, 'Send the request to the World Bank API. Without it, nothing is requested.')
      ->addOption('file', NULL, InputOption::VALUE_REQUIRED, 'Read a saved response from this file instead of the network.');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    try {
      $request = $this->buildRequest($input);
      $live = (bool) $input->getOption('live');
      $file = $input->getOption('file');
      $file = is_string($file) && $file !== '' ? $file : NULL;
      if ($live && $file !== NULL) {
        throw new \InvalidArgumentException('Use either --live or --file, not both.');
      }
      // A file that cannot be read is a mistake in the command line, so it is
      // reported with the other input problems, before anything else happens.
      $saved = $file !== NULL ? $this->readFile($file) : NULL;
    }
    catch (\InvalidArgumentException $e) {
      $output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
      return Command::INVALID;
    }

    $provider = $this->providers->createInstance(Normalizer::PROVIDER_ID);
    if (!$provider instanceof DataProviderInterface) {
      $output->writeln('<error>The World Bank provider is not available.</error>');
      return Command::FAILURE;
    }

    $output->writeln(sprintf('<info>World Bank preview: %s</info>', $request->kind->value));
    try {
      $url = $provider->getRequestUrl($request);
    }
    catch (InvalidRequestException $e) {
      $output->writeln('<error>The request is not valid:</error>');
      foreach ($e->problems as $problem) {
        $output->writeln('  - ' . OutputFormatter::escape($problem));
      }
      return Command::INVALID;
    }
    $output->writeln('Address:  ' . OutputFormatter::escape($url));

    if (!$live && $file === NULL) {
      $output->writeln('');
      $output->writeln('<comment>Live fetching was not requested, so nothing was sent.</comment>');
      $output->writeln('Add --live to send this request to the World Bank API, or --file=PATH to preview a saved response.');
      $output->writeln('Nothing was stored.');
      return Command::SUCCESS;
    }

    try {
      if ($file !== NULL) {
        $response = $provider->parseResponse($request->kind, $saved, $file);
        $output->writeln('Input:    saved file ' . OutputFormatter::escape($file) . ' (no network used)');
      }
      else {
        $output->writeln('Sending the request. An uncached request can take a minute or more...');
        $response = $provider->fetch($request);
      }
      $this->printResponse($output, $response, $file === NULL);
      $this->printResult($output, $provider->normalize($response), $file !== NULL);
    }
    catch (InvalidResponseException $e) {
      return $this->failure($output, 'The response cannot be used.', $e, $e->validation !== NULL ? $this->problemLines($e) : []);
    }
    catch (TransportException $e) {
      $retry = $e->isRetryable() ? 'Trying again later could work.' : 'Trying again without a change will not help.';
      return $this->failure($output, 'The request failed.', $e, [$retry]);
    }
    catch (DataProviderException $e) {
      return $this->failure($output, 'The preview failed.', $e, []);
    }

    $output->writeln('');
    $output->writeln('Nothing was stored: this command does not write to the database.');
    return Command::SUCCESS;
  }

  /**
   * Turns the command line options into a request.
   *
   * @throws \InvalidArgumentException
   *   If an option has a form that cannot be read at all. Whether the values
   *   are acceptable to the provider is checked later, by the provider.
   */
  private function buildRequest(InputInterface $input): DataRequest {
    $kind = DataKind::tryFrom($this->text($input->getOption('kind')));
    if ($kind === NULL) {
      throw new \InvalidArgumentException('The kind must be "observations", "areas" or "indicators".');
    }

    $areas = array_map(
      static fn (string $code): string => strtolower($code) === UrlBuilder::ALL_AREAS ? UrlBuilder::ALL_AREAS : strtoupper($code),
      $this->codes($input->getOption('areas'), 'areas'),
    );
    $indicators = $this->codes($input->getOption('indicators'), 'indicators');

    $from = NULL;
    $to = NULL;
    $date = $this->text($input->getOption('date'));
    if ($date !== '') {
      $parts = explode(':', $date);
      if (count($parts) > 2) {
        throw new \InvalidArgumentException('The date must be one period or two periods separated by a colon, such as 2018:2022.');
      }
      [$from, $to] = [$parts[0], $parts[1] ?? NULL];
    }

    $options = [];
    $source = $this->text($input->getOption('source'));
    if ($source !== '') {
      $options[UrlBuilder::OPTION_SOURCE] = $this->whole($source, 'source');
    }

    return new DataRequest(
      $kind,
      $areas,
      $indicators,
      $from,
      $to,
      $this->whole($this->text($input->getOption('page')), 'page'),
      $this->whole($this->text($input->getOption('per-page')), 'per-page'),
      $options,
    );
  }

  /**
   * Returns an option value as text, or an empty string when it is not set.
   */
  private function text(mixed $value): string {
    return is_string($value) ? trim($value) : '';
  }

  /**
   * Splits a comma-separated option into codes.
   *
   * @return list<string>
   *   The codes. Empty when the option is not set.
   *
   * @throws \InvalidArgumentException
   *   If the list has an empty item.
   */
  private function codes(mixed $value, string $name): array {
    $text = $this->text($value);
    if ($text === '') {
      return [];
    }
    $codes = array_map('trim', explode(',', $text));
    if (in_array('', $codes, TRUE)) {
      throw new \InvalidArgumentException(sprintf('The list for --%s has an empty item.', $name));
    }
    return $codes;
  }

  /**
   * Reads a whole number from an option.
   *
   * @throws \InvalidArgumentException
   *   If the text is not a whole number.
   */
  private function whole(string $text, string $name): int {
    if (preg_match('/^\d{1,9}$/', $text) !== 1) {
      throw new \InvalidArgumentException(sprintf('--%s must be a whole number.', $name));
    }
    return (int) $text;
  }

  /**
   * Reads a saved response file.
   *
   * @throws \InvalidArgumentException
   *   If the file cannot be read or is too large.
   */
  private function readFile(string $path): string {
    if (!is_file($path) || !is_readable($path)) {
      throw new \InvalidArgumentException(sprintf('The file "%s" does not exist or cannot be read.', $path));
    }
    $size = filesize($path);
    if ($size === FALSE || $size > self::MAX_FILE_BYTES) {
      throw new \InvalidArgumentException(sprintf('The file "%s" is larger than %d bytes.', $path, self::MAX_FILE_BYTES));
    }
    $body = file_get_contents($path);
    if ($body === FALSE) {
      throw new \InvalidArgumentException(sprintf('The file "%s" could not be read.', $path));
    }
    return $body;
  }

  /**
   * Prints the status line of a response.
   */
  private function printResponse(OutputInterface $output, RawResponse $response, bool $live): void {
    if ($live) {
      $output->writeln(sprintf('Response: HTTP %d in %.2f seconds', $response->statusCode, $response->elapsed));
    }
    $output->writeln(sprintf('Check:    passed, %d errors, %d warnings', $response->validation->countErrors(), $response->validation->countWarnings()));
  }

  /**
   * Prints the normalized result.
   */
  private function printResult(OutputInterface $output, NormalizedResult $result, bool $fromFile): void {
    $paging = $result->pagination;
    $output->writeln(sprintf(
      'Paging:   page %d of %d, %d per page, %d records in total%s',
      $paging->page,
      $paging->pages,
      $paging->perPage,
      $paging->total,
      $paging->hasNextPage() ? ' (more pages follow)' : '',
    ));

    $provenance = $result->provenance;
    $output->writeln('Credit:   ' . OutputFormatter::escape($provenance->attribution));
    $output->writeln('Licence:  ' . OutputFormatter::escape((string) $provenance->license));
    $output->writeln('Source:   id ' . OutputFormatter::escape($provenance->sourceId ?? 'not given') . ', last updated ' . OutputFormatter::escape($provenance->sourceLastUpdated ?? 'not given'));
    // A saved file was not fetched now, so the time is when it was read.
    $output->writeln(($fromFile ? 'Read:     ' : 'Fetched:  ') . gmdate('Y-m-d H:i:s', $provenance->fetchedAt) . ' UTC');

    foreach ($result->warnings as $warning) {
      $output->writeln('<comment>Warning: ' . OutputFormatter::escape($warning) . '</comment>');
    }

    [$headers, $rows] = match ($result->kind) {
      DataKind::Observations => [
        ['indicator', 'area', 'period', 'value', 'status'],
        array_map(fn (array $row): array => [
          $row['indicator'],
          $row['area'],
          $row['period'],
          $this->value($row['value']),
          $row['obs_status'],
        ], $result->observations),
      ],
      DataKind::Areas => [
        ['code', 'name', 'type'],
        array_map(fn (array $row): array => [$row['code'], $row['name'], $row['type'] ?? 'unknown'], $result->areas),
      ],
      DataKind::Indicators => [
        ['code', 'name', 'source', 'description'],
        array_map(fn (array $row): array => [
          $row['code'],
          $row['name'],
          $row['source'] ?? 'not given',
          $this->clip($row['description'] ?? 'not given'),
        ], $result->indicators),
      ],
    };

    $output->writeln('');
    if ($rows === []) {
      $output->writeln('The result is empty: the API has no records for this request.');
      return;
    }

    $shown = array_slice($rows, 0, self::PREVIEW_ROWS);
    $table = new Table($output);
    $table->setHeaders($headers);
    $table->setRows(array_map(static fn (array $row): array => array_map(static fn (string $cell): string => OutputFormatter::escape($cell), $row), $shown));
    $table->render();
    if (count($rows) > count($shown)) {
      $output->writeln(sprintf('... and %d more records on this page.', count($rows) - count($shown)));
    }
  }

  /**
   * Prints a failure and returns the exit code.
   *
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   * @param string $headline
   *   A short statement of what went wrong.
   * @param \Throwable $e
   *   The error.
   * @param list<string> $details
   *   Extra lines to print under the error.
   */
  private function failure(OutputInterface $output, string $headline, \Throwable $e, array $details): int {
    $output->writeln('<error>' . OutputFormatter::escape($headline) . '</error>');
    $output->writeln(OutputFormatter::escape($e->getMessage()));
    foreach ($details as $line) {
      $output->writeln('  ' . OutputFormatter::escape($line));
    }
    $output->writeln('Nothing was stored.');
    return Command::FAILURE;
  }

  /**
   * Lists the validation problems of a failed response.
   *
   * @return list<string>
   *   One line per problem, and a line for those not shown.
   */
  private function problemLines(InvalidResponseException $e): array {
    $validation = $e->validation;
    if ($validation === NULL) {
      return [];
    }
    $lines = [];
    foreach (array_slice($validation->getErrors(), 0, self::PREVIEW_PROBLEMS) as $issue) {
      $lines[] = '- ' . $issue;
    }
    $hidden = $validation->countErrors() - count($lines);
    if ($hidden > 0) {
      $lines[] = sprintf('... and %d more problems.', $hidden);
    }
    return $lines;
  }

  /**
   * Shows a value as the API sent it. Missing values show as "null".
   */
  private function value(int|float|null $value): string {
    return json_encode($value, JSON_THROW_ON_ERROR);
  }

  /**
   * Shortens long text for a table cell.
   */
  private function clip(string $text): string {
    $flat = preg_replace('/\s+/', ' ', $text) ?? $text;
    return mb_strlen($flat) > 60 ? mb_substr($flat, 0, 60) . '...' : $flat;
  }

}
