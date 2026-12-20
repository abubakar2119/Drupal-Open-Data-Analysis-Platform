<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Guards the promise that the mapper only reads and loads no entities.
 *
 * The kernel tests show the behaviour. This test keeps the code honest: if a
 * change makes the mapping code able to write, or to load entities, it fails
 * and the change has to be made on purpose.
 *
 * It is a plain text search, so it is blunt on purpose.
 */
#[Group('oda_core')]
class MappingIsReadOnlyTest extends UnitTestCase {

  /**
   * Text that must not appear in the mapping code, and why.
   */
  private const FORBIDDEN = [
    '->save(' => 'saving an entity',
    '->delete(' => 'deleting',
    '->insert(' => 'inserting a row',
    '->update(' => 'updating a row',
    '->merge(' => 'merging a row',
    '->upsert(' => 'upserting a row',
    '->truncate(' => 'truncating a table',
    'upsertMultiple' => 'bulk writes',
    '::create(' => 'creating an entity',
    '->create(' => 'creating an entity',
    '->load(' => 'loading an entity: the mapper reads IDs and codes only',
    'loadMultiple(' => 'loading entities: the mapper reads IDs and codes only',
    'loadByProperties(' => 'loading entities: the mapper reads IDs and codes only',
    'loadUnchanged(' => 'loading an entity',
    'Drupal\\Core\\Database' => 'the database: the mapper uses entity queries',
    '\\Drupal::' => 'no static service lookups: use injection',
  ];

  /**
   * Returns the mapping code, without comments.
   *
   * @return array<string, string>
   *   The code, keyed by path relative to the module.
   */
  private static function code(): array {
    $root = dirname(__DIR__, 3) . '/src/Mapping';
    $files = [];
    foreach (glob($root . '/*.php') ?: [] as $path) {
      $code = '';
      foreach (\PhpToken::tokenize((string) file_get_contents($path)) as $token) {
        if (!$token->is([T_COMMENT, T_DOC_COMMENT])) {
          $code .= $token->text;
        }
      }
      $files['src/Mapping/' . basename($path)] = $code;
    }
    ksort($files);
    return $files;
  }

  /**
   * Finds the forbidden text in some code.
   *
   * @param array<string, string> $files
   *   The code, keyed by path.
   *
   * @return list<string>
   *   One sentence for each hit.
   */
  private static function violations(array $files): array {
    $found = [];
    foreach ($files as $path => $code) {
      foreach (self::FORBIDDEN as $needle => $why) {
        if (str_contains($code, $needle)) {
          $found[] = "$path contains \"$needle\": $why.";
        }
      }
    }
    return $found;
  }

  /**
   * Tests that the mapping code cannot write or load entities.
   */
  public function testMappingCodeOnlyReads(): void {
    $files = self::code();

    $this->assertGreaterThanOrEqual(5, count($files), 'The mapping code was found.');
    $this->assertSame([], self::violations($files));
  }

  /**
   * Tests that the mapper does not know a provider by name.
   *
   * It maps codes for any provider, so it must not be written for one.
   */
  public function testMappingCodeIsProviderNeutral(): void {
    foreach (self::code() as $path => $code) {
      $this->assertDoesNotMatchRegularExpression('/worldbank|world bank|oda_import/i', $code, $path);
    }
  }

  /**
   * Tests that this guard can actually see a violation.
   */
  public function testTheGuardWorks(): void {
    $found = implode("\n", self::violations([
      'src/Bad.php' => '<?php $area = Area::create([]); $area->save(); $s->loadMultiple($ids);',
      'src/Fine.php' => '<?php $q = $s->getAggregateQuery()->execute();',
    ]));

    $this->assertStringContainsString('src/Bad.php contains "->save("', $found);
    $this->assertStringContainsString('src/Bad.php contains "::create("', $found);
    $this->assertStringContainsString('src/Bad.php contains "loadMultiple("', $found);
    $this->assertStringNotContainsString('Fine.php', $found);
  }

}
