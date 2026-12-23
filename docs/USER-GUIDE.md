# User guide: testing the website in a browser

This guide shows you how to test the local website without knowing how Drupal works inside.
You only need a browser and a running local site.

Every address in this guide is for the local development site:

```text
https://oda-platform.ddev.site
```

Your computer must be running the project first. From the project folder, run `ddev start`.
If your browser warns about the certificate, DDEV's local certificate is not yet trusted.
See the DDEV documentation linked from [Installation](INSTALLATION.md).

> **What this site is.** It is a proof of concept, not a finished public website. It shows
> observations (indicator values for a country or aggregate, by year) that were stored from the
> World Bank, and a GDP and population dashboard. Public pages are read-only.

## Who can do what

| Page | Anonymous visitor | Administrator |
|------|-------------------|---------------|
| Homepage (`/`) | Yes | Yes |
| Data table (`/oda/poc/table`) | Yes | Yes |
| Chart explorer (`/oda/poc/chart-explorer`) | Yes | Yes |
| GDP dashboard (`/oda/gdp-dashboard`) | Yes, once the module is enabled | Yes |
| Technical articles (`/blog`) | Yes | Yes |
| Administration (`/admin/...`) | No | Yes |

Anonymous visitors have the `view oda data` permission (see `config/sync/user.role.anonymous.yml`).

To sign in as administrator, run this from the project folder. It prints a one-time login link:

```bash
ddev dr user:login
```

Open the link in your browser. Do not share the link: it signs in as administrator once.

## 1. Homepage

**Open:** `https://oda-platform.ddev.site/`

The homepage is the proof-of-concept chart page, `/oda/poc/chart`. The site setting for the front
page points there (`config/sync/system.site.yml`). This page does not describe the project. For the
project's purpose, read [README.md](../README.md).

**What you should see:**

- A heading, **Observations (proof of concept)**.
- Two drop-down or list controls: **Indicator** and **Areas**.
- A chart titled **Observations by area**, once data is selected.
- A sign-in form, because you are not signed in.
- At the bottom, the line *Source: The World Bank: World Development Indicators. Licensed under
  CC BY 4.0. Proof-of-concept sample data.*

**Success:** the page loads with those elements, and the source line is at the bottom.

**If it fails:**

- A 404 or an error page: check that `ddev start` has run and that the address starts with
  `https://oda-platform.ddev.site`.
- No data message: no observations are stored yet. Load the sample data:
  `ddev dr php:script ../scripts/seed-sample-data.php` (from the project folder).

## 2. Data table

**Open:** `https://oda-platform.ddev.site/oda/poc/table`

The table lists stored observations, one row per indicator, area and year.

**Columns:** Area, Indicator, Period (the year), Value.

**Filters at the top:**

1. **Indicator** is a single choice. The options are `- Any -`, `GDP (current US$)` and
   `Population, total`. Choose one, or leave `- Any -` to show both.
2. **Areas** is a list where you can choose several areas. Click one area, then hold **Ctrl**
   (Windows and Linux) or **Cmd** (macOS) and click more areas to add them. The areas are Brazil,
   China, Germany, France, India, Nigeria, United States and World.
3. Click **Show** to apply the filters.

**How to inspect values:**

- The table shows 25 rows per page. Use the page links under the table to see the rest.
- Values are shown with thousands separators and two decimal places.
- The Period column is the year. The sample data covers 2015 to 2024.

**Expected result with the sample data** (`scripts/seed-sample-data.php`, 6 areas, 2 indicators,
10 years): 120 rows in total, which is 5 pages of 25 rows. Brazil's population for 2015 is
201,675,532. United States GDP for 2015 is 18,295,019,000,000 (raw value, before formatting).

**If it fails:**

- No rows: no filter matches. Click **Reset** if it is shown, or choose `- Any -`.
- Empty table with no message: the sample data may not be loaded. See the front-page section above.

## 3. Chart explorer

This is the main chart page. It draws one line per area for the indicator you choose.

**Open:** `https://oda-platform.ddev.site/oda/poc/chart-explorer`

**Steps:**

1. Open the chart explorer.
2. **Choose an indicator.** The **Indicator** list lets you pick one indicator: `GDP (current US$)` or
   `Population, total`. You can show only one indicator at a time.
3. **Choose areas.** The **Areas** list is required, and you can pick several areas. Click one
   area, then Ctrl-click (Windows and Linux) or Cmd-click (macOS) for each extra area. The
   example below uses Brazil and India.
4. Click **Show**. The page reloads, and the address shows your choices. For Population, Brazil
   and India, it becomes:

   ```text
   https://oda-platform.ddev.site/oda/poc/chart-explorer?indicator=2&area%5B%5D=1&area%5B%5D=3
   ```

   The numbers are internal IDs. Use the names in the lists, not the numbers.
5. **Read the chart.** The chart is titled **Observations by area**. The horizontal axis is the
   period (the year). The vertical axis is the value. The legend below the chart lists the area
   names, one colour per area.
6. **Check the axes.** The vertical axis is scaled to the data, so it does not start at zero. For
   example, the population axis starts near 320 million, not 0. Read the numbers on the axis
   labels, not the position of the line.
7. **See the values.** Click **Show data table** below the chart. The table has a Period column and
   one column per area. Values are raw numbers without separators, for example
   `18295019000000`.
8. **Compare areas.** Choose several areas before you click **Show**. Each area is one line.
9. **Chart type.** The explorer draws only **line** charts. The Charts module supports other types
   (for example bar and pie), but changing the type means editing the view. See
   [Building charts](BUILDING-CHARTS.md).
10. **Years.** You cannot choose a year range. The chart shows every stored year for the areas
    you picked.

**Expected result** (Population, Brazil and India, sample data): two lines. Brazil is about 202 million in
2015 (201,675,532). India is 1,402,617,695 in 2020. The legend
shows Brazil and India. The data table has 10 rows, one per year from 2015 to 2024.

**Troubleshooting an empty chart:**

| Symptom | Cause | Fix |
|---------|-------|-----|
| An **Error message** box appears and there is no chart | No area was selected. Areas is required. | Choose at least one area and click **Show**. |
| "No observations match. Load the sample data with: ..." | No stored data for this indicator and these areas | Load the sample data: `ddev dr php:script ../scripts/seed-sample-data.php`. |
| A line stops partway | A year has no value for that area. The view leaves a gap rather than drawing a zero. | Check the data table for that area and year. |

## 4. GDP dashboard

The dashboard shows GDP or population for one country, year by year, from the World Bank API.

**Open:** `https://oda-platform.ddev.site/oda/gdp-dashboard`

**Important:** the dashboard module is **not** in the exported configuration. A fresh install
does not have this page. Enable it once, from the project folder:

```bash
ddev dr en oda_gdp_dashboard
```

**Controls** (the form at the top):

1. **Indicator:** `GDP (current US$)` or `Population, total`.
2. **Country:** a list of countries, shown by name. Aggregates such as World are not in the list.
3. **From year** and **To year:** lists of years, from the current year back to 1960.
4. Click **Show data**.

**Defaults:** Pakistan, GDP, from 2015 to 2024. The page shows the GDP heading, *GDP by year*.

**What the values mean:**

- GDP values are shown in billions of US dollars, for example `$409.19 billion`.
- Population values are people, for example `321,815,121`.
- Each bar is scaled to the largest value in the chosen range.
- A year with no value from the World Bank shows **No data**.
- Below the chart, the **Yearly data** table lists each year and its value.

**Example** (Population, United States, 2015 to 2024): the first rows are 2015 `321,815,121` and
2016 `324,353,340`. These values come from the World Bank API, not from the stored sample data.

**Live World Bank data and caching.** The dashboard does not read stored data. It asks the World
Bank API on your request when its cache is empty or has expired:

- **Country list:** kept for 24 hours.
- **Each country's series:** kept for 1 hour, for each combination of country, indicator and years.
- A page visit that finds data in the cache makes no network request.
- A page visit that misses the cache makes one or two requests to `https://api.worldbank.org/v2`,
  each allowed 20 seconds. The page waits for them.

**If it fails:**

| Symptom | Cause | Fix |
|---------|-------|-----|
| "The World Bank service is temporarily unavailable. Please try again." | The API did not answer in time or returned an error. | Reload after a minute. Check your internet connection. Read the log below. |
| A 404 page | The module is not enabled. | Run `ddev dr en oda_gdp_dashboard`. |
| Old values after a change | The cache has not expired yet. | Run `ddev dr cache:rebuild` to clear it. |

To read the dashboard's error log, run from the project folder:

```bash
ddev dr watchdog:show --type=oda_gdp_dashboard
```

## 5. Data import workflow

This section explains how data gets into the site. Some parts are built and tested. Others are not.

### How the World Bank provider works

The `oda_worldbank` module asks the World Bank API for data. It builds the request address, sends
one request, checks the answer, and converts it into rows. It never writes to the database.
Full details are in [World Bank provider](world-bank-provider.md).

Indicators and areas are looked up from the World Bank's own lists (`/country` and `/indicator`).
The importer then creates the matching Area and Indicator records if they are missing, and it
never changes existing ones.

### How to preview a World Bank request (safe)

From the project folder:

```bash
ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA --date=2023 --per-page=1 --live
```

Expected: `Response: HTTP 200`, one record, and `Nothing was stored: this command does not write to the database.`
A live request can take 15 to 67 seconds.

### How to start an import

**There is no button, page or command to start an import.** Nothing in the repository queues an
import on a schedule or from the browser. The import pipeline can only be started from PHP code
that calls the planner and the queue (`ImportPlanner::plan()`, then `ImportQueue::enqueue()`).
That code is a developer task, not a user task. Do not run it on a site with data you need until
you have read [Implementation roadmap](implementation-roadmap.md).

### How to monitor an import

The import records are in two database tables, `oda_import_run` (one row per run) and
`oda_import_run_request` (one row per request inside a run). Read them with this read-only query:

```bash
ddev dr sql:query "SELECT id, provider, status, requests_total, requests_done, requests_failed, rows_written, rows_unresolved FROM oda_import_run ORDER BY id"
```

The `status` column is one of `running`, `completed`, `partial`, `failed` or `abandoned`.
On the development site at the time of writing, three runs are listed, all `completed`.

To see the work waiting to be done, run:

```bash
ddev dr queue:list
```

The queue named `oda_import_observations` shows its item count. An empty queue (0 items) means no
import is waiting.

### How to verify imported observations

Count the rows per indicator:

```bash
ddev dr sql:query "SELECT i.code, COUNT(*) AS observations, MIN(o.period) AS first_year, MAX(o.period) AS last_year FROM oda_observation o JOIN oda_indicator i ON i.id = o.indicator GROUP BY i.code"
```

Then open the data table and check a few values against the source.

### How duplicate imports are avoided

Each observation is identified by its indicator, area and year. The database enforces that this
combination is unique. Running the same import again updates the existing rows and creates no
duplicates. This is tested by the `testRepeatingTheSameImportChangesNothing` test in
`web/modules/custom/oda_core/tests/src/Kernel/ObservationUpsertTest.php`.

## 6. Expected test results

Use this table to check each action. "Success" means the result you should see.

| # | Action | Expected result | Success means | Common failure reasons |
|---|--------|-----------------|---------------|------------------------|
| 1 | Open `/` | Proof-of-concept chart page with Indicator and Areas | Heading "Observations (proof of concept)" and the source line | DDEV not running; no sample data |
| 2 | Open `/oda/poc/table` | Table with Area, Indicator, Period, Value; 25 rows per page | Rows and a pager | No sample data; filters too narrow |
| 3 | Choose Indicator *Population, total* and Areas *Brazil* and *India*, click Show | Two lines, legend with both names | Legend shows Brazil and India | No area chosen (Error message) |
| 4 | Click **Show data table** under the chart | Table with Period, Brazil, India | 10 rows, years 2015 to 2024 | Table was not opened |
| 5 | Open `/oda/gdp-dashboard` | GDP by year for Pakistan, 2015 to 2024 | Heading *GDP by year* and bars | Module not enabled (404) |
| 6 | Choose United States, Population, Show data | Heading *Population by year*; 2015 `321,815,121` | Those values appear | World Bank API unavailable (message) |
| 7 | Run `ddev dr queue:list` | `oda_import_observations` with item count | Count shown | DDEV not running |
| 8 | Run the `oda_import_run` query | Rows with a status | Statuses are `completed` or `partial` | No import has run yet (no rows) |

## Where to go next

- [Quick testing checklist](QUICK-TESTING.md): the same checks in one short list.
- [Building charts](BUILDING-CHARTS.md): how the charts are built and how to add one.
- [Troubleshooting](TROUBLESHOOTING.md): fixes for installation and runtime problems.
