# 0011. Metadata synchronization and import planning

* Status: Proposed. Implemented in M3 task 3, and waiting for the project owner's review.
* Date: 2026-12-18

## Context

An observation row holds the IDs of an Area and an Indicator, so an import cannot
write one until both entities exist. [ADR 0010](0010-lookup-and-entity-id-mapping.md)
made it possible to look a code up and to say which stored entity it means. It left
two questions open, and M3 task 3 had to answer them **without changing
`DataProviderInterface::normalize()`**:

1. **Who creates the entities that are missing?** The mapper only reads.
   `oda_worldbank` may not use storage (`ScopeGuardTest`).
2. **How does the areas list reach the normalizer?** `normalize(RawResponse)` has no
   parameter for it, so through the plugin the five income groups are still left
   out.

Four facts shaped the answer.

1. **The planner must work for any provider.** `oda_import` depends on `oda_core`
   only, and `oda_core` may not name the World Bank (`ProviderIndependenceTest`). The
   generic planner therefore cannot call the World Bank `Normalizer`,
   `AreaDirectory` or `MetadataLookup`.
2. **The Area entity cannot say what it is by default.** Its `type` defaults to
   `country`, so an area saved without a type is a country. An income group saved
   that way would be wrong, and nothing would complain.
3. **The Area entity has no field for the 2-letter code.** It holds `code`, `name`
   and `type`. The code that observation responses use for an income group (`XD`)
   can be kept nowhere on the entity.
4. **The database must not decide how codes compare.** The default MySQL collation
   is case-insensitive (ADR 0010).

## Decision

**Placement.**

| Part | Lives in | Why |
|------|----------|-----|
| `Metadata\MetadataAwareProviderInterface`, `MetadataDescription`, `AreaDescriptor`, `IndicatorDescriptor`, `MetadataProblem`, `MetadataFailure` | `oda_core` | The words a provider and the importer use to talk about metadata. Plain read-only data, with no provider's name in it. A test fails if one appears. |
| `Sync\MetadataSynchronizer` and its report objects | `oda_import` | The **only** code that saves Area and Indicator entities. |
| `Plan\ImportPlanner` and its plan objects | `oda_import` | Generic planning. It asks the plugin manager for a provider by id. |
| `Metadata\MetadataAdapter` (service `oda_worldbank.metadata_adapter`) | `oda_worldbank` | Knows the World Bank. Coordinates `MetadataLookup`, `AreaDirectory` and `Normalizer`. Never touches storage. |

**An optional capability, not a change to the contract.**
`MetadataAwareProviderInterface` extends `DataProviderInterface` and adds two
methods. The generic contract is as it was.

| Method | What it does |
|--------|--------------|
| `describeMetadata(DataRequest $scope): MetadataDescription` | Says what the areas and indicators of a scope are. It may use the network, as `fetch()` does. It stores nothing. |
| `normalizeWithMetadata(RawResponse, MetadataDescription): NormalizedResult` | `normalize()` with the metadata at hand, so that nothing is left out for want of context. It uses no network. |

The planner asks a provider for the capability with `instanceof`. A provider
without it still works for everything else. The planner refuses it with a clear
message and sends nothing. `WorldBankProvider` implements the capability and hands
both calls to the adapter. A unit test pins the generic contract at its seven
methods and the unchanged `normalize()` signature.

**The description is plain data.** `MetadataDescription` holds the provider id, a
list of `AreaDescriptor` (code, name, type or `NULL`, aliases, the name the request
used), a list of `IndicatorDescriptor` (code, name, description, source) and a list
of `MetadataProblem` (which code, why, and a message). It holds no service, so a
plan can carry it and a queue worker can read it later.

**What synchronization does.** `MetadataSynchronizer` takes a description and, for
each area and indicator, finds out what is stored.

| Situation | Result |
|-----------|--------|
| No entity has the code, and the details are complete | The entity is created (`Created`). A dry run says `WouldCreate` and stores nothing. |
| Exactly one entity has the code | `Reused`. **Nothing on it is changed.** If the name, type, description or source differs from what the provider says, a warning says so. |
| Only a case variant is stored (`bra` for `BRA`) | `CaseMismatch`. Not used, and nothing is created beside it. |
| Several entities have the code | `Ambiguous`. None is chosen. |
| The provider describes one code in different ways | `Ambiguous`. None is used. Two indicator codes that differ only in case are both `Ambiguous`. |
| The same description is repeated | Used once, with a warning. |
| The provider says it does not know the code | `Unknown`. |
| The area has no type, or its code is not in capitals, or the entity fails its own validation | `Invalid`. Nothing is created. |

* **The type is always set explicitly.** An area with no known type is refused. It is
  never made a country by default.
* **Create only.** No field of a stored entity is ever updated. Once stored, a name
  or a description may have been edited by a person, and nothing records who edited
  it. Updating would need a rule for who wins, and that rule is not decided. The
  differences are reported, not applied.
* **All or nothing for storage.** Everything that is created in one run is saved
  in one transaction. If saving fails, the transaction is rolled back, the entity
  caches are cleared, and a `MetadataSyncException` is thrown. A code the provider
  could not describe does not stop the others: it is reported in its own entry.
* **Bounded lookups.** Existing entities are found with the read-only mapper: one
  query for each batch of 200 codes, and none for a code that is already known.
  Validation of a new entity runs the entity's own `UniqueField` check, one extra
  `SELECT` for each new area.
* One log line summarizes a run that created something or found a problem. A
  dry run logs nothing.

**The planner.** `ImportPlanner::plan(string $provider, DataRequest $scope, bool $dryRun = FALSE)`
works in a fixed order, and only the second step uses the network.

1. Refuse an unknown provider, one without the capability, one that cannot give
   observations, and any scope the provider refuses. Repeated codes are removed, with
   a warning.
2. Ask the provider to describe the scope. A transport or response failure is passed
   on as it is, with its retry flag, and nothing is stored.
3. Check that the description is the provider's own. Set aside what was not asked
   for, with a warning. A requested code that the provider neither described nor
   reported becomes an `Unknown` problem. It is never dropped without a trace.
4. Synchronize.
5. Ask the mapper again for the IDs. The plan holds what was read back, not what the
   synchronizer reported. If the two differ, the entry is corrected or marked.
6. Build the plan.

The plan is plain data (`ImportPlan::toArray()` gives JSON-safe values). It lists
every area and indicator with its status and ID, the problems and warnings, and **one
`DataRequest` for each usable indicator**, because a provider may accept one
indicator at a time. It has a status (`Ready`, `Partial` or `Blocked`) and a ceiling
for the work (`ObservationScope`: indicators times areas times periods). A dry run
plan and a blocked plan are not executable. The plan does not fetch or save
observations.

**Income groups.** The adapter builds the area descriptors from the provider's own
areas list. (Verified live on 2026-12-18: see
[world-bank-provider.md](../world-bank-provider.md#which-code-a-request-may-use-and-which-code-comes-back).) `XD` is described as `HIC`, type `aggregate`, name "High income", with
`XD` as an alias, because the list says so. **No code or name of an income group is
written into `src`**: a test scans the module's string literals for them. The area
is created like any aggregate, and `normalizeWithMetadata()` rebuilds the directory
from the descriptors, so the observations of all five groups are kept and carry the
3-letter code. The observation rows of an import will map to entity IDs through the
plan.

**Failures.**

| Failure | Result |
|---------|--------|
| Unknown provider, no capability, no observations, a scope the provider refuses | `InvalidRequestException`. Nothing was sent or stored. |
| Network or HTTP failure while describing | The `TransportException` is passed on. Nothing is stored. |
| An answer that cannot be used as a whole | `InvalidResponseException`. Nothing is stored. |
| One code is unknown, invalid, conflicting or ambiguous | Its entry says so. The others go on. The plan is `Partial`. |
| Nothing usable is left | The plan is `Blocked` and not executable. |
| Storage fails | Rolled back, `MetadataSyncException`. No plan is made. |

**Idempotency.** A second run finds every entity and creates nothing. The first run
creates; the second reports the same IDs as `Reused`. Tests count the rows and the
`INSERT` statements to prove it.

**`ReferenceMapper` is not on the planner's path.** It was made for callers that
start from observation rows with a 3-letter and a 2-letter code. The planner starts
from descriptors whose code is already the one the platform stores, so the neutral
`EntityIdMapper` is enough. Using `ReferenceMapper` would put World Bank code on the
generic path. A test checks that the two give the same IDs for the five income
groups. `ReferenceMapper` is unchanged.

**Alternatives that were not taken.**

| Alternative | Why not |
|-------------|---------|
| Add a directory parameter to `normalize()` | Changes the contract every provider implements. It was ruled out. |
| Let the planner call the World Bank `Normalizer` | `oda_import` would depend on `oda_worldbank`, and every provider would need its own branch. |
| Let `oda_worldbank` create the entities | It may not touch storage, and its guard test says so. |
| Update stored entities from the provider's list | No rule yet for edits made on this site. |
| Add an `iso2` field to Area | A schema change. It needs the owner's approval. |
| Write the five income groups into the code | They come from the list. A group the list adds later would be missed. |

## Consequences

* The importer can plan without writing observations, and can show a person what an
  import would do before it does it. `dryRun: TRUE` goes as far as the last
  network call and stores nothing.
* The queue worker (a later task) gets a plan that already holds entity IDs and
  ready requests. It still has to fetch, call `normalizeWithMetadata()` with the
  plan's description, map the rows through the plan, and write with
  `upsertMultiple()`.
* **The 2-letter code is not stored.** The entity cannot say that `XD` means `HIC`.
  The plan carries the alias in its description, and the worker must use that
  description. Rebuilding it later means calling the provider again. Storing the
  code on the Area needs a field and an update hook, and so the owner's approval.

  Checked against the live World Bank API on 2026-12-18, which narrowed what this
  costs. A request may use **either** code (`/country/HIC/...` and
  `/country/XD/...` returned byte-identical answers), so not storing the 2-letter
  code never blocks a request. But an answer names **every** area by its 2-letter
  code, and for the five income groups it gives no other, so placing those rows
  always needs the areas list. Carrying the description in the plan is therefore
  not a workaround for a missing field: it is the only thing that can do the job
  at all, and a stored `iso2` field would just save the second lookup. A plan
  survives PHP serialization, which is how a queue item travels, and a restored
  plan still places the rows (both are tested). Its JSON form
  (`toArray()`) holds each area's code and aliases, but not as a
  `MetadataDescription`, so a worker that kept only the JSON would have to rebuild
  one before calling `normalizeWithMetadata()`.
* **Create only.** A name changed at the source is not applied. It shows up as a
  warning on the next plan.
* **Each plan costs network.** The World Bank adapter reads the whole areas list
  (page by page) and one request for each indicator. A worker should plan once per
  import and keep the plan.
* **Stored duplicates are reported, not repaired.** Nothing here removes an entity.
* `oda_import` is now allowed to save Area and Indicator entities, and a test
  limits that to one file (`MetadataSynchronizer`). It still may not write
  observations, use a queue or cron, or name a provider.
* `phpstan.neon.dist` and `phpstan.tests.neon.dist` cover `oda_import`.

**Still out of scope:** observation imports, `upsertMultiple()` calls, queue
workers, cron, batch execution, an `ImportRun` entity, new entity types or fields,
database changes, and anything about Charts.
