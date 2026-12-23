# Open Data Analysis Platform

A Drupal 12 project that stores public indicator data from the World Bank in its own database,
and shows it as tables, charts and a GDP dashboard.

> **Status: development.** The data model, the World Bank provider, the import pipeline and the
> table and chart pages are built. Scheduled imports are not built, so there is no button or
> command to import data yet. The development site holds sample data. See
> [Project status](docs/TESTING.md#latest-results) and the [roadmap](docs/implementation-roadmap.md).

## Main features

- **Stored observations.** Indicator values by country or aggregate, by year, in one table.
- **Data table** at `/oda/poc/table`, with filters for indicator and area.
- **Chart explorer** at `/oda/poc/chart-explorer`, which draws one line per area.
- **GDP dashboard** at `/oda/gdp-dashboard`, which shows GDP or population by year from the World Bank API.
- **World Bank integration**: a provider that builds requests, validates answers and converts them to rows.
- **Import pipeline** (built, not scheduled): an import planner, a queue with retries and run records.
- **Technical articles** at `/blog` (no articles loaded yet).

## Architecture

| Module | Responsibility |
|--------|----------------|
| `oda_core` | Data model: areas, indicators, observations. Provider contract. |
| `oda_worldbank` | World Bank provider: requests, validation, conversion. Stores nothing. |
| `oda_import` | Import planning, queue, retries, run records. No scheduling yet. |
| `oda_gdp_dashboard` | GDP and population dashboard. Calls the World Bank API on cache misses. |

Read [Architecture](docs/architecture.md) for the data flow, caching and design rules.

## Technology

Drupal 12.0.1 · PHP 8.5 · MariaDB 11.8 · Composer 2 · Drush 15 (`ddev dr`) · Views · Charts
(Chart.js) · DDEV 1.25.6 · PHPUnit, PHPCS and PHPStan for code checks.

## Quick installation

You need Git, Docker and DDEV. PHP, Composer and the database run inside DDEV.

```bash
# Host
git clone https://github.com/abubakar2119/Drupal-Open-Data-Analysis-Platform.git
cd Drupal-Open-Data-Analysis-Platform

# Project folder
ddev start
ddev composer install
ddev exec php scripts/install-site.php --existing-config
ddev dr php:script ../scripts/seed-sample-data.php
ddev dr user:login
```

The repository is private: you need collaborator access to clone it.

## Local website

**Local address:** `https://oda-platform.ddev.site`

| Page | Address |
|------|---------|
| Homepage (proof-of-concept chart) | `https://oda-platform.ddev.site/` |
| Data table | `https://oda-platform.ddev.site/oda/poc/table` |
| Chart explorer | `https://oda-platform.ddev.site/oda/poc/chart-explorer` |
| GDP dashboard (after enabling it) | `https://oda-platform.ddev.site/oda/gdp-dashboard` |

## Documentation

- [Installation](docs/INSTALLATION.md): a new Ubuntu machine, step by step, with expected results.
- [User guide](docs/USER-GUIDE.md): testing each page in a browser, and the import workflow.
- [Quick testing checklist](docs/QUICK-TESTING.md): a 10 to 15 minute review.
- [Building charts](docs/BUILDING-CHARTS.md): where chart data comes from, and how to make a chart.
- [Testing](docs/TESTING.md): the test suites and code checks.
- [Troubleshooting](docs/TROUBLESHOOTING.md): common problems and fixes.
- [Configuration](docs/CONFIGURATION.md) and [Development setup](docs/development-setup.md).
- [Architecture](docs/architecture.md), [Data model](docs/data-model.md),
  [World Bank provider](docs/world-bank-provider.md) and [decision records](docs/adr/README.md).
- [Contributing](CONTRIBUTING.md), [Security](SECURITY.md), [Code of Conduct](CODE_OF_CONDUCT.md),
  [Changelog](CHANGELOG.md) and [Licence](LICENSE.txt).

## Data and licence

World Bank data is published under [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/), which
requires attribution. The chart pages carry an attribution line.

The code declares `GPL-2.0-or-later` in `composer.json`. The project owner has not yet confirmed the
licence for publication.
