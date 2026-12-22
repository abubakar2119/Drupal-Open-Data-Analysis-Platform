# Open Data Analysis Platform

A Drupal 12 project that imports public indicator data from the World Bank API, stores it in its own
database, and presents it as tables, charts and a dashboard. It is a reusable base: the
World Bank is the first data provider, and other sources can be added as separate modules.

> **Status: development.** The data model, the World Bank provider, the import pipeline and the
> table and chart pages are built. Scheduled imports are not built yet, so the development site
> holds a small saved sample, not the full World Bank data. See [Project status](#project-status).

## Contents

- [What it does](#what-it-does)
- [Who it is for](#who-it-is-for)
- [Technology](#technology)
- [Architecture](#architecture)
- [Screenshots](#screenshots)
- [Quick start](#quick-start)
- [Documentation](#documentation)
- [Project status](#project-status)
- [Contributing and security](#contributing-and-security)
- [Data attribution and licence](#data-attribution-and-licence)

## What it does

- **Stores indicator data locally.** Each value is one row: indicator, area (a country or an
  aggregate), period and value. A unique key on indicator, area and period means importing the
  same data twice creates no duplicate rows (`ObservationStorage::upsertMultiple()`).
- **Connects to the World Bank Indicators API.** A provider plugin builds the request address,
  sends the request, validates the answer, and converts it into the platform's rows. A console
  command previews a request without storing anything.
- **Plans and runs imports.** The planner creates missing areas and indicators and returns an
  inspectable plan. A queue holds one item per request, and a worker fetches, normalizes and
  stores them, retrying a failed request up to four times. Each finished request is recorded.
- **Shows the data.** Drupal Views build a table and a chart with one line per area. A GDP and
  population dashboard shows one country's series, and it calls the World Bank API when its cache misses.
- **Controls access.** Two permissions: `administer oda data` and `view oda data`. Anonymous visitors
  have `view oda data`, so the table and chart pages are public.
- **Publishes technical articles.** A `technical_article` content type and a `/blog` listing exist.
  The site has no articles yet.

### Features that are not available yet

- **Scheduled imports.** Nothing starts an import on a schedule, and there is no console command to
  queue one. Imports run only when code queues them.
- **Admin screens for areas, indicators and observations.** The entities exist with access control,
  but they have no add, edit or list pages. Import run records have no screen either.
- **The interactive chart explorer.** The `/oda/poc/chart-explorer` page is a proof of concept.
- **Reports** (planned).

## Who it is for

- **Developers** who want to see how a Drupal 12 project can import, store and present open data,
  and who want to contribute a module or a provider.
- **Data and open-government practitioners** who want to explore World Bank indicators locally.
- **Drupal developers** who want an example of a custom data model, a queue worker with retries,
  and a provider plugin contract.

## Technology

| Component | Version or detail | Where it is set |
|-----------|-------------------|-----------------|
| Drupal core | 12.0.1 (`drupal/core-recommended ^12`) | `composer.json`, `composer.lock` |
| PHP | 8.5 (DDEV container; Drupal 12 requires 8.5 or newer) | `.ddev/config.yaml` |
| Composer | 2 (DDEV container) | `.ddev/config.yaml` |
| Drush | 15 release candidate, used as `ddev dr` | `composer.json` (`drush/drush ^15@rc`) |
| MariaDB | 11.8 (DDEV container) | `.ddev/config.yaml` |
| Node.js | 24 (DDEV container) | `.ddev/config.yaml` |
| DDEV | 1.25.6 was used for checking; the project type is `drupal12` | `.ddev/config.yaml` |
| Views | Core Views module | `config/sync/core.extension.yml` |
| Charts | `drupal/charts ^5.2`, with a one-line patch for Drupal 12 (`patches/charts/`) | `composer.json`, `patches.lock.json` |
| Chart.js | Loaded by the browser from a CDN | `config/sync/charts.settings.yml` |
| PHPUnit | 12.5 (from Drupal core dev tools) | `composer.lock` |
| PHPCS | Drupal and DrupalPractice standards | `phpcs.xml.dist` |
| PHPStan | Level 9 for code, level 7 for tests | `phpstan.neon.dist`, `phpstan.tests.neon.dist` |
| World Bank API | Indicators API, version 2, no key | `https://api.worldbank.org/v2` |

The exact versions of all packages are recorded in `composer.lock`. Do not install packages by hand;
use `composer install`.

## Architecture

The platform has three custom modules that do the work, and one dashboard module.

| Module | Responsibility | Status |
|--------|----------------|--------|
| `oda_core` | Data model (Area, Indicator, Observation), bulk writes, the provider plugin contract, Views integration, permissions | Built |
| `oda_worldbank` | World Bank provider: URL builder, HTTP client, response validator, normalizer, metadata lookup, preview command | Built. Stores nothing. |
| `oda_import` | Import planner, metadata synchronization, queue and worker, retries, run records | Built in part. No scheduling. |
| `oda_gdp_dashboard` | Public GDP and population dashboard with its own World Bank client | Built. Not in the exported configuration. |

`oda_import` and `oda_worldbank` do not depend on each other. Both depend on `oda_core`, which holds
the provider contract, so a second provider needs no change to the importer.

```mermaid
flowchart LR
    WB[(World Bank API)]

    subgraph Import["Import pipeline (oda_import, not scheduled)"]
        P[Planner] --> Q[Queue]
        Q --> W[Worker, retries]
    end

    subgraph Provider["oda_worldbank"]
        URL[URL builder] --> C[HTTP client]
        C --> V[Validator] --> N[Normalizer]
    end

    subgraph Core["oda_core"]
        DB[(Area, Indicator, Observation)]
        Contract[Provider contract]
    end

    subgraph Presentation["Visitor pages"]
        Views[Views tables and charts]
        Dash[GDP dashboard]
    end

    P -- plan --> Contract
    W -- fetch --> C
    C -- HTTP --> WB
    N -- rows --> W
    W -- upsertMultiple --> DB
    DB --> Views
    Dash -- on cache miss, per visitor request --> WB
```

The diagram shows the **intended** flow. The import is built but not scheduled, so nothing draws
data from the World Bank into `DB` until a developer or a later milestone starts it. The GDP dashboard
is the one visitor-facing path that calls the World Bank API. See
[Architecture](docs/architecture.md#visitor-facing-world-bank-calls-the-gdp-dashboard).

For the module responsibilities, the data model, the import lifecycle and the caching rules, read
[Architecture](docs/architecture.md), [Data model](docs/data-model.md) and
[World Bank provider](docs/world-bank-provider.md).

## Screenshots

The proof-of-concept pages, as captured on the development site.

| File | Page |
|------|------|
| [`docs/poc/screenshots/table.png`](docs/poc/screenshots/table.png) | The proof-of-concept table page: observations by area, indicator and period, with the indicator and area filters at the top. |
| [`docs/poc/screenshots/chart-explorer-filters.png`](docs/poc/screenshots/chart-explorer-filters.png) | The chart explorer: population of Brazil, India and the United States, with the indicator and area filters and the sign-in form below the chart (the page is shown without a login). |
| [`docs/poc/screenshots/chart-population-five-countries.png`](docs/poc/screenshots/chart-population-five-countries.png) | The proof-of-concept chart: population of five areas (Brazil, China, India, Nigeria, United States), one line per area. |
| [`docs/poc/screenshots/chart-gdp-with-world-aggregate.png`](docs/poc/screenshots/chart-gdp-with-world-aggregate.png) | The proof-of-concept chart: GDP of Brazil, India and the World aggregate. |

Each chart page shows the line *Source: The World Bank: World Development Indicators. Licensed under CC BY 4.0. Proof-of-concept sample data.*

Four more captures of the chart explorer on the development site, with the administrator account
signed in, are in the repository root:
`Screenshot_From_2026-12-22_13-35-55.png`, `Screenshot_From_2026-12-22_13-36-45.png`,
`Screenshot_From_2026-12-22_13-37-27.png` and `Screenshot_From_2026-12-22_13-37-57.png`.
They show the population and GDP charts for the United States, the chart and the data table
below it. The captures contain no credentials. They show the local development address
(`oda-platform.ddev.site`).

No demo video or hosted demo exists.

## Quick start

You need Git, Docker and DDEV on your computer. PHP, Composer and the database run inside DDEV.

Run these from the project folder after cloning:

```bash
# Project folder
ddev start
ddev composer install
ddev exec php scripts/install-site.php --existing-config
ddev dr user:login
ddev dr php:script ../scripts/seed-sample-data.php
```

Then open `https://oda-platform.ddev.site/oda/poc/table` and `/oda/poc/chart`.

The full guide, with the expected result of each step, is in
[docs/INSTALLATION.md](docs/INSTALLATION.md). It covers a new Ubuntu machine, the GDP dashboard,
the World Bank preview and the verification checklist.

## Documentation

| Document | Contents |
|----------|----------|
| [Installation](docs/INSTALLATION.md) | Setting up a new machine, step by step |
| [Development setup](docs/development-setup.md) | Everyday commands, configuration workflow, production notes |
| [Configuration](docs/CONFIGURATION.md) | Settings files, environment variables, configuration sync, import and API limits |
| [Architecture](docs/architecture.md) | Modules, data flow, caching, security, the GDP dashboard |
| [Data model](docs/data-model.md) | Tables, keys and the bulk write method |
| [World Bank provider](docs/world-bank-provider.md) | The API integration, parameters, data contract and limits |
| [Data provider contract](docs/data-provider-contract.md) | The plugin interface every data source implements |
| [Testing](docs/TESTING.md) | The test suites and code-quality checks |
| [Troubleshooting](docs/TROUBLESHOOTING.md) | Common problems and their fixes |
| [Contributing](docs/CONTRIBUTING.md) | How to propose and submit a change |
| [Implementation roadmap](docs/implementation-roadmap.md) | Milestones, what is done and what is next |
| [Views and Charts proof of concept](docs/poc/views-charts-poc.md) | What was tested and found |
| [Architecture decision records](docs/adr/README.md) | Why the key decisions were made |
| [Blog structure](docs/blog-publishing-plan.md) | The technical blog plan |

Repository governance: [CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md),
[CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md), [CHANGELOG.md](CHANGELOG.md), [LICENSE.txt](LICENSE.txt).

## Project status

### Implemented and tested

- Data model: Area, Indicator and Observation entities, with unique keys in the database.
- Bulk, idempotent writes (`upsertMultiple()`).
- World Bank provider: URL builder, client, validator, normalizer, metadata lookup.
- Planner, metadata synchronization (create only), queue worker with bounded retries, and run records.
- Table and chart proof of concept at `/oda/poc/table`, `/oda/poc/chart` and `/oda/poc/chart-explorer`.
- Technical article content type and `/blog` listing.
- Permissions `administer oda data` and `view oda data`.
- PHPStan on the code of `oda_core`, `oda_worldbank` and `oda_import`, at level 9, and on the tests, at level 7.
- Test results from an isolated environment are in [Testing](docs/TESTING.md#latest-results).

### Implemented, not yet tested or not yet approved

- GDP dashboard at `/oda/gdp-dashboard`. It has no tests, it fails PHPCS with one error and two
  warnings, and its design (live World Bank calls from visitor requests) is awaiting an owner decision.
  See [Architecture](docs/architecture.md#visitor-facing-world-bank-calls-the-gdp-dashboard).

### Planned

- Cron scheduling of imports, Dataset configuration, a status page and console commands for the importer (M3).
- Public tables and charts beyond the proof of concept (M4), and an interactive explorer (M5).
- Reports and articles (M6), hardening and a release (M7).

See [Implementation roadmap](docs/implementation-roadmap.md).

### Known limitations

- The sample data that the seed script loads (6 areas, 2 indicators, 120 observations from saved responses)
  is not a full import. Scheduled imports are not built.
- `ddev dr updb` stops with a requirements error about the `text_with_summary` field type. Check for
  pending updates with `ddev dr updatedb:status` instead. See [Troubleshooting](docs/TROUBLESHOOTING.md).
- The GDP dashboard is not in the exported configuration, and the development database differs from
  `config/sync/` in other ways (`ddev dr config:status`).
- Chart.js loads from a public CDN.
- The committed `settings.php` has an empty `hash_salt`. DDEV provides a real one for local use; a
  production site must set its own (see [Configuration](docs/CONFIGURATION.md#production-settings)).
- `composer audit` needs internet access to two advisory services.
- The project is not production-ready. No production deployment has been tested.

## Contributing and security

Read [CONTRIBUTING.md](CONTRIBUTING.md) before you open a pull request. To report a security problem,
follow [SECURITY.md](SECURITY.md); do not open a public issue for it.

## Data attribution and licence

**World Bank data** is published under the [Creative Commons Attribution 4.0 licence (CC BY 4.0)](https://creativecommons.org/licenses/by/4.0/).
Attribution is required. The chart pages carry an attribution line, and each indicator records
its source. Check the provider's terms before you publish a site that shows the data.

**The project code.** `composer.json` declares `"license": "GPL-2.0-or-later"`, and `LICENSE.txt` contains
the GNU General Public License version 2 text. The project owner has not yet confirmed the licence for
publication. Until that is confirmed, treat the licence as declared but not final. See
[LICENSE.txt](LICENSE.txt).
