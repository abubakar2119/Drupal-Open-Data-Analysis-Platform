<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\oda_core\DataProviderInterface;
use Drupal\oda_core\Metadata\AreaDescriptor;
use Drupal\oda_core\Metadata\IndicatorDescriptor;
use Drupal\oda_core\Metadata\MetadataAwareProviderInterface;
use Drupal\oda_core\Metadata\MetadataDescription;
use Drupal\oda_core\Metadata\MetadataFailure;
use Drupal\oda_core\Metadata\MetadataProblem;
use Drupal\oda_core\Model\DataKind;
use Drupal\oda_core\Model\NormalizedResult;
use Drupal\oda_core\Model\RawResponse;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the neutral metadata contract that providers may implement.
 *
 * Two promises are checked here. The value objects are plain data that cannot
 * be given nonsense. And the generic provider contract was left as it was:
 * what a provider can say about its metadata is a second, optional interface.
 */
#[Group('oda_core')]
class MetadataContractTest extends UnitTestCase {

  /**
   * Tests that the generic provider contract has exactly its seven methods.
   *
   * Adding a method to DataProviderInterface would make every provider
   * implement it, so a change to the contract has to be a deliberate one.
   */
  public function testGenericContractIsUnchanged(): void {
    $methods = [];
    foreach ((new \ReflectionClass(DataProviderInterface::class))->getMethods() as $method) {
      // The plugin methods (the ID and the definition) come from the parent.
      if ($method->getDeclaringClass()->getName() === DataProviderInterface::class) {
        $methods[] = $method->getName();
      }
    }
    sort($methods);

    $this->assertSame(
      ['fetch', 'getAttribution', 'getRequestUrl', 'getSupportedKinds', 'normalize', 'parseResponse', 'validateRequest'],
      $methods,
    );
  }

  /**
   * Tests that normalize() still takes one response and returns the result.
   */
  public function testNormalizeSignatureIsUnchanged(): void {
    $method = new \ReflectionMethod(DataProviderInterface::class, 'normalize');

    $this->assertCount(1, $method->getParameters());
    $parameter = $method->getParameters()[0];
    $this->assertSame('response', $parameter->getName());
    $this->assertSame(RawResponse::class, (string) $parameter->getType());
    $this->assertFalse($parameter->isOptional(), 'No second argument, not even an optional one.');
    $this->assertSame(NormalizedResult::class, (string) $method->getReturnType());
  }

  /**
   * Tests that the capability extends the contract, and only adds to it.
   */
  public function testCapabilityExtendsTheContract(): void {
    $capability = new \ReflectionClass(MetadataAwareProviderInterface::class);

    $this->assertTrue($capability->isInterface());
    $this->assertTrue($capability->isSubclassOf(DataProviderInterface::class), 'A capable provider is still a provider.');

    $own = [];
    foreach ($capability->getMethods() as $method) {
      if ($method->getDeclaringClass()->getName() === MetadataAwareProviderInterface::class) {
        $own[] = $method->getName();
      }
    }
    sort($own);
    $this->assertSame(['describeMetadata', 'normalizeWithMetadata'], $own, 'Nothing else, so normalize() is not redeclared.');
  }

  /**
   * Tests that the failures are the three the importer knows how to treat.
   */
  public function testFailureCases(): void {
    $cases = array_map(static fn (\ReflectionEnumBackedCase $case): string => (string) $case->getBackingValue(), (new \ReflectionEnum(MetadataFailure::class))->getCases());

    $this->assertSame(['unknown', 'invalid', 'conflict'], $cases);
  }

  /**
   * Tests that a problem is only about an area or an indicator.
   */
  public function testProblemRefusesObservations(): void {
    $this->expectException(\InvalidArgumentException::class);

    new MetadataProblem(DataKind::Observations, 'x', MetadataFailure::Unknown, 'No.');
  }

  /**
   * Tests that descriptors say nothing they were not told.
   */
  public function testDescriptorsHoldOnlyWhatTheyWereGiven(): void {
    $area = new AreaDescriptor('HIC', 'High income', 'aggregate');
    $this->assertSame([], $area->aliases);
    $this->assertNull($area->requested);

    $unknown_type = new AreaDescriptor('XXX', 'Somewhere', NULL, ['XX'], 'XX');
    $this->assertNull($unknown_type->type, 'An unknown type is NULL, and is not turned into a default.');
    $this->assertSame(['XX'], $unknown_type->aliases);
    $this->assertSame('XX', $unknown_type->requested);

    $indicator = new IndicatorDescriptor('SP.POP.TOTL', 'Population, total');
    $this->assertNull($indicator->description);
    $this->assertNull($indicator->source);
  }

  /**
   * Tests that the descriptors and the description cannot be changed.
   */
  public function testValueObjectsAreReadOnly(): void {
    foreach ([
      AreaDescriptor::class,
      IndicatorDescriptor::class,
      MetadataDescription::class,
      MetadataProblem::class,
    ] as $class) {
      $reflection = new \ReflectionClass($class);
      $this->assertTrue($reflection->isFinal(), "$class is final.");
      $this->assertTrue($reflection->isReadOnly(), "$class is readonly.");
    }
  }

  /**
   * Tests that problems are told apart by the kind of thing they are about.
   */
  public function testProblemsAreToldApartByKind(): void {
    $area = new MetadataProblem(DataKind::Areas, 'ZZZ', MetadataFailure::Unknown, 'No such area.');
    $indicator = new MetadataProblem(DataKind::Indicators, 'NOPE', MetadataFailure::Invalid, 'Bad code.');
    $another_area = new MetadataProblem(DataKind::Areas, 'YYY', MetadataFailure::Conflict, 'Two records.');
    $description = new MetadataDescription('p', [], [], [$area, $indicator, $another_area]);

    $this->assertSame([$area, $another_area], $description->problemsAbout(DataKind::Areas));
    $this->assertSame([$indicator], $description->problemsAbout(DataKind::Indicators));
    $this->assertSame([], $description->problemsAbout(DataKind::Observations));
    $this->assertSame([], (new MetadataDescription('p'))->problemsAbout(DataKind::Areas));
  }

}
