# 0003. Visualize with Views + the Charts module

* Status: Accepted, with a patch that needs a decision (see Consequences)
* Date: 2026-12-18

## Context

The owner decided that charts and tables come from **Drupal Views** and the
**Charts** module, not from a custom JavaScript application. The open question
was whether this works for our data shape. Observations are stored in "long"
format, one row per indicator, area and period:

| indicator | area | period | value |
|-----------|------|--------|-------|
| GDP       | BRA  | 2015   | 1.8e12 |
| GDP       | BRA  | 2016   | 1.8e12 |
| GDP       | IND  | 2015   | 2.1e12 |

A comparison chart needs the opposite shape: one line per country, one point per
year. Whether Charts can pivot long data into several series was unverified, so
we ran a proof of concept (POC) before building more. Full results are in
`docs/poc/views-charts-poc.md`.

## Decision

Keep **Views + Charts**, using the Chart.js library. In the Views chart style,
set the country name as the **grouping field**, the period as the **label** and
the value as the **data**, and sort by period first.

Charts 5.2.4 fixes this on Drupal 12.0.1 only with a one-line patch, applied
through Composer (`cweagans/composer-patches`):

```
patches/charts/charts-5.2.4-drupal12-preprocess-hook.patch
```

The patch removes `module: 'template'` from one `#[Hook('preprocess_charts_chart')]`
attribute. Without it, the chart's markup renders empty on Drupal 12.0.1.

## Consequences

Good:

* **The POC passed.** One View produced a line chart with one series per country
  from long-format data, including a World aggregate. Missing years become gaps
  and the lines stay aligned.
* Visitors can pick countries and indicators with exposed Views filters, or via
  URL arguments, without any custom JavaScript.
* Charts includes an accessible data table under each chart.

Costs and risks:

* **We carry a patch against a contributed module.** Charts 5.2.4 was the latest
  release when we checked, and its upstream branch has the same line. The patch
  must be dropped or updated when Charts releases a fix. A test
  (`ChartsViewTest` in `oda_core`) fails loudly if the problem returns, for example after a
  Charts update that overwrites the patch.
  **Decision needed from the owner:** keep the patch, wait for upstream, or
  report it upstream. (Reporting upstream should be done by the owner or with
  their approval. We have not contacted anyone.)
* **Charts 5.2.4 shows more signs of not yet being fully maintained for Drupal
  12**: an incomplete config schema for its Views style, a display plugin that
  declares a theme hook it does not provide, and 34 deprecation notices. The
  details are in `docs/poc/views-charts-poc.md`. None stop the charts working
  once patched, but they are a reason to watch upstream and to re-run
  `ChartsViewTest` after every Charts update.
* **Only one grouping field.** A chart can split by country or by indicator, not
  both. Mixing indicators and countries in one chart needs a composite label.
* **Values go through the Views field formatter**, so precision is limited to the
  formatter's decimal places (2 in the POC). The raw database value is exact.
* **Exposed filter defaults are ID-based**, so a saved link such as `area[]=3`
  breaks if IDs change. URL arguments with codes (`BRA+IND`) are portable.
* **Chart.js loads from a CDN by default** (unpkg). For a production site that
  should not call third parties, install it locally. Not done yet.
* **Views loads one entity per row** to render fields. Fine for a few hundred
  points, slow for very large result sets. We will aggregate or limit rows in
  later phases.
* **Licences:** Charts is GPL-2.0-or-later. Chart.js is MIT. The Highcharts
  submodule is listed as non-commercial, so we do not enable it.
