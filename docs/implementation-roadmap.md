# Implementation roadmap

Each milestone ends with something you can run and look at. The first three are
done. The rest are plans, and can change as we learn.

| | Milestone | Status |
|-|-----------|--------|
| M0 | Foundation | **Done** |
| M1 | Data model and Views + Charts proof of concept | **Done** (one change from the original plan, noted below) |
| M2 | World Bank provider (`oda_worldbank`) | **Done** (two conflicts to settle before M3, noted below) |
| M3 | Import pipeline (`oda_import`) | **In progress** (tasks 1 to 4 done: plugin type, lookup and mapping, metadata sync and planner, queue worker and observation import. Scheduling next) |
| M4 | Tables and charts: the public MVP surface | Planned |
| M5 | Interactive explorer | Planned, only if M4 shows Views is not enough |
| M6 | Reports and articles | Planned |
| M7 | Hardening and release | Planned |

---

## M0. Foundation: done

* **Built:** DDEV project on Drupal 12.0.1 and PHP 8.5, Composer-managed
  dependencies, Drush 15, Git repository (no commits yet), `.gitignore`,
  `.editorconfig`, PHPCS configuration, configuration export directory, install
  script, README and docs.
* **Drupal APIs:** Configuration Management.
* **Files:** `.ddev/`, `composer.json`, `phpcs.xml.dist`, `scripts/install-site.php`,
  `config/sync/`, `docs/`.
* **Test:** a fresh install from `config/sync` with one command. Done: the
  database was emptied and `install-site.php --existing-config` rebuilt the whole
  site in about five seconds, with `config:status` showing no differences.
* **Outcome:** a reproducible site.
* **Surprises:** Drush 15 behaves differently from older Drush (ADR 0005),
  Drupal 12's packaged core omits its test classes (ADR 0006), and Drupal cannot
  install from configuration with the Standard profile, so the project records
  the Minimal profile (ADR 0004).

## M1. Data model and proof of concept: done

* **Built:** `oda_core` with Area, Indicator, Observation; unique key and indexes;
  bulk upsert; Views integration; permissions. Table and chart views as a
  proof of concept. The `technical_article` content type and `/blog`.
  Skeletons of `oda_worldbank` and `oda_import`.
* **Drupal APIs:** Entity API (attributes), Database API (upsert, transactions),
  Views data, Cache tags, Config API.
* **Files:** `web/modules/custom/oda_core/src/**`, `oda_core.permissions.yml`.
* **Tests:** Kernel tests for schema, uniqueness, upsert, validation, access,
  Views, Charts, and module installation. See the final report for exact results.
* **Outcome:** `/oda/poc/table` and `/oda/poc/chart` work with seeded data.
* **Changes from the original plan:**
  * The **ImportRun** entity and **Dataset** configuration entity are **not built
    yet**. The foundation task asked for three entities. They move to M3 and M4,
    where they have a user.
  * The **`DataProvider` plugin type** moves to M2, because it should be designed
    with its first consumer.

## M2. World Bank provider: done

* **Built:** in `oda_worldbank`: the `DataProvider` plugin type (attribute,
  interface, manager), the World Bank URL builder, HTTP client, validator and
  normalizer, the `worldbank` provider plugin, and the console command
  `oda:worldbank:preview`. Plus a `ddev phpstan` command with a committed
  configuration. Design: [world-bank-provider.md](world-bank-provider.md).
* **Drupal APIs:** Plugin API (attribute discovery, `DefaultPluginManager`),
  `http_client` (Guzzle 8), Dependency Injection, Logger, Symfony Console
  (`#[AsCommand]`, found by core's compiler pass), Cache API (plugin definitions).
* **Files:** `oda_worldbank/oda_worldbank.services.yml`, `src/Attribute`,
  `src/Model`, `src/Exception`, `src/WorldBank`, `src/Plugin/DataProvider`,
  `src/Command`, `tests/fixtures/` (labelled real or hand-built),
  a second provider in a test module (first `oda_worldbank_test`, now
  `oda_core/tests/modules/oda_core_test`) that proves reuse;
  `phpstan.neon.dist`, `phpstan.tests.neon.dist`, `.ddev/commands/web/phpstan`.
* **Test:** Unit and Kernel tests with saved responses and a mocked HTTP client. No
  test calls the live API. A scope-guard test fails if the module starts to store
  anything. The preview command is also checked to leave `oda_area`,
  `oda_indicator` and `oda_observation` untouched. See the final report for exact
  results.
* **Outcome:** `ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA --date=2023 --live`
  prints the address, the HTTP result, the paging, the credit and the first rows,
  and stores nothing.
* **Changes from the original plan:**
  * The command takes options only (`--indicators`, `--areas`), not positional
    arguments, because three kinds of request need different parts.
  * The contract has **three kinds** of request (observations, areas, indicators),
    because an observation response does not say whether an area is a country or
    a region.
  * `oda_worldbank` is **enabled on the dev site**, so `config/sync/core.extension.yml`
    gained one line.
* **To settle before M3:**
  1. ~~Move the plugin type out of `oda_worldbank`~~ **Done** in M3 task 1
     (ADR 0009). It now lives in `oda_core`.
  2. ~~**Income groups.**~~ **Done** in M3 tasks 2 and 3. Observation responses give
     no 3-letter code for five income-group areas. The areas list resolves them
     (task 2), and the metadata adapter keeps their observations through
     `normalizeWithMetadata()` (task 3). The plugin's own `normalize()` still leaves
     them out, by design.

## M3. Import pipeline

* **Build:** in `oda_import`: planner, queue worker, lock, retry rules, run log,
  Dataset configuration entity, status page, console commands. The planner, the
  queue worker and the retry rules are done; the rest are not.
* **Drupal APIs:** Queue API (`#[QueueWorker]`), Cron API, Lock, State, Logger,
  config entities, Symfony Console (`#[AsCommand]`).
* **Files:** `oda_import/src/Plugin/QueueWorker/`, `src/Command/`,
  `src/Entity/` (ImportRun, Dataset), `config/schema/`.
* **Test:** Kernel tests with a mocked provider: running twice changes nothing,
  timeout is retried, error body is not, one bad row rejects the chunk. No test
  calls the live API.
* **Outcome:** `ddev dr cron` loads real data for a chosen dataset, and running it
  again changes nothing.
* **Task 1, done:** the `DataProvider` plugin type moved from `oda_worldbank` to
  `oda_core` (ADR 0009, [data-provider-contract.md](data-provider-contract.md)).
  Same service id, same hook, same plugin directory; only namespaces changed.
* **Task 2, done:** World Bank area and indicator lookup, and the map from codes
  to entity IDs. The five income groups were found in the live areas list, so
  the Area entity needed no change. The mapper is `oda_core.entity_id_mapper`
  (read only, provider neutral). The lookup and the reference mapper are in
  `oda_worldbank`. See [ADR 0010](adr/0010-lookup-and-entity-id-mapping.md) and
  [world-bank-provider.md](world-bank-provider.md).
* **Task 3, done:** metadata synchronization and the import planner, in
  `oda_import`. A provider can now say what its areas and indicators are, through an
  optional capability (`MetadataAwareProviderInterface`) that extends the contract
  and does not change `normalize()`. The synchronizer creates the missing Area and
  Indicator entities (create only, type always explicit) and the planner returns an
  inspectable plan: statuses and IDs for every code, one request for each usable
  indicator, and the largest number of observations the import can bring. The five
  income groups are described from the areas list and kept by
  `normalizeWithMetadata()`. No observation is fetched or written. See
  [ADR 0011](adr/0011-metadata-synchronization-and-import-planning.md).
* **Task 4, done:** the queue worker and the import of observations. An approved
  plan becomes one queue item for each of its requests, each carrying the whole
  plan (`ImportTask`, versioned, restored with a closed list of classes). The
  worker fetches a request, has the provider place the rows with the plan's
  metadata, looks the entity IDs up again in bulk, and writes through
  `upsertMultiple()`. Retries are bounded (four attempts, a wait that doubles from
  a minute with jitter), a fault that cannot pass is not retried, and an item that
  cannot be read is dropped rather than run for ever. The five income groups are
  imported under `HIC`, `LIC`, `LMC`, `UMC` and `INX` from the real saved answers.
  See [ADR 0012](adr/0012-queue-worker-and-observation-import.md).
* **Run record, done** (after task 4, with the owner's approval of the design):
  `ImportRun` and a table with one row for each request that has ended. A request
  is recorded once, by the database, so a queue item that comes back after a crash
  is not counted twice; the status of a run is read from those records; the same
  work cannot have two open runs; and a run that was left behind is closed by a
  sweep. See [ADR 0013](adr/0013-import-runs-and-request-records.md).
* **Next (recommended):** the scheduler. **Nothing enqueues a plan by itself yet**,
  so an import starts only when something calls `ImportQueue::enqueue()`, and
  **nothing runs the sweep on a schedule** (queuing calls it once when it meets a
  run that was left). A cron hook needs: which datasets are due (a Dataset config
  entity, or a simpler list to begin with), and a decision on how long to keep old
  runs.
* ~~**Decision needed:** whether the run log is a content entity or the Drupal
  log.~~ **Decided and built:** an entity, with the record of each request in a
  table of its own.
* **Decision needed:** whether Area gets a field for the provider's 2-letter code.
  Today the plan carries it, and an entity cannot say that `XD` means `HIC`. A field
  needs an update hook and the owner's approval.
* **Decision needed:** whether stored entities may ever be updated from a
  provider's list. Today none is (create only, differences are warnings). Updating
  needs a rule for who wins over an edit made on the site.

## M4. Tables and charts: the MVP surface

* **Build:** turn the proof-of-concept views into the public `/explore` page.
  Install Chart.js locally and turn the CDN off. Autocomplete filters to get past
  the 100-entry limit. Attribution on every chart. A keyboard and screen reader
  check.
* **Drupal APIs:** Views, Cache API (tags and contexts), Libraries.
* **Test:** Kernel and Functional tests; manual accessibility check.
* **Outcome:** a visitor picks countries and an indicator and sees a chart and a
  table, with the World Bank attribution.

## M5. Interactive explorer (only if needed)

Build a custom JavaScript explorer **only if** M4 shows that Views + Charts
cannot meet a real requirement (for example two indicators on two axes, or a map).
It would use a cacheable JSON endpoint, a Drupal library and behavior, and
FunctionalJavascript tests. We do not plan for it until there is a gap to fill.

## M6. Reports and articles

* **Build:** a Report content type, a way to embed a chart in an article, generated
  summary figures (growth and ranking), and the first technical articles.
* **Drupal APIs:** Field API, formatters, Views blocks, Twig.
* **Decision needed:** CSV export. The Views Data Export module did not declare
  Drupal 12 support when checked. Alternatives are a small custom controller or
  waiting for the module.

## M7. Hardening and release

* **Build:** performance and cache audit, a security review, accessibility audit,
  a Drupal Recipe so others can install the platform in one step, and a tagged
  release. Prove reuse with a **second provider** (weather or education, not yet
  researched).
* **Test:** the full suite in CI.
* **Outcome:** an installable, documented, reusable platform.
* **Pre-release checks:** Drush 15 stable instead of the release candidate,
  Charts upstream fix instead of the patch, the licence of every bundled library.

---

## Blog articles, by milestone

See [blog-publishing-plan.md](blog-publishing-plan.md). Articles 1 to 4 can be
written now from M0 and M1. The provider articles can now be written from M2.
The rest follow M3.

## Risks to watch

| Risk | Where | Mitigation |
|------|-------|------------|
| Charts patch is wrong or dropped | M4 | `ChartsViewTest` fails if the problem returns. Check upstream before each release. |
| World Bank slowness or format drift | M2, M3 | Mocked tests, plus a manually run live check (`--live`). Keep the real fixtures current. |
| `oda_core` grows with the provider contract | M3 and later | A test keeps it free of any one provider. If it grows too far, the contract can become its own module (ADR 0009). |
| Hand-built fixtures (forecast status, nulls) differ from reality | M3 | Replace them when a real example is found. |
| A name or a type changes at the source after the entity was stored | M3 | The synchronizer creates and never updates. A difference is a warning on the plan. Decide an update rule before anything depends on current names. |
| The plan holds the only record that `XD` means `HIC` | M3 | The Area entity has no field for the 2-letter code. The worker must use the plan's description. Decide on a field before the worker is built. |
| Large imports and slow Views | M3, M4 | Chunked writes, indexes, limit rows per chart, measure before optimizing. |
| A plan queued twice runs twice | M3 | **Closed by the run record**: the same work cannot have two open runs, and the database refuses the second. |
| Runs accumulate | M3 | Nothing deletes old runs. A site that imports daily has a row for each. Decide how long to keep them when the scheduler is built. |
| The abandonment limit of a day assumes cron runs about hourly | M3 | A site that runs cron less often must raise it in `oda_import.run_sweeper`, or runs that only wait for cron are closed. |
| A queue item carries its whole plan | M3 | 166 KB measured for a plan covering every World Bank area, once per indicator. Bounded, and the price of each item standing alone. Measure again before queuing many indicators at once. |
| Drupal 12 gaps in contributed modules | all | Re-read the Drupal.org package feed before adding any module. |
