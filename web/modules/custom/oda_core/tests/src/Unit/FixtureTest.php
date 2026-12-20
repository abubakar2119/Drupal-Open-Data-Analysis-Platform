<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\oda_core\Traits\WorldBankFixtureTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Checks that the saved World Bank sample is consistent.
 *
 * Other tests and the sample-data script rely on this file. A mistake in it
 * (a typo in a code, a duplicate row) would otherwise show up as a confusing
 * failure somewhere else.
 */
#[Group('oda_core')]
class FixtureTest extends UnitTestCase {

  use WorldBankFixtureTrait;

  /**
   * Tests the expected size and provenance of the sample.
   */
  public function testSampleShape(): void {
    $fixture = self::loadFixture();

    $this->assertCount(6, $fixture['areas']);
    $this->assertCount(2, $fixture['indicators']);
    $this->assertCount(120, $fixture['observations']);
    $this->assertSame('worldbank', $fixture['source']['provider']);
    $this->assertNotEmpty($fixture['source']['attribution'], 'The data requires attribution.');
    $this->assertNotEmpty($fixture['source']['license']);
  }

  /**
   * Tests that every observation points at an area and indicator in the file.
   */
  public function testObservationsReferenceKnownCodes(): void {
    $fixture = self::loadFixture();
    $areas = array_column($fixture['areas'], 'code');
    $indicators = array_column($fixture['indicators'], 'code');

    foreach ($fixture['observations'] as $row) {
      $this->assertContains($row['area'], $areas);
      $this->assertContains($row['indicator'], $indicators);
    }
  }

  /**
   * Tests that no indicator, area and period combination appears twice.
   */
  public function testNoDuplicateObservations(): void {
    $fixture = self::loadFixture();

    $keys = array_map(
      static fn (array $row): string => implode('|', [$row['indicator'], $row['area'], $row['period']]),
      $fixture['observations'],
    );

    $this->assertCount(count($keys), array_unique($keys));
  }

  /**
   * Tests the values and area types the tests depend on.
   */
  public function testValuesAndAreaTypes(): void {
    $fixture = self::loadFixture();

    foreach ($fixture['observations'] as $row) {
      $this->assertMatchesRegularExpression('/^\d{4}$/', $row['period']);
      $this->assertTrue(is_int($row['value']) || is_float($row['value']), 'Sample values are numbers.');
    }

    $types = array_column($fixture['areas'], 'type', 'code');
    $this->assertSame('aggregate', $types['WLD']);
    $this->assertSame('country', $types['BRA']);
    $this->assertEqualsCanonicalizing(['country', 'aggregate'], array_values(array_unique($types)));
  }

}
