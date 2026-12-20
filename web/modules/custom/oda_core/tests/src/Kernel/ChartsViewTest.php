<?php

declare(strict_types=1);

namespace Drupal\Tests\oda_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\oda_core\Traits\OdaDataTrait;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the proof-of-concept chart: one line per area, from long-format rows.
 *
 * This is the test behind the decision recorded in docs/adr/0003. It loads the
 * view exactly as exported to config/sync, fills the database with the saved
 * World Bank sample, renders the view and reads the chart definition that the
 * Charts module hands to Chart.js in the browser.
 *
 * It also protects the patch described in ADR 0003. Without the one-line
 * patch to Charts, Drupal 12.0.1 renders no chart at all, and the first test
 * fails with a message that says so.
 */
#[Group('oda_core')]
#[RunTestsInSeparateProcesses]
class ChartsViewTest extends KernelTestBase {

  use OdaDataTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    // The view's page displays need the menu entity type that system provides.
    'system',
    'oda_core',
    'options',
    'user',
    // The view's footer (the attribution line) is a text area, which needs
    // text formats.
    'filter',
    'views',
    'charts',
    'charts_chartjs',
  ];

  /**
   * IDs of the sample areas, keyed by code.
   *
   * @var int[]
   */
  protected array $areas = [];

  /**
   * IDs of the sample indicators, keyed by code.
   *
   * @var int[]
   */
  protected array $indicators = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $path = DRUPAL_ROOT . '/../config/sync/views.view.oda_poc_chart.yml';
    if (!file_exists($path)) {
      $this->markTestSkipped('The exported proof-of-concept view is not in config/sync.');
    }

    $this->installConfig(['system', 'charts']);
    $this->activateTheme();
    $this->installEntitySchema('user');
    $this->installEntitySchema('oda_area');
    $this->installEntitySchema('oda_indicator');
    $this->installEntitySchema('oda_observation');

    $this->importSample();
    $yaml = file_get_contents($path);
    $this->assertIsString($yaml, 'The exported view can be read.');
    $config = Yaml::decode($yaml);
    // Charts 5.2.4 saves two options of its Views style that its own config
    // schema does not declare. Strict schema checking would reject the view
    // for that reason alone, so they are left out. They do not affect the
    // chart. See docs/poc/views-charts-poc.md.
    foreach ($config['display'] as &$display) {
      unset(
        $display['display_options']['style']['options']['chart_settings']['fields']['allow_advanced_rendering'],
        $display['display_options']['style']['options']['chart_settings']['library_type_options'],
      );
    }
    unset($display);
    View::create($config)->save();
  }

  /**
   * Tests that one chart shows one line for each area.
   */
  public function testOneSeriesPerArea(): void {
    $chart = $this->renderChart('SP.POP.TOTL', 'BRA+IND+CHN+USA+NGA');

    $this->assertSame('line', $chart['type']);
    $this->assertSame(
      ['2015', '2016', '2017', '2018', '2019', '2020', '2021', '2022', '2023', '2024'],
      $chart['data']['labels'],
      'The x axis runs through the years in order.',
    );
    $this->assertSame(
      ['Brazil', 'China', 'India', 'Nigeria', 'United States'],
      array_column($chart['data']['datasets'], 'label'),
      'One line per country.',
    );
    foreach ($chart['data']['datasets'] as $series) {
      $this->assertCount(10, $series['data'], $series['label'] . ' has a point for every year.');
    }
  }

  /**
   * Tests that the chart values are the stored numbers.
   */
  public function testValuesMatchTheStoredData(): void {
    $chart = $this->renderChart('SP.POP.TOTL', 'BRA+IND');
    $series = array_column($chart['data']['datasets'], NULL, 'label');

    $expected = [];
    foreach (self::loadFixture()['observations'] as $row) {
      if ($row['indicator'] === 'SP.POP.TOTL') {
        $expected[$row['area']][$row['period']] = $row['value'];
      }
    }

    $this->assertEqualsWithDelta($expected['BRA']['2015'], $series['Brazil']['data'][0], 0.01);
    $this->assertEqualsWithDelta($expected['BRA']['2024'], $series['Brazil']['data'][9], 0.01);
    $this->assertEqualsWithDelta($expected['IND']['2020'], $series['India']['data'][5], 0.01);
  }

  /**
   * Tests that the indicator and areas come from the URL, including aggregates.
   */
  public function testIndicatorAndAreasAreChosenByCode(): void {
    $chart = $this->renderChart('NY.GDP.MKTP.CD', 'BRA+IND+WLD');

    $this->assertSame(['Brazil', 'India', 'World'], array_column($chart['data']['datasets'], 'label'));
    $series = array_column($chart['data']['datasets'], NULL, 'label');
    $this->assertGreaterThan($series['Brazil']['data'][0], $series['World']['data'][0], 'The world is bigger than Brazil.');

    // A different indicator gives different numbers, from the same view.
    $population = array_column($this->renderChart('SP.POP.TOTL', 'BRA')['data']['datasets'], NULL, 'label');
    $this->assertNotEquals($series['Brazil']['data'][0], $population['Brazil']['data'][0]);
  }

  /**
   * Tests that a missing value leaves a gap and every line stays aligned.
   */
  public function testMissingValuesLeaveGapsWithoutShiftingTheLines(): void {
    $storage = $this->observationStorage();
    // Nigeria has no row for 2020, and China's 2018 value is "no data".
    $nigeria_2020 = $this->loadObservation($this->indicators['SP.POP.TOTL'], $this->areas['NGA'], '2020');
    $nigeria_2020->delete();
    $storage->upsertMultiple([
      [
        'indicator' => $this->indicators['SP.POP.TOTL'],
        'area' => $this->areas['CHN'],
        'period' => '2018',
        'value' => NULL,
      ],
    ]);

    $chart = $this->renderChart('SP.POP.TOTL', 'BRA+CHN+NGA');
    $series = array_column($chart['data']['datasets'], NULL, 'label');

    $this->assertCount(10, $series['Nigeria']['data'], 'The gap does not shorten the line.');
    $this->assertNull($series['China']['data'][3], '2018 is empty for China.');
    $this->assertNull($series['Nigeria']['data'][5], '2020 is empty for Nigeria.');
    $this->assertNotNull($series['China']['data'][2], '2017 is still there.');
    $this->assertNotNull($series['China']['data'][4], '2019 is still there.');
    $this->assertNotNull($series['Brazil']['data'][3], 'Other lines are unaffected.');
    $this->assertNotNull($series['Nigeria']['data'][4]);
    $this->assertNotNull($series['Nigeria']['data'][6]);
  }

  /**
   * Tests that the chart notices new data after an import.
   */
  public function testChartShowsNewDataAfterBulkWrite(): void {
    $this->assertCount(2, $this->renderChart('SP.POP.TOTL', 'BRA+IND')['data']['datasets']);

    $new_area = $this->createArea('ARG', 'Argentina');
    $this->observationStorage()->upsertMultiple([
      [
        'indicator' => $this->indicators['SP.POP.TOTL'],
        'area' => $new_area->id(),
        'period' => '2024',
        'value' => 46000000.0,
      ],
    ]);

    $chart = $this->renderChart('SP.POP.TOTL', 'BRA+IND+ARG');
    $series = array_column($chart['data']['datasets'], NULL, 'label');

    $this->assertEqualsCanonicalizing(['Argentina', 'Brazil', 'India'], array_keys($series));
    $this->assertCount(10, $chart['data']['labels'], 'The x axis is still the ten years.');
    // The new area only has 2024, so its line is empty until the last point.
    $this->assertCount(10, $series['Argentina']['data']);
    $this->assertNull($series['Argentina']['data'][0]);
    $this->assertEqualsWithDelta(46000000.0, $series['Argentina']['data'][9], 0.01);
    $this->assertNotNull($series['Brazil']['data'][0], 'The existing lines did not move.');
  }

  /**
   * Turns on the theme the site uses, so that views can be rendered.
   *
   * Without a theme, Drupal looks for the template of every view inside the
   * Charts module. Charts' "Chart attachment" display declares the shared
   * theme hook views_view with its own path, and Charts has no such template.
   * On the real site the theme supplies views-view.html.twig, so nothing
   * breaks.
   */
  protected function activateTheme(): void {
    $this->container->get('theme_installer')->install(['default_admin']);
    $this->config('system.theme')->set('default', 'default_admin')->save();
    $this->container->get('theme.manager')->setActiveTheme(
      $this->container->get('theme.initialization')->initTheme('default_admin'),
    );
  }

  /**
   * Renders the chart page and returns the chart definition.
   *
   * @param string $indicator_code
   *   The indicator code, as in the URL.
   * @param string $area_codes
   *   The area codes joined with "+", as in the URL.
   *
   * @return array<string, mixed>
   *   The Chart.js definition: type, data (labels and datasets) and options.
   */
  protected function renderChart(string $indicator_code, string $area_codes): array {
    $view = $this->container->get('views.executable')->get(View::load('oda_poc_chart'));
    $build = $view->preview('page_1', [$indicator_code, $area_codes]);
    $html = (string) $this->container->get('renderer')->renderRoot($build);

    $found = preg_match_all('/data-chart=(?:"([^"]*)"|\'([^\']*)\')/', $html, $matches);
    $this->assertSame(
      1,
      $found,
      'Expected exactly one chart in the page. If there is none, the Charts patch from ADR 0003 is probably missing: on Drupal 12.0.1 the unpatched module renders an empty chart.',
    );

    $json = html_entity_decode($matches[1][0] !== '' ? $matches[1][0] : $matches[2][0], ENT_QUOTES);
    return json_decode($json, TRUE, 512, JSON_THROW_ON_ERROR);
  }

  /**
   * Loads the saved World Bank sample into the database.
   */
  protected function importSample(): void {
    $fixture = self::loadFixture();
    foreach ($fixture['areas'] as $area) {
      $this->areas[$area['code']] = (int) $this->createArea($area['code'], $area['name'], $area['type'])->id();
    }
    foreach ($fixture['indicators'] as $indicator) {
      $this->indicators[$indicator['code']] = (int) $this->createIndicator($indicator['code'], $indicator['name'], $indicator['provider'])->id();
    }
    $this->observationStorage()->upsertMultiple(array_map(fn (array $o): array => [
      'indicator' => $this->indicators[$o['indicator']],
      'area' => $this->areas[$o['area']],
      'period' => $o['period'],
      'value' => $o['value'],
      'obs_status' => $o['obs_status'],
    ], $fixture['observations']));
  }

}
