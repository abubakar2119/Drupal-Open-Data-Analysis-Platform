<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Guards the promise that oda_core knows nothing about any one provider.
 *
 * The DataProvider plugin type lives in oda_core so that the importer and any
 * number of provider modules can use it without depending on each other (ADR
 * 0009). If the shared files ever name a provider module, or oda_core starts to
 * depend on one, a second provider would be second class again.
 *
 * This is a plain text search, so it is blunt on purpose.
 */
#[Group('oda_core')]
class ProviderIndependenceTest extends UnitTestCase {

  /**
   * Names that must not appear in the shared provider files.
   */
  private const FORBIDDEN = ['oda_worldbank', 'oda_import', 'worldbank', 'World Bank'];

  /**
   * Returns the shared provider files, keyed by path relative to the module.
   *
   * @return array<string, string>
   *   The contents.
   */
  private static function sharedFiles(): array {
    $root = dirname(__DIR__, 3);
    $paths = [$root . '/src/DataProviderInterface.php', $root . '/src/DataProviderManager.php'];
    foreach (['Attribute', 'Model', 'Exception', 'Metadata'] as $directory) {
      foreach (glob($root . '/src/' . $directory . '/*.php') ?: [] as $path) {
        $paths[] = $path;
      }
    }

    $files = [];
    foreach ($paths as $path) {
      $files[substr($path, strlen($root) + 1)] = (string) file_get_contents($path);
    }
    return $files;
  }

  /**
   * Tests that the shared files exist and are the ones we expect.
   */
  public function testSharedFilesAreWhereTheyShouldBe(): void {
    $files = array_keys(self::sharedFiles());

    $this->assertContains('src/DataProviderInterface.php', $files);
    $this->assertContains('src/DataProviderManager.php', $files);
    $this->assertContains('src/Attribute/DataProvider.php', $files);
    $this->assertContains('src/Model/DataRequest.php', $files);
    $this->assertContains('src/Exception/DataProviderException.php', $files);
    $this->assertContains('src/Metadata/MetadataAwareProviderInterface.php', $files);
    $this->assertContains('src/Metadata/MetadataDescription.php', $files);
    $this->assertGreaterThanOrEqual(22, count($files));
  }

  /**
   * Tests that no shared file names a provider or the importer.
   */
  public function testSharedFilesNameNoProvider(): void {
    $hits = [];
    foreach (self::sharedFiles() as $path => $contents) {
      foreach (self::FORBIDDEN as $needle) {
        if (stripos($contents, $needle) !== FALSE) {
          $hits[] = "$path mentions \"$needle\".";
        }
      }
    }

    $this->assertSame([], $hits);
  }

  /**
   * Tests that oda_core does not depend on, or use, any provider module.
   */
  public function testOdaCoreDependsOnNoProviderModule(): void {
    $root = dirname(__DIR__, 3);
    $info = (string) file_get_contents($root . '/oda_core.info.yml');
    $services = (string) file_get_contents($root . '/oda_core.services.yml');

    preg_match_all('/^\s+-\s+(\S+)\s*$/m', $info, $matches);
    $this->assertSame(['drupal:options'], $matches[1]);
    $this->assertStringNotContainsString('oda_worldbank', $services);
    $this->assertStringNotContainsString('oda_import', $services);

    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
        $contents = (string) file_get_contents($file->getPathname());
        $this->assertStringNotContainsString('Drupal\\oda_worldbank', $contents, $file->getFilename());
        $this->assertStringNotContainsString('Drupal\\oda_import', $contents, $file->getFilename());
      }
    }
  }

}
