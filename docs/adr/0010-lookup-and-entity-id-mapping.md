# 0010. Metadata lookup and entity ID mapping

* Status: Proposed. Implemented in M3 task 2, and waiting for the project owner's review.
* Date: 2026-12-18

## Context

M3 task 2 asks for two things that do not store anything: a reliable lookup of
World Bank areas and indicators, and a map from external codes to the IDs of the
entities that already exist in `oda_core`. Observation rows carry entity IDs, so
an importer cannot write one until it can say which area and which indicator a
code means, and say so without guessing.

Three facts decided the shape of the work.

1. **The module rules conflict with a naive placement.** `ScopeGuardTest` keeps
   `oda_worldbank` free of entity storage, the database, queues and cron, and lets
   it depend on `oda_core` only. A mapper that reads entity storage cannot live
   there. `ProviderIndependenceTest` keeps `oda_core` free of any provider's name,
   so the mapper cannot know about the World Bank either.
2. **The income groups are in the areas list.** Observation responses give no
   3-letter code for five areas (`XD`, `XM`, `XN`, `XT`, `XY`). The live
   `/country` list (captured 2026-12-18, 296 records on one page) holds them as
   aggregates: `HIC`, `LIC`, `LMC`, `UMC` and `INX`, with the 2-letter codes
   `XD`, `XM`, `XN`, `XT` and `XY`. Every `id` and every `iso2Code` in the list is
   non-empty and unique. The `/incomelevel` list agrees.
3. **The database decides how codes compare.** On the MySQL used here, the default
   collation is case-insensitive, so `code IN ('bra')` finds `BRA`. A mapper that
   trusts the database to compare codes would accept a near match without saying
   so, and would behave differently on another database.

## Decision

**Placement.**

| Part | Lives in | Why |
|------|----------|-----|
| `Mapping\EntityIdMapper` (and its result objects) | `oda_core` | It reads entity storage, which `oda_worldbank` may not. It names no provider, and a test fails if it does. |
| `Lookup\MetadataLookup`, `AreaDirectory`, `ReferenceMapper` and the metadata objects | `oda_worldbank` | They know the World Bank layout. They reach storage only through the `oda_core.entity_id_mapper` service. |
| The importer that uses both | `oda_import`, later | It is the first thing allowed to write. |

**The mapper only reads.** It makes one aggregate entity query for each batch of
200 codes (`SELECT id, code ... WHERE code IN (...) GROUP BY id, code`). It never
loads an entity and never saves one. A test fails if the mapper's source contains
a save, a delete, an insert or an update, or if a mapping changes any table.

**Codes are compared in PHP, not trusted to the database.** The query only narrows
the candidates. The mapper then checks exact equality itself, so the result is the
same on a case-sensitive and a case-insensitive database.

| Rule | Detail |
|------|--------|
| Area codes | Matched in capitals (ASCII `strtoupper`). Area codes are capital letters and digits by convention (`BRA`, `1W`), and the World Bank writes them that way. The entity does not enforce the case. |
| Indicator codes and provider ids | Matched exactly. A World Bank indicator code is case-sensitive text. |
| Exactly one exact match | `ResolvedCode` with the entity id. |
| More than one exact match | `Ambiguous`. All the candidate ids are reported. Nothing is picked. |
| Only a near match (a case variant) | `CaseMismatch`. It is reported, never used. |
| No match | `NotFound`. |
| Empty, spaced, control-character or over-long code | `InvalidCode`. No query is made for it. |

A code that cannot be resolved is returned with a reason. It is never silently
dropped and never mapped to something close.

**Income groups come from the areas list, with nothing guessed.** An observation
whose 3-letter code is empty is looked up in the `AreaDirectory` by its 2-letter
code. The directory is built from `/country`, so the answer is the areas list's
own: code `HIC`, type `aggregate`, name "High income". No pair is written into
`src`. The five expected pairs appear only in tests, pinned to the real capture.

A reference that does have a 3-letter code that the list does not know is **not**
retried with its 2-letter code, because that could match another area. A 2-letter
code shared by two areas is not indexed and is reported as ambiguous.

The Area entity needs **no schema change**. `code` is at most 16 characters and
`type` accepts `aggregate`, so an income group is an area like any other
aggregate. A test validates (but does not save) Area entities for all five.

**Pagination is safe, not clever.** `MetadataLookup` reads pages until the header's
last page, never asks past it, and refuses a list whose pages disagree about the
page count or the total, whose echoed page is not the requested one, or whose
record count does not match the announced total. Limits (50 pages, 5,000 areas,
100 records for an indicator, 60 indicators) are checked before the next request.
There are **no retries**. A transport failure stops the lookup, as ADR 0009 says
retry policy belongs to the queue worker.

## Consequences

* The importer can map without loading entities, with a bounded number of queries
  (412 codes cost exactly 3), and can tell "not stored yet" from "stored twice".
* The mapper does not make the missing area or indicator. Creating them is a
  separate step with its own approval (and must set `Area.type` explicitly,
  because the entity's default is `country`). **Answered in M3 task 3:**
  `oda_import`'s `MetadataSynchronizer` creates them, and sets the type explicitly
  ([ADR 0011](0011-metadata-synchronization-and-import-planning.md)).
* **The provider plugin path does not yet use the areas list.**
  `DataProviderInterface::normalize(RawResponse)` has no place for a directory, so
  through the plugin the five income groups are still left out and counted. The
  `Normalizer` service does accept a directory and keeps them. Whether the
  contract grows a parameter, or the importer calls the service directly, was the
  next task's decision. It was not changed here, because it changes the DataProvider
  architecture. **Answered in M3 task 3:** neither. An optional capability
  interface, `MetadataAwareProviderInterface`, gives a provider a second method,
  `normalizeWithMetadata()`, and `normalize()` stays as it was. The plugin path
  `normalize()` still leaves the five groups out. The planned path keeps them.
* Under a case-insensitive collation, two indicator codes that differ only in case
  cannot both be stored. The unique key would refuse the second. None is known to
  exist.
* The list changes over time. The saved fixtures are snapshots of 2026-12-18.
* `oda_core` grows by one folder, `src/Mapping`, which stays provider-neutral.
