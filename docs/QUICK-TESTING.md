# Quick testing checklist

A reviewer can finish this checklist in about 10 to 15 minutes, on a site installed with
[Installation](INSTALLATION.md). Each item names the page, the action and the result that means
success. For step-by-step detail, see the [User guide](USER-GUIDE.md).

Local address: `https://oda-platform.ddev.site`

## Setup (2 minutes)

- [ ] From the project folder, run `ddev start`. It ends with `Successfully started`.
- [ ] Run `ddev dr status`. It shows `Drupal version : 12.0.1`.
- [ ] Run `ddev dr config:status`. It shows no differences, or only the GDP dashboard if you enabled it.
- [ ] If there are no observations, run `ddev dr php:script ../scripts/seed-sample-data.php`.
      It prints `Processed 120 observations`.

## Public pages (5 minutes)

- [ ] **Homepage:** open `https://oda-platform.ddev.site/`. The page **Observations (proof of concept)**
      loads, with the Indicator and Areas controls and the source line at the bottom.
- [ ] **Data table:** open `https://oda-platform.ddev.site/oda/poc/table`. Rows show Area, Indicator,
      Period and Value, 25 per page, with page links.
- [ ] **Filter the table:** choose Indicator *Population, total* and Areas *Brazil*, click **Show**.
      Brazil's rows for population appear, from 2015 to 2024.
- [ ] **Chart explorer:** open `https://oda-platform.ddev.site/oda/poc/chart-explorer`.
- [ ] **Population chart:** choose Indicator *Population, total*, Areas *Brazil* and *India*
      (Ctrl-click or Cmd-click), click **Show**. Two lines appear, and the legend shows Brazil and India.
- [ ] **GDP chart:** choose Indicator *GDP (current US$)*, Areas *United States*, click **Show**.
      One line appears.
- [ ] **Data table under a chart:** click **Show data table**. A Period column and one column per
      area appear, with 10 rows.
- [ ] **Empty selection:** on the chart explorer, deselect every area and click **Show**. An error
      message appears, and no chart is drawn.
- [ ] **Blog:** open `https://oda-platform.ddev.site/blog`. The page loads. It may list no articles.

## GDP dashboard (3 minutes)

- [ ] Enable the module once, if the page is missing: `ddev dr en oda_gdp_dashboard`.
- [ ] Open `https://oda-platform.ddev.site/oda/gdp-dashboard`. The heading *GDP by year* appears for
      Pakistan, from 2015 to 2024.
- [ ] Choose Country *United States*, Indicator *Population, total*, click **Show data**. The heading
      *Population by year* appears, and 2015 shows `321,815,121`.
- [ ] Note that this page calls the World Bank API when its cache is empty. If it shows *The World Bank
      service is temporarily unavailable*, see [User guide](USER-GUIDE.md#4-gdp-dashboard).

## Import checks (2 minutes)

- [ ] Run `ddev dr queue:list`. The queue `oda_import_observations` is listed with its item count.
- [ ] Run `ddev dr sql:query "SELECT id, status, requests_total, requests_done, rows_written FROM oda_import_run ORDER BY id"`.
      Each run shows a status: `completed`, `partial`, `failed`, `running` or `abandoned`.
- [ ] Run `ddev dr sql:query "SELECT COUNT(*) FROM oda_observation"`. The number is above zero.

Note: there is no button or command to start an import. See
[User guide, section 5](USER-GUIDE.md#5-data-import-workflow).

## Code checks (3 minutes)

- [ ] Run `ddev phpunit`. It ends with `OK`. Deprecation messages from the Charts module are expected
      (see [Testing](TESTING.md#latest-results)).
- [ ] Run `ddev phpstan`. Both passes report `[OK] No errors`.
- [ ] Run `ddev composer validate --strict`. It reports the file as valid.

## Sign off

- [ ] Signed in as administrator (`ddev dr user:login`), the admin pages respond. Anonymous visitors
      cannot open `/admin/...` pages.
- [ ] Every item above passed, or each failure is written down with the page and the message.
