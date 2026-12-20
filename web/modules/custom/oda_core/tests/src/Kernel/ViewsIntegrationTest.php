<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_core\Traits\OdaDataTrait;
use Drupal\views\ViewExecutable;
use Drupal\views\Entity\View;
use Drupal\views\Plugin\views\cache\CachePluginBase;
use Drupal\views\Plugin\views\filter\EntityReference;
use Drupal\views\ResultRow;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that Views can read the ODA entities.
 *
 * The charts and tables of the platform are Views, so this is the contract
 * between the data model and the presentation: observations can be listed,
 * sorted and filtered, joined to their area and indicator names, and the
 * results are cached with a tag that a bulk import invalidates.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class ViewsIntegrationTest extends KernelTestBase {

  use OdaDataTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['oda_core', 'options', 'user', 'views'];

  /**
   * IDs of the test areas, keyed by code.
   *
   * @var int[]
   */
  protected array $areas = [];

  /**
   * IDs of the test indicators, keyed by code.
   *
   * @var int[]
   */
  protected array $indicators = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('oda_area');
    $this->installEntitySchema('oda_indicator');
    $this->installEntitySchema('oda_observation');

    $this->areas['BRA'] = (int) $this->createArea('BRA', 'Brazil')->id();
    $this->areas['IND'] = (int) $this->createArea('IND', 'India')->id();
    $this->indicators['POP'] = (int) $this->createIndicator('SP.POP.TOTL', 'Population, total')->id();
    $this->indicators['GDP'] = (int) $this->createIndicator('NY.GDP.MKTP.CD', 'GDP (current US$)')->id();

    // Six population rows (one is "no data") and one GDP row.
    $rows = [];
    foreach (['BRA' => 100.0, 'IND' => 200.0] as $code => $base) {
      foreach (['2020' => 0, '2021' => 1, '2022' => 2] as $period => $offset) {
        // PHP turns numeric array keys into integers, but a period is text.
        $period = (string) $period;
        $rows[] = [
          'indicator' => $this->indicators['POP'],
          'area' => $this->areas[$code],
          'period' => $period,
          'value' => $code === 'IND' && $period === '2021' ? NULL : $base + $offset,
        ];
      }
    }
    $rows[] = [
      'indicator' => $this->indicators['GDP'],
      'area' => $this->areas['BRA'],
      'period' => '2022',
      'value' => 9.0,
    ];
    $this->observationStorage()->upsertMultiple($rows);
  }

  /**
   * Tests that Views knows the three tables and their fields.
   */
  public function testViewsDataDescribesTheEntities(): void {
    $views_data = $this->container->get('views.views_data');

    $observation = $views_data->get('oda_observation');
    foreach (['indicator', 'area', 'period', 'value', 'obs_status', 'fetched'] as $field) {
      $this->assertArrayHasKey($field, $observation, "Views can use observation.$field.");
    }
    $this->assertSame('oda_observation', $observation['table']['base']['index'] ?? 'oda_observation');
    $this->assertSame('id', $observation['table']['base']['field']);

    foreach (['code', 'name', 'type'] as $field) {
      $this->assertArrayHasKey($field, $views_data->get('oda_area'));
    }
    foreach (['provider', 'code', 'name', 'description', 'source'] as $field) {
      $this->assertArrayHasKey($field, $views_data->get('oda_indicator'));
    }
  }

  /**
   * Tests the relationships and the picker filter of the reference columns.
   */
  public function testReferencesAreRelationshipsAndPickers(): void {
    $observation = $this->container->get('views.views_data')->get('oda_observation');

    $this->assertSame('oda_indicator', $observation['indicator']['relationship']['base']);
    $this->assertSame('oda_area', $observation['area']['relationship']['base']);

    foreach (['indicator', 'area'] as $field) {
      $this->assertSame('entity_reference', $observation[$field]['filter']['id'], "$field uses the picker filter.");
      $this->assertSame($field, $observation[$field]['filter']['field_name']);
      $this->assertSame('oda_observation', $observation[$field]['filter']['entity_type']);
    }
  }

  /**
   * Tests listing observations with area names and sorting by period.
   */
  public function testListObservationsWithRelationshipsAndSorts(): void {
    $view = $this->buildView();
    $view->execute();

    // 7 observations in total: 6 population rows and 1 GDP row.
    $this->assertCount(7, $view->result);

    $rows = $this->summarize($view);
    // Sorted by period, then by area name.
    $this->assertSame(['2020', '2020', '2021', '2021', '2022', '2022', '2022'], array_column($rows, 'period'));
    $this->assertSame(['Brazil', 'India'], array_slice(array_column($rows, 'area'), 0, 2));
    $this->assertSame(['Brazil', 'Brazil', 'India'], array_slice(array_column($rows, 'area'), 4, 3));
  }

  /**
   * Tests that a missing value comes through as empty, not as zero.
   */
  public function testMissingValueIsEmptyInTheView(): void {
    $view = $this->buildView();
    $view->execute();

    $rows = $this->summarize($view);
    $india_2021 = array_values(array_filter($rows, static fn (array $r): bool => $r['area'] === 'India' && $r['period'] === '2021'));
    $this->assertCount(1, $india_2021);
    $this->assertNull($india_2021[0]['value']);

    $brazil_2021 = array_values(array_filter($rows, static fn (array $r): bool => $r['area'] === 'Brazil' && $r['period'] === '2021'));
    $this->assertSame(101.0, $brazil_2021[0]['value']);
  }

  /**
   * Tests the picker filters, as a site builder would use them.
   */
  public function testIndicatorAndAreaFilters(): void {
    $view = $this->buildView([
      'filters' => [
        'indicator' => $this->pickerFilter('indicator', 'default:oda_indicator', [$this->indicators['POP']]),
        'area' => $this->pickerFilter('area', 'default:oda_area', [$this->areas['BRA'], $this->areas['IND']]),
      ],
    ]);
    $view->execute();

    $this->assertInstanceOf(EntityReference::class, $view->filter['indicator']);
    $this->assertCount(6, $view->result, 'Only population rows.');

    $only_brazil = $this->buildView([
      'filters' => [
        'indicator' => $this->pickerFilter('indicator', 'default:oda_indicator', [$this->indicators['POP']]),
        'area' => $this->pickerFilter('area', 'default:oda_area', [$this->areas['BRA']]),
      ],
    ]);
    $only_brazil->execute();
    $this->assertCount(3, $only_brazil->result, 'Only Brazil.');
    $this->assertSame(['Brazil'], array_unique(array_column($this->summarize($only_brazil), 'area')));
  }

  /**
   * Tests selecting data with a URL argument.
   */
  public function testContextualFilterOnIndicator(): void {
    $view = $this->buildView([
      'arguments' => [
        'indicator' => [
          'id' => 'indicator',
          'table' => 'oda_observation',
          'field' => 'indicator',
          'relationship' => 'none',
          'default_action' => 'not found',
          'default_argument_type' => 'fixed',
          'summary' => ['sort_order' => 'asc', 'number_of_records' => 0, 'format' => 'default_summary'],
          'summary_options' => [],
          'specify_validation' => FALSE,
          'break_phrase' => FALSE,
          'not' => FALSE,
          'entity_type' => 'oda_observation',
          'entity_field' => 'indicator',
          'plugin_id' => 'entity_target_id',
        ],
      ],
    ]);

    $view->setArguments([(string) $this->indicators['GDP']]);
    $view->execute();

    $this->assertCount(1, $view->result);
    $this->assertSame('9', (string) $this->rowEntity($view->result[0])->get('value')->value);
  }

  /**
   * Tests that results are cached with a tag the importer invalidates.
   */
  public function testResultsCarryTheObservationListCacheTag(): void {
    $view = $this->buildView();
    $view->execute();

    $cache = $view->display_handler->getPlugin('cache');
    $this->assertInstanceOf(CachePluginBase::class, $cache);
    $this->assertContains('oda_observation_list', $cache->getCacheTags());
  }

  /**
   * Builds an executable view over observations.
   *
   * @param array<string, mixed> $options
   *   Display options to add or replace: filters, arguments and so on.
   */
  protected function buildView(array $options = []): ViewExecutable {
    $options += [
      'access' => ['type' => 'none', 'options' => []],
      'cache' => ['type' => 'tag', 'options' => []],
      'query' => ['type' => 'views_query', 'options' => []],
      'pager' => ['type' => 'none', 'options' => []],
      'style' => ['type' => 'default', 'options' => []],
      'row' => ['type' => 'fields', 'options' => []],
      'relationships' => [
        'area' => [
          'id' => 'area',
          'table' => 'oda_observation',
          'field' => 'area',
          'relationship' => 'none',
          'group_type' => 'group',
          'admin_label' => '',
          'required' => TRUE,
          'entity_type' => 'oda_observation',
          'entity_field' => 'area',
          'plugin_id' => 'standard',
        ],
      ],
      'fields' => [
        'name' => $this->fieldOptions('oda_area', 'name', 'area'),
        'period' => $this->fieldOptions('oda_observation', 'period'),
        'value' => $this->fieldOptions('oda_observation', 'value'),
      ],
      'sorts' => [
        'period' => [
          'id' => 'period',
          'table' => 'oda_observation',
          'field' => 'period',
          'relationship' => 'none',
          'order' => 'ASC',
          'entity_type' => 'oda_observation',
          'entity_field' => 'period',
          'plugin_id' => 'standard',
        ],
        'name' => [
          'id' => 'name',
          'table' => 'oda_area',
          'field' => 'name',
          'relationship' => 'area',
          'order' => 'ASC',
          'entity_type' => 'oda_area',
          'entity_field' => 'name',
          'plugin_id' => 'standard',
        ],
      ],
      'filters' => [],
      'arguments' => [],
    ];

    $view = View::create([
      'id' => 'oda_test_observations',
      'label' => 'ODA test observations',
      'base_table' => 'oda_observation',
      'base_field' => 'id',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_title' => 'Default',
          'display_plugin' => 'default',
          'position' => 0,
          'display_options' => $options,
        ],
      ],
    ]);

    $executable = $this->container->get('views.executable')->get($view);
    $executable->setDisplay('default');
    return $executable;
  }

  /**
   * Returns the options of a field handler.
   *
   * @return array<string, mixed>
   *   The handler options.
   */
  protected function fieldOptions(string $entity_type, string $field, string $relationship = 'none'): array {
    return [
      'id' => $field,
      'table' => $entity_type,
      'field' => $field,
      'relationship' => $relationship,
      'group_type' => 'group',
      'admin_label' => '',
      'entity_type' => $entity_type,
      'entity_field' => $field,
      'plugin_id' => 'field',
      'type' => $field === 'value' ? 'number_decimal' : 'string',
      'settings' => $field === 'value'
        ? [
          'scale' => 2,
          'decimal_separator' => '.',
          'thousand_separator' => '',
          'prefix_suffix' => FALSE,
        ]
        : ['link_to_entity' => FALSE],
    ];
  }

  /**
   * Returns the options of the "pick from a list" filter.
   *
   * @param string $field
   *   The reference column: indicator or area.
   * @param string $sub_handler
   *   The selection handler, for example default:oda_area.
   * @param int[] $ids
   *   The selected IDs.
   *
   * @return array<string, mixed>
   *   The handler options.
   */
  protected function pickerFilter(string $field, string $sub_handler, array $ids): array {
    return [
      'id' => $field,
      'table' => 'oda_observation',
      'field' => $field,
      'relationship' => 'none',
      'group_type' => 'group',
      'admin_label' => '',
      'entity_type' => 'oda_observation',
      'entity_field' => $field,
      'plugin_id' => 'entity_reference',
      'operator' => 'or',
      'value' => array_combine($ids, $ids),
      'group' => 1,
      'exposed' => FALSE,
      'is_grouped' => FALSE,
      'sub_handler' => $sub_handler,
      'widget' => 'select',
      'sub_handler_settings' => [],
    ];
  }

  /**
   * Returns the observation behind a result row.
   */
  protected function rowEntity(ResultRow $row): ContentEntityInterface {
    if (!$row->_entity instanceof ContentEntityInterface) {
      throw new \LogicException('The result row has no observation.');
    }
    return $row->_entity;
  }

  /**
   * Reduces executed results to the values the tests compare.
   *
   * @return array<int, array{area: string, period: string, value: float|null}>
   *   One entry per result row, in result order.
   */
  protected function summarize(ViewExecutable $view): array {
    $rows = [];
    foreach ($view->result as $row) {
      $entity = $this->rowEntity($row);
      $value = $entity->get('value');
      $rows[] = [
        'area' => (string) $row->_relationship_entities['area']->label(),
        'period' => (string) $entity->get('period')->value,
        'value' => $value->isEmpty() ? NULL : (float) $value->value,
      ];
    }
    return $rows;
  }

}
