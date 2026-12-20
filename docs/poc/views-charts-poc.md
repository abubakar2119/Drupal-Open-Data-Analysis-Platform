# Views + Charts proof of concept

**Question:** can Drupal Views and the Charts module turn our long-format
observations (one row per indicator, area and period) into a chart with one line
per country, without custom JavaScript?

**Answer: yes, with one required patch on Drupal 12.0.1** (see "Finding 1"). Run
on 2026-12-18 with Drupal 12.0.1, Charts 5.2.4, Chart.js.

## Setup

* Modules enabled: `oda_core`, `charts`, `charts_chartjs`, `views_ui`.
* Data: the real World Bank sample in
  `web/modules/custom/oda_core/tests/fixtures/worldbank-sample.json`, captured on
  2026-12-18 from the live API and reduced to long format:
  6 areas (BRA, CHN, IND, NGA, USA, and the WLD aggregate), 2 indicators (GDP in
  current US$, total population) and 120 observations (2015 to 2024).
* Load it with `ddev dr php:script ../scripts/seed-sample-data.php`. It can be
  run any number of times. It uses the same bulk upsert as the future importer.
* Two views, exported to `config/sync`:
  `views.view.oda_poc_table` and `views.view.oda_poc_chart`.

## Pages to try

| URL | What it shows |
|-----|----------------|
| `/oda/poc/table` | A table of observations with exposed indicator and area filters. |
| `/oda/poc/chart` | Default chart: population for BRA, IND, CHN, USA, NGA. |
| `/oda/poc/chart/NY.GDP.MKTP.CD/BRA+IND+WLD` | Any indicator code, any list of area codes, joined with `+`. |
| `/oda/poc/chart-explorer` | Pick an indicator and countries in a form. Nothing is shown until both are chosen. |

The site root `/` also shows the chart, because the front page is set to
`/oda/poc/chart`.

All of them need the permission `view oda data`, which the install grants to
anonymous and authenticated users. Each page shows the World Bank attribution.

### Screenshots

Taken from the running site with headless Chrome on 2026-12-18.

| Page | Image |
|------|-------|
| `/oda/poc/chart`: population, five countries | [chart-population-five-countries.png](screenshots/chart-population-five-countries.png) |
| `/oda/poc/chart/NY.GDP.MKTP.CD/BRA+IND+WLD`: GDP with the World aggregate | [chart-gdp-with-world-aggregate.png](screenshots/chart-gdp-with-world-aggregate.png) |
| `/oda/poc/chart-explorer?...`: filter form plus chart | [chart-explorer-filters.png](screenshots/chart-explorer-filters.png) |
| `/oda/poc/table`: the same data as a table | [table.png](screenshots/table.png) |

The login form under each chart comes from the placeholder theme and block
layout, not from the proof of concept.

## How the chart view is configured

| Setting | Value | Why |
|---------|-------|-----|
| Base table | `oda_observation` | Views finds it through `EntityViewsData`. |
| Relationships | `area`, `indicator` | So the view can show names, not IDs. |
| Fields | area name, indicator name, period, value | Value uses the plain decimal formatter, scale 2. |
| Sort | **period first**, then area name | See "Finding 3". |
| Pager | none | A chart needs all its points. |
| Style | Chart, library Chart.js, type line | |
| Grouping field | area name | One series per distinct country. |
| Label field | period | The x-axis. |
| Data field | value | The y-axis. |
| Contextual filters | indicator code, area codes with `+` | Lets a URL pick the data. Values are bound query parameters, not part of any external URL. |

## Findings

### Finding 1. Charts 5.2.4 renders empty charts on Drupal 12.0.1

The view ran, returned 50 rows and built a correct chart definition with 5
series, yet the page contained no chart markup (the chart block was 4 bytes).

**Cause:** Charts registers a preprocess hook with the attribute
`#[Hook('preprocess_charts_chart', module: 'template')]`. Drupal 12.0.1's theme
registry did not collect it (its list of preprocess functions was empty), so the
chart template received no data.

**Fix:** remove `module: 'template'`. Verified: the same page then returned the
full chart. Applied as a Composer patch,
`patches/charts/charts-5.2.4-drupal12-preprocess-hook.patch`, through
`cweagans/composer-patches`.

**Status:** Charts 5.2.4 was the latest release when checked, and its upstream
5.2.x branch has the same line. We have not contacted the maintainers. Whether to
keep the patch, wait or report upstream is the owner's decision (ADR 0003).

### Finding 2. Long format works as a multi-series chart

With the patch, the chart view produced:

* `/oda/poc/chart`: one line chart, x-axis 2015 to 2024, **5 series** (Brazil,
  China, India, Nigeria, United States), 10 values each.
* `/oda/poc/chart/NY.GDP.MKTP.CD/BRA+IND+WLD`: **3 series**, including the World
  aggregate.
* `/oda/poc/chart-explorer` with `indicator=2&area[]=1&area[]=3&area[]=5`:
  **3 series**.

How it works: Charts' Views style accepts one **grouping field**. It builds the
x-axis from the union of label values and then creates one series per group, each
pre-filled with empty values aligned to those labels.

### Finding 3. The view must sort by period first

Charts builds the x-axis labels in the order it first sees them. Sorting by
period first guarantees the labels run 2015, 2016, 2017 and so on, even if one
country is missing a year. Sorting by country first would let a gap in the first
country scramble the axis.

### Finding 4. Missing values become gaps, not zeros

We deleted Nigeria's 2020 row and set China's 2018 value to NULL. The chart kept
all 10 labels. China showed an empty point at 2018 (position 3) and Nigeria at
2020 (position 5). The other points did not move. We then restored the data by
re-running the seeder.

### Finding 5. Values are rounded by the field formatter

Charts reads the **rendered text** of the data field, removes commas and spaces,
and converts it to a number. The view's field formatter therefore decides
precision. With scale 2, `1802212206814.5` shows as `1,802,212,206,814.50`, which
is exact here. Values with more decimals would lose digits in the chart (not in
the database, which stores a double-precision number).

### Finding 6. Series appear in the order each area first shows up

Charts creates a line the first time it meets an area in the rows. The rows are
sorted by period, so an area whose data starts later gets its line (and its
legend entry) after the others. In the tests, Argentina with only a 2024 value
comes after Brazil and India. The points themselves are always in the right
place. If a fixed legend order matters, it needs a different sort or a later
change.

### Finding 7. Exposed-filter limits

* Select lists for entity references show **at most 100 entities**. The World
  Bank has 296 areas and tens of thousands of indicators, so the real data will
  not fit. An autocomplete filter is needed later.
* Exposed filter values are database IDs. A bookmarked link to
  `area[]=3` is not portable between sites. URL arguments with codes are.

## Other problems found in Charts 5.2.4 on Drupal 12.0.1

These do not stop the charts from working once the patch from Finding 1 is
applied. They are recorded so nobody is surprised, and so they can be reported
upstream if the owner wishes. We have not contacted the maintainers.

1. **The config schema for the Views chart style is incomplete.** The module
   saves `chart_settings.fields.allow_advanced_rendering` and
   `chart_settings.library_type_options` but its schema does not declare them.
   Drupal's strict schema checking, which Kernel tests use, rejects any chart
   view because of that. `ChartsViewTest` leaves those two keys out of the view it
   loads, so that strict checking can stay on for everything else.
2. **The "Chart attachment" display plugin declares the shared theme hook
   `views_view`** with a path inside the Charts module, which has no
   `views-view.html.twig`. If the active theme does not supply that template,
   Drupal looks for it in the Charts folder and fails. This site's theme
   supplies it, so the real pages work. In a Kernel test with no theme enabled
   it failed. We only saw it with no theme. We did not test other front-end
   themes.
3. **34 deprecation notices per test run**, all from Charts: methods without the
   return types that Drupal core now announces (for example `defineOptions(): array`
   and `create(): static`), and one hook, `charts_chartjs_requirements`, without
   the `#[LegacyRequirementsHook]` attribute that Drupal 11.3 deprecated and
   Drupal 13 removes. None come from this project's code. They are warnings
   about future removal, not current failures.

## What was not tested

* Other chart types (bar, scatter, pie). Only line was required.
* Front-end themes other than `default_admin` (see Charts problem 2).
* Two indicators in one chart (needs a second axis, or a composite grouping).
* Large result sets. The POC has 120 rows.
* Drupal 11. We only ran Drupal 12.0.1, so we do not know whether Finding 1 also
  affects Drupal 11.
* Chart.js from a local copy. The POC used the default CDN (unpkg).

## Licensing summary (from the Charts module)

| Library | Licence links declared by the Charts submodule | Used |
|---------|-----------------------------------------------|------|
| Chart.js | MIT | Yes |
| Billboard.js | MIT, plus BSD (for the D3 dependency) | No |
| C3 | MIT, plus BSD (for the D3 dependency) | No |
| Google Charts | Apache-2.0 link (the service has its own terms) | No |
| Highcharts | Creative Commons BY-NC 3.0 (non-commercial) | No. Not suitable for a commercial site without buying a licence. |

Read from each submodule's `*.libraries.yml` in Charts 5.2.4. This is a summary of
what the module declares, not legal advice.

## Automated test

`oda_core/tests/src/Kernel/ChartsViewTest.php` loads the exported view
`config/sync/views.view.oda_poc_chart.yml`, fills the database with the saved
sample, renders the page and reads the chart definition Charts sends to Chart.js.
It checks one line per area, the values, aggregates, gaps and later data. It is
also the guard for Finding 1: with the patch removed, all five of its tests fail
with a message that points at ADR 0003 (we ran it that way once to be sure).

## Verdict

Views + Charts is sufficient for the MVP's "pick countries, compare an
indicator over time" requirement. Nothing here required replacing the
architecture with a custom JavaScript explorer. The risks are the patch, the
100-entity limit and the formatter precision, all listed above and in ADR 0003.
