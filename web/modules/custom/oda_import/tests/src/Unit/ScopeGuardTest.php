<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_import\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Guards the boundary of this module after the record of import runs.
 *
 * The module synchronizes metadata, plans imports, runs them from a queue, and
 * now records each run. That is more than the earlier tasks allowed, so this
 * guard was re-aimed rather than relaxed: everything that is now legitimate is
 * allowed **in one named file each**, and forbidden everywhere else. Creating
 * an area or an indicator is still the synchronizer's alone, writing an
 * observation is the importer's alone, touching the queue is the queue
 * service's and the worker's alone, and writing the record of a run is the run
 * storage's alone.
 *
 * Still forbidden outright: cron, batches, deleting anything but a run's own
 * records, the static service container, and the name of any one provider. The
 * module works with whatever implements the neutral contract of oda_core.
 *
 * This is a plain text search, so it is blunt on purpose. A legitimate need
 * shows up as a failure here, and then this list is the place to discuss it.
 */
#[Group('oda_import')]
class ScopeGuardTest extends UnitTestCase {

  /**
   * The one file that may create Area and Indicator entities.
   */
  private const WRITER = 'src/Sync/MetadataSynchronizer.php';

  /**
   * The one file that may write observations.
   */
  private const IMPORTER = 'src/Run/ObservationImporter.php';

  /**
   * The one file that may use a queue.
   */
  private const QUEUE = 'src/Queue/ImportQueue.php';

  /**
   * The one queue worker plugin.
   */
  private const WORKER = 'src/Plugin/QueueWorker/ObservationImportWorker.php';

  /**
   * The one file that writes the record of a run and of its requests.
   */
  private const RUNS = 'src/ImportRunStorage.php';

  /**
   * Text that must not appear in this module's code at all, and why.
   */
  private const FORBIDDEN = [
    'hook_cron' => 'cron is a later task',
    'CronInterface' => 'cron is a later task',
    "Hook('cron'" => 'cron is a later task',
    'batch_set(' => 'batches are a later task',
    'BatchBuilder' => 'batches are a later task',
    '->normalize(' => 'an import places rows with the plan, so it uses normalizeWithMetadata()',
    'oda_core\\Entity\\Observation' => 'observations are written in bulk, never as entities one by one',
    'Drupal::service' => 'no static service lookups: use injection',
    'oda_worldbank' => 'the module must not know any one provider',
    'worldbank' => 'the module must not know any one provider',
    'WorldBank' => 'the module must not know any one provider',
    'World Bank' => 'the module must not know any one provider',
  ];

  /**
   * Text that is allowed in the named files only, and nowhere else.
   *
   * @var array<string, list<string>>
   */
  private const ALLOWED_IN = [
    // Deleting. Only a run's own request records are ever deleted, and only
    // when the run itself is deleted: Drupal makes no foreign keys, so nothing
    // else would.
    '->delete(' => [self::RUNS],
    // Writing observations.
    'upsertMultiple' => [self::IMPORTER],
    'ObservationStorage' => [self::IMPORTER],
    "'oda_observation'" => [self::IMPORTER],
    '"oda_observation"' => [self::IMPORTER],
    // Asking a provider for data, and placing what it sent.
    '->fetch(' => [self::IMPORTER],
    '->normalizeWithMetadata(' => [self::IMPORTER],
    // An install hook has no constructor to inject services into, so it is the
    // one place the static container is the way to reach them.
    '\\Drupal::' => ['oda_import.install'],
    // The record of a run. Its tables are written by one class and read by the
    // few that need it. Nothing else touches them.
    // The queue and the sweeper only name the entity type to ask for its
    // storage. They never write the table: the run storage does.
    'oda_import_run' => [
      self::RUNS,
      'src/Entity/ImportRun.php',
      'src/ImportRunStorageSchema.php',
      'src/Queue/ImportQueue.php',
      'src/Run/RunSweeper.php',
      'oda_import.install',
    ],
    'oda_import_run_request' => [self::RUNS, 'oda_import.install'],
    // The queue itself.
    'QueueFactory' => [self::QUEUE],
    'QueueInterface' => [self::QUEUE],
    '@queue' => [self::QUEUE, 'oda_import.services.yml'],
    'QueueWorker' => [self::WORKER],
    'DelayedRequeueException' => [self::WORKER],
  ];

  /**
   * Returns the module's PHP source and configuration files.
   *
   * @return array<string, string>
   *   The contents, keyed by path relative to the module.
   */
  private static function files(): array {
    $root = dirname(__DIR__, 3);
    $files = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
        $files[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
      }
    }
    foreach (glob($root . '/*.{yml,module,install}', GLOB_BRACE) ?: [] as $path) {
      $files[basename($path)] = (string) file_get_contents($path);
    }
    ksort($files);
    return $files;
  }

  /**
   * Removes comments, so that only code is searched.
   *
   * Comments may explain what the module does not do, and must be allowed to.
   * PHP files are split into tokens by PHP itself. YAML files lose the text
   * after a hash sign.
   */
  private static function code(string $path, string $contents): string {
    if (str_ends_with($path, '.php')) {
      $code = '';
      foreach (\PhpToken::tokenize($contents) as $token) {
        if (!$token->is([T_COMMENT, T_DOC_COMMENT])) {
          $code .= $token->text;
        }
      }
      return $code;
    }
    return preg_replace('/#[^\n]*/', '', $contents) ?? $contents;
  }

  /**
   * Finds the forbidden text in some files.
   *
   * @param array<string, string> $files
   *   The contents, keyed by path.
   *
   * @return list<string>
   *   One sentence for each hit.
   */
  private static function violations(array $files): array {
    $found = [];
    foreach ($files as $path => $contents) {
      $code = self::code($path, $contents);
      foreach (self::FORBIDDEN as $needle => $why) {
        if (str_contains($code, $needle)) {
          $found[] = "$path contains \"$needle\": $why.";
        }
      }
      foreach (self::ALLOWED_IN as $needle => $allowed) {
        if (str_contains($code, $needle) && !in_array($path, $allowed, TRUE)) {
          $found[] = sprintf('%s contains "%s", which belongs in %s only.', $path, $needle, implode(' or ', $allowed));
        }
      }
    }
    return $found;
  }

  /**
   * Tests that the guard looks at the files it should.
   */
  public function testGuardSeesTheModule(): void {
    $files = self::files();

    $this->assertArrayHasKey(self::WRITER, $files);
    $this->assertArrayHasKey(self::IMPORTER, $files);
    $this->assertArrayHasKey(self::QUEUE, $files);
    $this->assertArrayHasKey(self::WORKER, $files);
    $this->assertArrayHasKey('oda_import.info.yml', $files);
    $this->assertArrayHasKey('oda_import.services.yml', $files);
    $this->assertGreaterThanOrEqual(20, count($files));
  }

  /**
   * Tests that nothing strays outside what this milestone allows.
   */
  public function testNothingStraysOutsideTheMilestone(): void {
    $this->assertSame([], self::violations(self::files()), 'M3 Task 4 stops at importing from a queue.');
  }

  /**
   * Tests that only two classes save an entity, and which.
   */
  public function testOnlyTwoClassesSave(): void {
    $savers = [];
    foreach (self::files() as $path => $contents) {
      if (str_contains(self::code($path, $contents), '->save(')) {
        $savers[] = $path;
      }
    }

    $this->assertSame([self::RUNS, self::WRITER], $savers, 'The synchronizer saves areas and indicators, and the run storage saves runs.');
  }

  /**
   * Tests that the run storage names its own two tables and no other.
   */
  public function testRunStorageNamesOnlyItsOwnTables(): void {
    $code = self::code(self::RUNS, self::files()[self::RUNS]);

    preg_match_all('/[\'"](oda_[a-z_]+)[\'"]/', $code, $matches);
    $names = array_values(array_unique($matches[1]));
    sort($names);
    $this->assertSame(['oda_import_run', 'oda_import_run_request'], $names);
    $this->assertStringNotContainsString('oda_observation', $code);
    $this->assertStringNotContainsString('oda_area', $code);
    $this->assertStringNotContainsString('oda_indicator', $code);
  }

  /**
   * Tests that the synchronizer writes areas and indicators and nothing else.
   */
  public function testSynchronizerNamesOnlyAreasAndIndicators(): void {
    $code = self::code(self::WRITER, self::files()[self::WRITER]);

    preg_match_all('/[\'"](oda_[a-z_]+)[\'"]/', $code, $matches);
    $this->assertSame(['oda_area', 'oda_indicator'], array_values(array_unique($matches[1])));
  }

  /**
   * Tests that the importer touches the observation table and no other.
   */
  public function testImporterNamesOnlyObservations(): void {
    $code = self::code(self::IMPORTER, self::files()[self::IMPORTER]);

    preg_match_all('/[\'"](oda_[a-z_]+)[\'"]/', $code, $matches);
    $this->assertSame(['oda_observation'], array_values(array_unique($matches[1])));
  }

  /**
   * Tests that the module only depends on oda_core.
   */
  public function testDependsOnlyOnOdaCore(): void {
    $info = (string) file_get_contents(dirname(__DIR__, 3) . '/oda_import.info.yml');

    preg_match_all('/^\s+-\s+(\S+)\s*$/m', $info, $matches);
    $this->assertSame(['oda_core:oda_core'], $matches[1]);
  }

  /**
   * Tests that the module declares exactly its services, and no provider.
   */
  public function testDeclaresItsServicesOnly(): void {
    $services = (string) file_get_contents(dirname(__DIR__, 3) . '/oda_import.services.yml');

    preg_match_all('/^  ([a-z_.]+):\s*$/m', $services, $matches);
    $this->assertSame([
      'logger.channel.oda_import',
      'oda_import.metadata_synchronizer',
      'oda_import.planner',
      'oda_import.task_codec',
      'oda_import.retry_policy',
      'oda_import.queue',
      'oda_import.run_sweeper',
      'oda_import.observation_importer',
    ], $matches[1]);
    $this->assertStringNotContainsString('worldbank', $services);
  }

  /**
   * Tests that the module has no hooks, routes or configuration.
   *
   * It has one entity now, the import run, one plugin, the queue worker, and
   * an install file for the table that holds the record of each request. Those
   * are all it has.
   */
  public function testHasNoHooksRoutesOrConfig(): void {
    $root = dirname(__DIR__, 3);

    $this->assertFileDoesNotExist($root . '/oda_import.module');
    $this->assertFileDoesNotExist($root . '/oda_import.routing.yml');
    $this->assertFileDoesNotExist($root . '/oda_import.permissions.yml');
    $this->assertDirectoryDoesNotExist($root . '/src/Hook');
    $this->assertDirectoryDoesNotExist($root . '/src/Commands');
    $this->assertDirectoryDoesNotExist($root . '/config');

    $plugins = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src/Plugin', \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
        $plugins[] = substr($file->getPathname(), strlen($root) + 1);
      }
    }
    $this->assertSame([self::WORKER], $plugins, 'The queue worker is the only plugin.');

    $entities = [];
    foreach (glob($root . '/src/Entity/*.php') ?: [] as $path) {
      $entities[] = substr($path, strlen($root) + 1);
    }
    $this->assertSame(['src/Entity/ImportRun.php'], $entities, 'The import run is the only entity.');
  }

  /**
   * Tests that the install file holds a schema and one update, and no more.
   *
   * It may make the table of each request's record and install the entity type
   * for a site that had the module before runs existed. Anything else in an
   * install file would change the database in a way nobody reviewed.
   */
  public function testInstallFileHoldsOnlyTheTableAndItsUpdate(): void {
    $install = (string) file_get_contents(dirname(__DIR__, 3) . '/oda_import.install');

    preg_match_all('/^function (\w+)\(/m', $install, $matches);
    $this->assertSame(['oda_import_schema', 'oda_import_update_10001'], $matches[1]);
    $this->assertStringNotContainsString('hook_install', $install);
    $this->assertStringNotContainsString('hook_uninstall', $install);
    $this->assertStringNotContainsString('dropTable', $install);
    $this->assertStringNotContainsString('oda_observation', $install);
    $this->assertStringNotContainsString('oda_area', $install);
    $this->assertStringNotContainsString('oda_indicator', $install);
  }

  /**
   * Tests that this guard can actually see a violation.
   *
   * A guard that cannot fail proves nothing.
   */
  public function testTheGuardWorks(): void {
    $found = implode("\n", self::violations([
      'src/Bad.php' => '<?php $this->queue->fetch($request); $x = new BatchBuilder(); $db->delete("oda_import_run_request");',
      'src/AlsoBad.php' => '<?php $storage = $this->entityTypeManager->getStorage("oda_observation"); $storage->upsertMultiple($rows);',
      'src/Fine.php' => "<?php\n// This does not call upsertMultiple(): the importer does.\n/** Not a QueueWorker, and not the World Bank. */\n\$x = 1;",
      'bad.services.yml' => "services:\n  a:\n    arguments: ['@queue']",
      'fine.services.yml' => "services:\n  # Not @queue.\n  a: {}",
    ]));

    $this->assertStringContainsString('src/Bad.php contains "BatchBuilder"', $found);
    $this->assertStringContainsString('src/Bad.php contains "->delete(", which belongs in src/ImportRunStorage.php only', $found);
    $this->assertStringContainsString('src/Bad.php contains "oda_import_run_request", which belongs in', $found);
    $this->assertStringContainsString('src/Bad.php contains "->fetch("', $found);
    $this->assertStringContainsString('src/AlsoBad.php contains "upsertMultiple"', $found);
    $this->assertStringContainsString('src/AlsoBad.php contains ""oda_observation""', $found);
    $this->assertStringNotContainsString('src/Fine.php', $found);
    $this->assertStringContainsString('bad.services.yml contains "@queue"', $found);
    $this->assertStringNotContainsString('fine.services.yml', $found);
  }

}
