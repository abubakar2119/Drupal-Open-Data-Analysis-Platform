<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_worldbank\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Guards the boundary of this module: it fetches data, it does not store it.
 *
 * Importing belongs to oda_import. If code in this module ever starts to write
 * entities, use storage, queues or cron, one of these tests fails, and the
 * change has to be made deliberately and in the right module.
 *
 * This is a plain text search, so it is blunt on purpose. A legitimate need
 * would show up as a failure here, and then the list below is the place to
 * discuss it.
 */
#[Group('oda_worldbank')]
class ScopeGuardTest extends UnitTestCase {

  /**
   * Text that must not appear in this module's code, and why.
   */
  private const FORBIDDEN = [
    'upsertMultiple' => 'bulk writes belong to the importer',
    'ObservationStorage' => 'the module must not use the observation storage',
    'EntityTypeManager' => 'the module must not load or save entities',
    'entity_type.manager' => 'the module must not load or save entities',
    'getStorage(' => 'the module must not use entity storage',
    '->save(' => 'the module must not save anything',
    '->delete(' => 'the module must not delete anything',
    'oda_core\\Entity' => 'the module must not use the oda_core entity classes',
    '@database' => 'the module must not use the database',
    'Drupal\\Core\\Database' => 'the module must not use the database',
    'QueueFactory' => 'queues belong to the importer',
    'QueueWorker' => 'queue workers belong to the importer',
    'QueueInterface' => 'queues belong to the importer',
    '@queue' => 'queues belong to the importer',
    'hook_cron' => 'cron belongs to the importer',
    'CronInterface' => 'cron belongs to the importer',
    '\\Drupal::' => 'no static service lookups: use injection',
    'Drupal::service' => 'no static service lookups: use injection',
    'ConfigFactory' => 'the module has no settings to read',
  ];

  /**
   * Returns the module's PHP source and service files.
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
    }
    return $found;
  }

  /**
   * Tests that the module contains nothing that stores or schedules data.
   */
  public function testNothingStoresOrSchedules(): void {
    $files = self::files();

    $this->assertNotEmpty($files);
    $this->assertSame([], self::violations($files), 'M2 fetches and normalizes. It must not store.');
  }

  /**
   * Tests that the module only depends on oda_core.
   */
  public function testDependsOnlyOnOdaCore(): void {
    $info = (string) file_get_contents(dirname(__DIR__, 3) . '/oda_worldbank.info.yml');

    preg_match_all('/^\s+-\s+(\S+)\s*$/m', $info, $matches);
    $this->assertSame(['oda_core:oda_core'], $matches[1]);
  }

  /**
   * Tests that the generic provider parts live in oda_core, not here.
   *
   * The plugin type, its models and its exceptions are shared by every provider
   * (ADR 0009). If they came back into this module, a second provider would
   * again have to depend on the World Bank module.
   */
  public function testGenericProviderPartsLiveInOdaCore(): void {
    $root = dirname(__DIR__, 3);

    $this->assertDirectoryDoesNotExist($root . '/src/Attribute');
    $this->assertDirectoryDoesNotExist($root . '/src/Model');
    $this->assertDirectoryDoesNotExist($root . '/src/Exception');
    $this->assertFileDoesNotExist($root . '/src/DataProviderInterface.php');
    $this->assertFileDoesNotExist($root . '/src/DataProviderManager.php');

    $services = (string) file_get_contents($root . '/oda_worldbank.services.yml');
    $this->assertStringNotContainsString('plugin.manager.oda_data_provider', $services);
  }

  /**
   * Tests that the module has no hooks that run by themselves.
   */
  public function testHasNoHooksOrRoutes(): void {
    $root = dirname(__DIR__, 3);

    $this->assertFileDoesNotExist($root . '/oda_worldbank.module');
    $this->assertFileDoesNotExist($root . '/oda_worldbank.routing.yml');
    $this->assertFileDoesNotExist($root . '/oda_worldbank.install');
    $this->assertDirectoryDoesNotExist($root . '/src/Hook');
    $this->assertDirectoryDoesNotExist($root . '/src/Entity');
    $this->assertDirectoryDoesNotExist($root . '/src/Plugin/QueueWorker');
  }

  /**
   * Tests that this guard can actually see a violation.
   *
   * A guard that cannot fail proves nothing.
   */
  public function testTheGuardWorks(): void {
    $sample = [
      'src/Bad.php' => '<?php $this->entityTypeManager->getStorage("oda_observation")->upsertMultiple($rows);',
      'src/Fine.php' => "<?php\n// This does not call upsertMultiple(): the importer does.\n/** Not a QueueWorker. */\n\$x = 1;",
      'bad.services.yml' => "services:\n  a:\n    arguments: ['@database']",
      'fine.services.yml' => "services:\n  # Not @database.\n  a: {}",
    ];

    $found = implode("\n", self::violations($sample));

    $this->assertStringContainsString('src/Bad.php contains "upsertMultiple"', $found);
    $this->assertStringContainsString('src/Bad.php contains "getStorage("', $found);
    $this->assertStringContainsString('bad.services.yml contains "@database"', $found);
    $this->assertStringNotContainsString('Fine.php', $found, 'A mention in a comment is allowed.');
    $this->assertStringNotContainsString('fine.services.yml', $found, 'A mention in a YAML comment is allowed.');
  }

}
