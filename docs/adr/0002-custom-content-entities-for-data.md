# 0002. Store data in lightweight custom content entities

* Status: Accepted
* Date: 2026-12-18

## Context

The platform will hold hundreds of thousands of numbers (indicator by country by
year). The owner decided to store them in Drupal **custom content entities**
rather than nodes or an unmanaged table.

Alternatives we rejected:

* **One node per observation.** A node costs several database rows, revisions,
  path aliases and search entries. Imports would be very slow and the database
  would be far larger than the data.
* **A JSON blob per dataset.** Cannot be filtered, sorted or joined in SQL.
* **A raw SQL table with hand-written Views integration.** Works, but we would
  rewrite what the Entity API gives for free (access, Views data, list
  caching).

## Decision

Three small content entity types in `oda_core`: `oda_area`, `oda_indicator`,
`oda_observation`. Defined with the `#[ContentEntityType]` attribute.

"Lightweight" is deliberate:

* **No revisions, translations or bundles.** There is no requirement for them.
  Adding them later is possible but would change tables, so we only add them when
  a requirement exists.
* **Observation has no UUID, label or langcode.** It is a row of a measurement,
  not a document.
* **Observation turns off entity caching** (static, persistent and render). With
  tens of thousands of rows, caching each one costs more than it saves.

Observation uses a **database-enforced unique key** on
`(indicator, area, period)` and a custom storage method,
`ObservationStorage::upsertMultiple()`, for bulk writes. See
`docs/data-model.md`.

## Consequences

Good:

* Views understands the tables with almost no custom code (`EntityViewsData`).
* One observation per indicator, area and period is guaranteed by the database,
  not only by our code. Importing twice cannot create duplicates.
* Access control, cache tags and schema updates use standard Drupal mechanisms.

Costs:

* `upsertMultiple()` writes with a single SQL statement per chunk. That bypasses
  entity save hooks, so it clears list cache tags itself. Code that needs hooks
  for each observation must not use it.
* Drupal does not create database foreign keys for entity references. Orphaned
  observations are therefore possible if an area or indicator is deleted. This is
  a known limitation, not yet handled. See "Unresolved" in `docs/data-model.md`.
* The Views entity-reference select widget lists at most 100 entities (a core
  limit we checked). Indicators beyond that need an autocomplete, which is
  future work.
