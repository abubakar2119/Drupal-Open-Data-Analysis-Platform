# Building charts

This tutorial explains where a chart's data comes from, how the site turns it into a picture, how
to use the chart explorer, and how to add a new chart. You do not need to know Drupal internals.
The examples use the sample World Bank data that ships with the project.

Read [User guide](USER-GUIDE.md) first if you have not used the chart explorer before.

## 1. The big picture

A chart is built in four steps. Each step is one part of the site:

```text
World Bank data  →  stored observations  →  a View (query)  →  Charts module (picture)
(outside)           (database table)         (oda_poc_chart)    (Chart.js in your browser)
```

| Step | What it is | Where it lives |
|------|------------|----------------|
| Source | The World Bank Indicators API | Outside the site |
| Storage | One row per indicator, area and year | Database tables `oda_observation`, `oda_indicator`, `oda_area` |
| Query | A View that picks rows, filters them and formats them | `config/sync/views.view.oda_poc_chart.yml` |
| Picture | The Charts module draws a line chart with Chart.js | `web/modules/contrib/charts` (contributed) |

Visitors do not call the World Bank when they look at a chart. They read the stored rows. The GDP
dashboard is the one exception; it asks the API when its cache is empty. See
[Architecture](architecture.md#visitor-facing-world-bank-calls-the-gdp-dashboard).

## 2. How Drupal stores the observations

Each observation is one row with four facts:

| Field | Example | Meaning |
|-------|---------|---------|
| indicator | `SP.POP.TOTL` (Population, total) | What was measured |
| area | `BRA` (Brazil) | Where it was measured. Aggregates such as `WLD` (World) are areas too. |
| period | `2015` | The year. Stored as text. |
| value | `201675532` | The number. Empty means the source had no value. |

The database allows only one row for each indicator, area and period. Importing the same data
again changes existing rows and creates no duplicates. The schema is described in
[Data model](data-model.md).

To see what is stored on your computer:

```bash
ddev dr sql:query "SELECT id, code, name FROM oda_area ORDER BY id"
ddev dr sql:query "SELECT id, code, name FROM oda_indicator ORDER BY id"
```

The `id` numbers are internal. The pages use them in the address bar, but you should choose by name.

## 3. How the View retrieves the data

A **View** is Drupal's saved query. The proof-of-concept chart is the View `oda_poc_chart`. Its
configuration is in `config/sync/views.view.oda_poc_chart.yml`. It does three things:

1. **Selects rows** from `oda_observation`, joined with the area and indicator names.
2. **Filters them** with the exposed filters on the chart-explorer page: an **Indicator** (one
   choice, required) and **Areas** (several choices, required).
3. **Formats them for the chart.** The chart style groups the rows by area name, so each area
   becomes one line. The period (year) is the horizontal label, and the value is the height.

The explorer page is one display of this View, at the path `/oda/poc/chart-explorer`. A second
display, `/oda/poc/chart/{indicator code}/{area code}`, takes the codes from the address. For example,
`/oda/poc/chart/SP.POP.TOTL/USA` draws population for the United States.

The view's chart settings (`config/sync/views.view.oda_poc_chart.yml`, `chart_settings`):

| Setting | Value | Effect |
|---------|-------|--------|
| `library` | `chartjs` | Use Chart.js to draw |
| `type` | `line` | Draw lines |
| `fields.label` | `period` | The horizontal axis shows years |
| `display.title` | `Observations by area` | The title above the chart |
| `display.legend_position` | `bottom` | The legend (area names) is below the chart |
| `display.data_markers` | `true` | A dot marks each year |
| `display.connect_nulls` | `false` | A missing year leaves a gap in the line |

## 4. How the Charts module renders the picture

The Charts module (`web/modules/contrib/charts`) takes the rows from the View and hands them to
Chart.js, a JavaScript library. The library runs in your browser and draws the canvas you see.

Chart.js is loaded from a public CDN (`cdn: true` in `config/sync/charts.settings.yml`). Without
internet access, the chart stays blank. Charts are patched for Drupal 12 by a one-line patch in
`patches/charts/` (see [ADR 0003](adr/0003-views-and-charts-for-visualization.md)).

## 5. Use the chart explorer: a worked example

This example compares population for two countries. It uses only the existing page.

**Goal:** population of Brazil and India, 2015 to 2024.

1. Open `https://oda-platform.ddev.site/oda/poc/chart-explorer`.
2. In **Indicator**, choose **Population, total**.
3. In **Areas**, click **Brazil**. Hold **Ctrl** (Windows and Linux) or **Cmd** (macOS) and click
   **India**.
4. Click **Show**.
5. Check the title (**Observations by area**), the legend (Brazil and India), and the horizontal
   axis (years 2015 to 2024).
6. Click **Show data table** under the chart. The table has a Period column and one column for
   each country.

**Expected result (sample data):** two lines. Brazil's population for 2015 is 201,675,532. India's
population for 2020 is 1,402,617,695. The table has 10 rows.

To compare GDP, change **Indicator** to **GDP (current US$)** and click **Show** again.

## 6. Create a new chart with the same architecture

The explorer draws one indicator at a time, as lines. To make a different view, you copy the
existing View and change it. Do not edit `oda_poc_chart` in place: keep it as the reference.

> **Status.** These steps follow Drupal's standard Views interface. They were not run during the
> documentation review, because they need an administrator account and change the site's
> configuration. Test them on your own copy, then export the result with `ddev dr config:export`
> and review the changes with `git diff` before committing.

1. **Sign in as administrator.** Run `ddev dr user:login` and open the one-time link.
2. **Open the View list.** Go to `https://oda-platform.ddev.site/admin/structure/views`.
3. **Copy the chart View.** Open **ODA PoC: observations chart** and choose **Duplicate**.
   Give the copy a new name, for example `ODA: population comparison`.
4. **Change the path.** In the copy's page display, change the path, for example to
   `oda/poc/my-comparison`.
5. **Change the chart type.** In the chart style settings, change the chart type setting (the label
   may differ in your version of the interface). The Charts module
   provides these types through Chart.js: line, bar, area, pie, doughnut, radar, scatter and bubble.
   Pie and doughnut charts are usually used for one set of values, such as one year, rather than a
   series over time.
6. **Keep the data correct.** Check the fields (Area, Indicator, Period, Value), the filters, and the
   grouping by area name. A line chart with area names as series needs the grouping kept.
7. **Save**, then review the new view at its path.
8. **Export and review.** Run `ddev dr config:status`, then `ddev dr config:export`, and read the
   new file with `git diff`.

## 7. Troubleshooting empty charts

Work through these checks in order.

| Check | How | Expected |
|-------|-----|----------|
| Is there any data? | `ddev dr sql:query "SELECT COUNT(*) FROM oda_observation"` | A number above 0. Zero means load the sample data (`ddev dr php:script ../scripts/seed-sample-data.php`). |
| Did you choose an indicator and at least one area? | Look at the form | Both are required. Choose them and click **Show**. |
| Does the area have data for that indicator? | Open **Show data table** | Rows for the years you expect. An area with no rows for an indicator draws no line. |
| Is Chart.js loaded? | Browser developer tools, Network tab, or try another network | The chart draws only when the CDN file loads. |
| Is the view's error message shown? | Look for an *Error message* box | Read the text, then correct the form. |
| Are the caches stale? | `ddev dr cache:rebuild` | The page shows current rows after the rebuild. |

## 8. Where to read more

- [User guide](USER-GUIDE.md): the browser steps for every page.
- [Data model](data-model.md): the tables and keys.
- [Architecture](architecture.md): how the modules fit together.
- [Views and Charts proof of concept](poc/views-charts-poc.md): what was tested and found.
