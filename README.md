# Open Data Analysis Platform

A reusable, open-source platform built on **Drupal 12** that imports public
datasets from external APIs, stores them locally, shows them as tables and
interactive charts, and hosts a technical blog that explains the data and the
build.

The first data provider is the [World Bank Indicators
API](https://datahelpdesk.worldbank.org/knowledgebase/topics/125589-developer-information).
The design keeps provider-specific code out of the core, so other domains
(education, science, weather, public data and journalism) can be added as
separate modules.

> **Status: foundation, the World Bank provider, and the importer up to its
> scheduling.** The data model, the proof of concept for charts and tables, the blog
> structure, and the World Bank provider (address builder, client, validator,
> normalizer, metadata lookup and a console preview) are built and tested. The
> importer can create the areas and indicators a provider describes, plan an import,
> run it from a queue with bounded retries, and record how each import went. What is
> still missing is the **scheduling**: nothing starts an import by itself, so no World
> Bank observation is stored on the development site yet. Data in the database today comes from a small
> saved sample.

## How it works, in plain words

1. **Import (built, except for the scheduling).** A background job fetches numbers
   from the World Bank and copies them into our own database, retrying a source that
   is briefly down. Visitors never trigger a request to the World Bank. What is
   missing is the part that decides when to start.
2. **Store (built).** Each number is one small database row: *which indicator,
   which country, which year, what value.* Importing the same data twice never
   creates duplicates.
3. **Show (proof of concept built).** Drupal Views builds tables, and the Charts
   module draws charts from them, with one line per country.
4. **Explain (structure built).** A blog section on the same site holds technical
   articles about how it was made.

## What is in the repository

| Path | What it is |
|------|------------|
| `web/modules/custom/oda_core/` | The data model: Area, Indicator, Observation. **Built.** |
| `web/modules/custom/oda_worldbank/` | World Bank API code and the `DataProvider` plugin type. **Built, stores nothing.** |
| `web/modules/custom/oda_import/` | Metadata synchronization, import planning, and the queue worker that imports observations. **Built.** Cron scheduling, a run log and import commands. **Not built yet.** |
| `config/sync/` | Exported site configuration (content types, views, permissions). |
| `scripts/` | `install-site.php` (installs Drupal) and `seed-sample-data.php` (sample data). |
| `patches/` | A small patch for the Charts module on Drupal 12 (see ADR 0003). |
| `docs/` | Architecture, data model, setup, roadmap, decision records, blog plan. |
| `.ddev/` | Local development environment and the `dr`, `phpunit`, `phpcs` commands. |

## Quick start

You need Docker and [DDEV](https://ddev.com/get-started/). Everything else runs
in containers.

```bash
ddev start
ddev composer install
ddev exec php scripts/install-site.php --existing-config
ddev dr php:script ../scripts/seed-sample-data.php     # optional sample data
ddev dr user:login                                      # one-time admin login link
ddev describe                                           # where the site is
```

Then try `/oda/poc/table`, `/oda/poc/chart`, `/oda/poc/chart-explorer` and
`/blog`.

Run the checks:

```bash
ddev phpunit        # automated tests
ddev phpcs          # Drupal coding standards
ddev phpstan        # type checking (code at level 9, tests at level 7)
ddev composer audit # known vulnerabilities in dependencies
```

The full guide, including **why the command is `dr` and not `drush`**, and what to
do if DDEV reports a port conflict, is in
[docs/development-setup.md](docs/development-setup.md).

## Documentation

* [Architecture](docs/architecture.md): the modules and how they fit.
* [Data model](docs/data-model.md): the tables, keys and the bulk write method.
* [Development setup](docs/development-setup.md): install, commands, troubleshooting.
* [Implementation roadmap](docs/implementation-roadmap.md): what is done, what is next.
* [Views + Charts proof of concept](docs/poc/views-charts-poc.md): what we tested and found.
* [Blog structure and publishing plan](docs/blog-publishing-plan.md).
* [Architecture decision records](docs/adr/README.md): why things are the way they are.

## Known issues and decisions waiting for the owner

* **The Charts module needs a one-line patch** to work on Drupal 12.0.1 (empty
  charts without it). It is applied automatically by Composer. Keep, wait for an
  upstream fix, or report it upstream: see
  [ADR 0003](docs/adr/0003-views-and-charts-for-visualization.md).
* **Drush 15 is a release candidate**, and a development branch of the code
  generator is used. See [ADR 0005](docs/adr/0005-tooling-choices.md).
* **Drupal core is installed from git source** so its test classes exist. See
  [ADR 0006](docs/adr/0006-drupal-core-from-source-for-tests.md).
* The charts library (Chart.js) currently loads from a public CDN.
* **Four decisions are proposed and wait for review:**
  [ADR 0010](docs/adr/0010-lookup-and-entity-id-mapping.md) (lookup and ID mapping),
  [ADR 0011](docs/adr/0011-metadata-synchronization-and-import-planning.md)
  (metadata synchronization and the import planner),
  [ADR 0012](docs/adr/0012-queue-worker-and-observation-import.md) (the queue worker
  and the import of observations) and
  [ADR 0013](docs/adr/0013-import-runs-and-request-records.md) (the record of each
  import run, which you approved). One question is still open for the owner: whether
  the Area entity gets a field for the provider's 2-letter code, which needs a schema
  change, so it was not made.

## Data and licensing

World Bank data is published under CC BY 4.0, which requires attribution. Pages
that show the data carry an attribution line. Each indicator records its source.
Re-read the provider's terms before publishing a site.

`composer.json` declares **GPL-2.0-or-later**, the licence Drupal and its
contributed modules use, and `LICENSE.txt` is the Drupal-supplied GPL text. The
project owner still has to confirm the licence before the code is published.
