# Architecture

This page explains how the platform is put together and why. For the data tables
see [data-model.md](data-model.md). For the reasoning behind each major choice see
[docs/adr/](adr/README.md).

**Reading guide.** **Built** means it exists and is tested in this repository.
**Planned** means it is designed but not written. Nothing planned is described as
working.

## The idea in one paragraph

An *importer* copies public statistics from an outside source (first: the World
Bank) into our own database. A *data model* stores them as small rows. *Views*
and the *Charts* module turn those rows into tables and charts. The table and chart
pages only ever show **our** copy of the data. One exception exists: the **GDP
dashboard** (`oda_gdp_dashboard`) calls the World Bank API from a visitor's request
when its cache misses. It is described in
[Visitor-facing World Bank calls](#visitor-facing-world-bank-calls-the-gdp-dashboard)
below.

```
   OUTSIDE WORLD                          OUR DRUPAL SITE
 ┌──────────────┐     only the      ┌────────────────────────────────────────────┐
 │ World Bank   │◄── background ────│ oda_import     (BUILT in part, M3)         │
 │ API (and     │    importer       │   BUILT: metadata sync, planner, queue     │
 │ later others)│    talks to it    │          worker, retries, import runs      │
 └──────────────┘                   │   PLANNED: cron scheduling                 │
                                    │            │ asks a provider for rows      │
                                    │            ▼                               │
                                    │ oda_worldbank  (BUILT, M2 and M3)          │
                                    │   URL builder, client, validator,          │
                                    │   normalizer, metadata adapter:            │
                                    │   one DataProvider plugin                  │
                                    │            │ plain rows                    │
                                    │            ▼                               │
                                    │ oda_core       (BUILT)                     │
                                    │   Area, Indicator, Observation + bulk upsert│
                                    │   DataProvider plugin type (the contract)  │
                                    │   Metadata capability + ID mapper          │
                                    │            │ database                      │
                                    │            ▼                               │
   VISITORS ────── web pages ──────►│ Views + Charts (BUILT as proof of concept) │
                                    │ Technical blog: node type + /blog (BUILT)  │
                                    └────────────────────────────────────────────┘
```

## Modules

### `oda_core` (built)

The shared data model. It knows **nothing** about any provider.

* Three content entities: Area, Indicator, Observation.
* Database rules: unique keys and indexes.
* `ObservationStorage::upsertMultiple()`: the only supported way to write
  observations in bulk. Idempotent, transactional, validates before writing.
* Views integration, so any View can use the data.
* Permissions `administer oda data` and `view oda data`.
* **The `DataProvider` plugin type**: the attribute, the interface, the manager
  (`plugin.manager.oda_data_provider`), the request and result objects and the
  exceptions. This is the contract every data source implements, and it is shared
  by the importer and all providers. See
  [data-provider-contract.md](data-provider-contract.md).
* **An optional metadata capability** (`Metadata\MetadataAwareProviderInterface`):
  a provider that implements it can describe its areas and indicators, and can
  normalize observations with that description at hand. It extends the contract and
  does not change it. The plain objects that carry a description live beside it.
  See [ADR 0011](adr/0011-metadata-synchronization-and-import-planning.md).
* **A read-only mapper** from codes to entity IDs (`oda_core.entity_id_mapper`,
  ADR 0010).

It depends on nothing except Drupal core's Options module, which provides the
field type used for the area type. A test fails if its shared provider files ever
name a provider or the importer.

### `oda_worldbank` (built, M2)

Everything specific to the World Bank API, and nothing else. It supplies one
`DataProvider` plugin, `worldbank`, which implements the contract from `oda_core`.
It:

* builds request URLs only from validated pieces (`UrlBuilder`);
* sends one request with Drupal's `http_client` and treats a "200 OK with an error
  message" as a failure (`Client`);
* checks the structure of the answer and reports every problem (`Validator`);
* turns a checked answer into rows that use the `oda_core` field names, with the
  source, licence and fetch time attached (`Normalizer`);
* offers a console command, `oda:worldbank:preview`, to look at all of that
  without storing anything;
* looks up its areas and indicators (`MetadataLookup`, `AreaDirectory`), and, through
  a **metadata adapter**, describes them to the importer in the platform's own terms.
  This is where the five income groups are connected to their 3-letter codes, from
  the areas list and not from a table in the code;
* **never touches entities or the database.** A test fails if it starts to.

Depends on `oda_core` only. Design, parameters, data contract and limits:
[world-bank-provider.md](world-bank-provider.md).

### `oda_import` (built in part, M3)

Prepares and, later, runs imports. It knows how to import, not what one provider's
data looks like. It has no code specific to any provider.

**Built (M3 tasks 3 and 4):**

* **Metadata synchronization** (`MetadataSynchronizer`). Takes what a provider
  describes and makes sure an Area and an Indicator entity exist for each code. It
  only creates: an entity that is stored is reused as it is, and a difference is
  reported. It is the only code that saves entities in this module.
* **The import planner** (`ImportPlanner`). For a provider and a scope (indicators,
  areas, period) it asks the provider to describe them, synchronizes, reads the
  entity IDs back, and returns an inspectable `ImportPlan`: which entities were
  created, reused or could not be resolved, one request for each indicator that can
  be imported, and the most observations the import can bring. It does not fetch or
  save observations.
* **The queue and its worker** (`ImportQueue`, `ObservationImportWorker`). An
  approved plan becomes **one queue item for each of its requests**, each carrying
  the whole plan. The worker fetches a request, asks the provider to place the rows
  with the plan's own metadata, looks the entity IDs up again in bulk, and writes
  with `upsertMultiple()`. One item per request is what lets a plan be half done
  safely: the queue is the record of what is left.
* **Bounded retries** (`RetryPolicy`). Four attempts, a wait that doubles from a
  minute, half of it random. A fault that cannot pass is not retried at all, and
  nothing is retried for ever.
* **Import runs** (`ImportRun`, `ImportRunStorage`, `RunSweeper`). Queuing a plan
  opens a run, in one transaction with its items. Each request that ends is
  recorded **once**, by a unique key in the database, so a queue item that comes
  back after a crash cannot be counted twice. The run's status is read from those
  records when the last one is in, and the same work cannot have two open runs.
  A run that was left behind is closed by a sweep.

**Planned (next M3 tasks):** cron scheduling, Dataset configuration, a status page
and console commands. **Nothing enqueues a plan by itself yet, and nothing runs
the sweep on a schedule.**

See the module's [README](../web/modules/custom/oda_import/README.md),
[ADR 0011](adr/0011-metadata-synchronization-and-import-planning.md),
[ADR 0012](adr/0012-queue-worker-and-observation-import.md) and
[ADR 0013](adr/0013-import-runs-and-request-records.md).

### `oda_gdp_dashboard` (built, not in the exported configuration)

A public dashboard at `/oda/gdp-dashboard` that shows GDP or population by year for one
country. It has its **own** World Bank client (`WorldBankGdpClient`), so it does not use
`oda_worldbank` or the importer. It writes nothing to the database.

* It is **not** enabled in `config/sync/core.extension.yml`. It is enabled on the development
  site only (see [Installation, step 9](INSTALLATION.md#9-enable-the-gdp-dashboard-optional)).
* It has no tests and no README yet.
* It is the only code outside the importer that calls the World Bank API. See
  [Visitor-facing World Bank calls](#visitor-facing-world-bank-calls-the-gdp-dashboard).

### How they depend on each other

```
oda_import ───► oda_core ◄─── oda_worldbank
```

Arrows point at what is depended on. `oda_import` and `oda_worldbank` do **not**
depend on each other. They meet through a small interface that lives in the shared
module: the `DataProvider` plugin type in `oda_core`. `oda_import` asks the manager
for a provider by id, and `oda_worldbank` supplies one.

(M2 first built the plugin type inside `oda_worldbank`, which would have broken the
picture above. It was moved to `oda_core` in M3 task 1. See
[ADR 0009](adr/0009-data-provider-contract-in-oda-core.md), which supersedes
[ADR 0008](adr/0008-data-provider-plugin-type-location.md).)

To add another provider, such as Eurostat, create `oda_eurostat` with a class in
`src/Plugin/DataProvider/` that depends on `oda_core`. Nothing in `oda_core`,
`oda_import` or `oda_worldbank` changes. A test proves that the plugin type works
with only `oda_core` enabled.

### Other parts of the site

| Part | Where it lives | Status |
|------|----------------|--------|
| Charts and tables | Views + Charts (contributed), configured in `config/sync` | Proof of concept built |
| Technical blog | `technical_article` content type and `/blog` view, in `config/sync` | Structure built, no articles |
| Reports | Planned: node bundle plus embedded Views | Not started |

## Two paths through the system

**Read path (built).** A visitor opens `/oda/poc/chart`. Drupal runs a View. The
View reads `oda_observation` rows from the database, joins area and indicator
names, and the Charts module draws a line chart in the browser with Chart.js.
No external service is contacted by our code. (Chart.js itself is currently
downloaded by the visitor's browser from a CDN. See ADR 0003.)

**Write path (built, except for the scheduling).** The **planner** asks the provider
to describe the areas and indicators, creates the missing entities and produces a
plan. The plan goes on a queue, one item per request. A **worker** takes an item,
fetches that request, has the provider place the rows with the plan's metadata,
looks the entity IDs up again and calls `upsertMultiple()`. The cache tag
`oda_observation_list` is invalidated, so cached pages refresh. What is still
missing is the part that decides *when*: nothing enqueues a plan on its own.

```
 planner (built)                        queue (built)      worker (built)
 describe ─► sync entities ─► plan ───► one item per ───►  fetch ─► place rows ─► map IDs ─► upsertMultiple
 (network)   (creates only)  (no rows)  request            (network)  (provider)  (bulk)     (writes rows)
                                            ▲                              │
                                            └─ a later attempt, if the ─────┘
                                               fault may pass (at most 4)
```

The two paths only meet in the database. This is the main design rule for the table and
chart pages: **external API data stays separate from presentation**. The GDP dashboard
is a third path, and it does not follow this rule. See below.

**Dashboard path (built, enabled on the development site only).** A visitor opens
`/oda/gdp-dashboard`. The controller asks `WorldBankGdpClient` for the country list and
for one indicator's series. Each answer is served from Drupal's cache if present; otherwise
the request goes to `api.worldbank.org` during the visitor's request. Nothing is written to
the database.

## Visitor-facing World Bank calls: the GDP dashboard

The rule in this document is that only the importer talks to the World Bank. The GDP dashboard
breaks it on purpose, and this section records how.

**What happens on one page view** (`/oda/gdp-dashboard?country=PAK&indicator=gdp&start_year=2015&end_year=2024`):

1. The controller reads the query parameters. The start and end years must be between 1960 and the
   current year, otherwise they are reset to 2015 and 2024. The indicator must be `gdp` or
   `population`. The country must be in the country list, otherwise `PAK` is used.
2. It asks the client for the country list. On a cache hit, that is done. On a miss, it sends
   `GET https://api.worldbank.org/v2/country?format=json&per_page=400` (timeout 20 seconds).
3. It asks the client for the series of the chosen country and indicator. On a cache hit, that is
   done. On a miss, it sends `GET .../country/<ISO3>/indicator/<code>?format=json&date=<start>:<end>&per_page=100`
   (timeout 20 seconds). The codes are `NY.GDP.MKTP.CD` for GDP and `SP.POP.TOTL` for population.
4. The rows are rendered. A value of `null` is shown as "No data".

**Cost of a cache miss.** A cold page view can make **two** outbound requests, one for the country list
and one for the series, each with a 20-second timeout. Both are made during the visitor's request, so the
page waits for them. This is the performance implication to keep in mind. The provider's own limits
(connect 10 seconds, total 90 seconds) do not apply here.

**Failure behaviour.** Any error from the client is caught. The page shows "The World Bank service is
temporarily unavailable. Please try again." and the error is logged to the `oda_gdp_dashboard` channel.
There is no retry, and no older cached answer is shown when a refresh fails. The page is not
an error page; the status code is still 200.

**Availability dependency.** The dashboard is only as available as `api.worldbank.org`. The World Bank
API was seen to answer slowly or not at all on some days (see the rate-limit section above). A slow
answer can make the dashboard fail, while the import command with the same request succeeds, because the
import allows 90 seconds and the dashboard 20.

**Load and abuse considerations.**

* The dashboard is public (`access content`). Anyone can request it.
* Each distinct combination of country, indicator and start and end year is a separate cache entry, and a
  separate outbound request on a miss. The years may be any values from 1960 to the current year, so the
  number of combinations is large. A visitor who varies the years can cause many outbound requests.
  The country and indicator are limited to valid values.
* There is no rate limit on the dashboard itself.

**Status and decision pending.** This behaviour is implemented and documented here, and it is not yet
approved as the long-term design. The project owner has to choose one of these directions:

1. Keep live requests, and accept the limits above. Add a fallback to the last cached answer and a
   rate limit before the dashboard is used publicly.
2. Move the dashboard to the stored data, so that visitors read `oda_observation` only, as the table and
   chart pages do. This needs the import to be scheduled and to store the series the dashboard shows.

Until that decision is made, this section is the reference for the dashboard's behaviour.

## Concerns and how they are handled

### Security

| Concern | Approach | Status |
|---------|----------|--------|
| User input in external URLs | URLs are built from validated codes only: strict patterns, a fixed query order, unknown options refused, any host but the World Bank refused. Exposed filters and URL arguments only ever filter our own database, using bound query parameters. | Built, tested (hostile input) |
| Who can see or change data | Two permissions. The admin one is marked `restrict access`. Entity access handler maps `view` to `view oda data`. | Built, tested |
| Secrets | None needed. The World Bank API has no key. No credentials in the repository. The admin password is random or from an environment variable. | Built |
| Untrusted API content | Everything is validated before it leaves the provider. The synchronizer stores the names of areas and indicators only after the entity's own validation accepts them. Observations are stored since M3 task 4, through `upsertMultiple()`, which validates every row (a finite number or NULL, a period of at most 16 characters, a flag of at most 32) and writes nothing if one row is bad. Output goes through Twig and Views formatters, which escape text. | Built and tested |
| A queue item as input | An item holds text, so Drupal's queue only ever serializes a string. The task inside is restored with a closed list of thirteen plain value classes, so a payload that was changed cannot make the worker build a service or call a closure. A version is checked, and an item that cannot be read is dropped and logged, never read as an empty plan. | Built, tested (tampered and damaged payloads) |
| Dependency vulnerabilities | `composer audit`. It found and we fixed a Guzzle advisory (ADR 0005). | Built |
| Public pages calling the API | The table and chart pages never call the API. The **GDP dashboard** does, on a cache miss, from the visitor's request. This departs from the design rule that only the importer talks to providers. See [Visitor-facing World Bank calls](#visitor-facing-world-bank-calls-the-gdp-dashboard). | Known deviation; decision pending with the project owner |

### Performance

* **Bulk writes.** One SQL statement per 1,000 rows, in one transaction.
* **Indexes** match the Views queries we expect: by indicator and period, by
  area and period.
* **No entity caching for observations.** Loading thousands of rows into caches
  costs more than it saves.
* **Views loads one entity per row** to render fields (Views selects only IDs).
  Fine for charts with hundreds of points. For large results later, use
  aggregation or SQL-level grouping.

### Caching

The import path uses cache tags, not time. When an import finishes, `oda_observation_list`
is invalidated and every cached View that lists observations rebuilds on its next visit.
Nothing needs to be cleared by hand.

The GDP dashboard does not use cache tags. It caches World Bank answers for a fixed time, in
Drupal's default cache backend (`cache.default`), with these keys and lifetimes:

| Cache key | Content | Lifetime |
|-----------|---------|----------|
| `oda_gdp_dashboard:countries` | Country list (ISO code and name, aggregates removed) | 86,400 seconds (24 hours) |
| `oda_gdp_dashboard:indicator:<ISO3>:<indicator>:<start>:<end>` | One country's series for one indicator and year range | 3,600 seconds (1 hour) |

Clearing Drupal's caches (`ddev dr cache:rebuild`) also clears these entries. Changes to the
World Bank data appear on the dashboard only after the lifetime expires or the cache is cleared.

### API rate limits and slowness

Checked against the live World Bank API on 2026-12-18:

* No rate limit is documented.
* An uncached request took **17 to 67 seconds**. The same request again took
  about 0.3 seconds, because it is cached on their side.
* Failures can arrive as HTTP 200 with an error body, and as HTTP 502 with an HTML
  body.

One more observation on 2026-12-18: one attempt got no bytes in 240 seconds, and
later requests answered in 20 to 26 seconds.

**A partial outage was seen on 2026-12-18, and it is the shape to design for.**
For about six minutes the `/country/{code}/indicator/{code}` (data) addresses
first hung with **no bytes at all** for 150 and 240 seconds, then answered
**HTTP 502** within a second with a 54 KB HTML page (a World Bank "5xx Error
Page" that names `message.worldbank.org/itsia/waf-block.html`, served through
Cloudflare). In the same minutes the metadata addresses (`/country`,
`/indicator/{code}`, `/incomelevel`) answered normally in under four seconds. It
recovered by itself, after which the same data requests answered in 15 to 39
seconds. Three things follow: the data and metadata paths can fail
**independently**, a fast failure is not a sign of a small problem, and a retry
minutes later is worth more than an immediate one. The client already treats a
502 and a timeout as retryable and never retries by itself.

So the provider's client allows 10 seconds to connect and 90 for the whole request,
sends **one request and never retries**, and marks a timeout or a 429/5xx as
retryable. The importer (M3) will use one request at a time, retry with delay and a
limit, and run in the background where a slow response blocks nobody. Visitors
cannot be affected.

### Licensing

World Bank data is published under CC BY 4.0, which requires attribution.
Indicators store a `source` text, and the proof-of-concept pages show an
attribution line. Other providers will have their own terms, which is why
`source` is stored per indicator.

## Why not...

| Alternative | Why not |
|-------------|---------|
| A node per observation | Orders of magnitude too heavy. ADR 0002. |
| A custom JavaScript chart application | The owner chose Views + Charts, and the proof of concept shows it works. ADR 0003. |
| Feeds, Migrate Plus or DKAN as the importer | Feeds did not declare Drupal 12 support when checked. Migrate Plus works but adds a framework for what is a small, well-understood job. DKAN did not declare Drupal 12 support. We may revisit Migrate for one-off CSV loads. |
| Config Split, Paragraphs, Views Data Export | Not Drupal 12 ready when checked, and not needed for the foundation. |

The "declared Drupal 12 support" status was read from the Drupal.org package feed
on 2026-12-18 and will change. Re-check before adding any contributed module.

## What is built, in one table

| Area | Built | Tested | Planned |
|------|-------|--------|---------|
| Entities and schema | Yes | Yes | Region and unit fields when needed |
| Bulk upsert | Yes | Yes | |
| Views integration | Yes | Yes | Autocomplete filters |
| Table and chart views | Proof of concept | Yes (needs the Charts patch) | Production dashboard |
| DataProvider plugin type | Yes (in `oda_core`, ADR 0009) | Yes (with no provider module enabled) | |
| World Bank URL builder, client, validator, normalizer | Yes | Yes (fixtures, no network) | More API parameters |
| World Bank lookup, areas directory, metadata adapter | Yes (M3 tasks 2 and 3) | Yes (fixtures, no network) | |
| Code to entity ID mapper | Yes (`oda_core`, ADR 0010) | Yes | |
| Metadata synchronization and import planner | Yes (`oda_import`, ADR 0011) | Yes (fixtures, no network) | An `iso2` field on Area, if wanted |
| Observation import: queue, worker, retries | Yes (`oda_import`, ADR 0012) | Yes (fixtures, no network) | |
| Import runs and the record of each request | Yes (`oda_import`, ADR 0013) | Yes, including crashes and real parallel processes | A status page |
| Console preview | Yes | Yes | |
| Cron scheduling, Dataset configuration, import commands | Not started | | M3, next tasks |
| GDP dashboard (`oda_gdp_dashboard`) | Yes, on the development site only. Not in `config/sync/`. | No tests. PHPCS reports one error and two warnings. | Owner decision on live calls from visitor requests (see above) |
| Technical blog | Structure | Configuration round-trip checked (`config:status` clean). No PHPUnit test | Articles |
