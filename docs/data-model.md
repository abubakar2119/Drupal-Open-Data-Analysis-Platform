# Data model

The platform stores data in three small Drupal **content entities**, all defined
in `oda_core`. This page explains what they hold, how they relate, and which
database rules protect them. The reasons for the design are in
[ADR 0002](adr/0002-custom-content-entities-for-data.md).

## The picture

```
 oda_indicator                  oda_observation                    oda_area
 -------------                  ---------------                    --------
 id                  1 ◄──────  indicator  (reference)
 provider                       area       (reference)  ──────►  1  id
 code                           period     "2022"                    code    "BRA"
 name                           value      number or empty           name    "Brazil"
 description                    obs_status                           type    country | aggregate
 source                         fetched    timestamp

 unique: (provider, code)       unique: (indicator, area, period)    unique: code
```

One **observation** says: "for this indicator, in this area, in this period, the
value was this number". Reading across: GDP of Brazil in 2022 is one row.

In plain terms:

* An **Area** is a place: a country (`BRA`, Brazil) or an aggregate such as the
  World (`WLD`) or a region.
* An **Indicator** is a thing that is measured: "GDP (current US$)" or
  "Population, total".
* An **Observation** is one measured number for one indicator, one area and one
  period.

## Area (`oda_area`)

| Field  | Type | Required | Notes |
|--------|------|----------|-------|
| `id`   | serial integer | yes | Internal key. Observations point to this. |
| `code` | string, 16 | yes | The provider's area code, for example `BRA`. **Unique.** Also checked by a validation constraint, so forms give a friendly error. |
| `name` | string, 255 | yes | Display name. Used as the entity label. |
| `type` | list of text | yes | `country` (default) or `aggregate`. |

Aggregates (regions, income groups, the world) are stored as areas of type
`aggregate` so that charts can compare a country with its region or the world.
World Bank aggregates are recognizable because their region id is `NA`.

The five World Bank income groups need no special case. The areas list holds them
as aggregates with the codes `HIC`, `LIC`, `LMC`, `UMC` and `INX`, which fit the
16-character `code` and the `aggregate` type. Observation responses name them by
a 2-letter code instead (`XD`, `XM`, `XN`, `XT`, `XY`) and leave the 3-letter code
empty, so the areas list is what connects the two. The model was not changed for
this. The type's default is `country`, so whatever creates an area must set the
type explicitly. `MetadataSynchronizer` does, and refuses an area whose type is not
known instead of defaulting it.

**The 2-letter code is not stored.** The Area has no field for it. `XD` is known only
to the provider's description of the area (and so to the import plan). This is a
known limit, not an oversight: a field would be a schema change and needs the
project owner's approval. See [ADR 0011](adr/0011-metadata-synchronization-and-import-planning.md).

## Indicator (`oda_indicator`)

| Field         | Type | Required | Notes |
|---------------|------|----------|-------|
| `id`          | serial integer | yes | Internal key. |
| `provider`    | string, 32 | yes | Which source defines this code, for example `worldbank`. |
| `code`        | string, 128 | yes | The provider's code, for example `NY.GDP.MKTP.CD`. |
| `name`        | string, 512 | yes | Display name. Used as the entity label. |
| `description` | long text | no | Longer explanation. |
| `source`      | string, 255 | no | Source and attribution text, for example "World Development Indicators". |

The pair `(provider, code)` is **unique**. The same code from two providers is two
indicators. This is what lets a second provider be added without a clash.

## Observation (`oda_observation`)

| Field        | Type | Required | Notes |
|--------------|------|----------|-------|
| `id`         | serial integer | yes | Internal key. Never needed by importers. |
| `indicator`  | reference to Indicator | yes | |
| `area`       | reference to Area | yes | |
| `period`     | string, 16 | yes | `2022`, `2022Q1` or `2022M01`. Text on purpose: yearly, quarterly and monthly data can share the table, and sorting the text sorts time within one frequency. |
| `value`      | double-precision number | **no** | `NULL` means "the source has no number". That is different from `0`. |
| `obs_status` | string, 32 | no | The provider's quality flag, for example an estimate marker. Empty by default. |
| `fetched`    | timestamp | yes | When we last retrieved this value. |

What it deliberately does **not** have: revisions, translations, bundles, a UUID
or a label. It is a measurement, not a document.

### The unique rule

The database enforces a **unique key on `(indicator, area, period)`**
(`oda_observation__natural_key`). Two rows with the same three values cannot
exist, whatever code tries to write them. Any attempt to save a duplicate through
the normal entity `save()` fails.

### Indexes

| Table | Name | Columns | Used for |
|-------|------|---------|----------|
| `oda_observation` | `oda_observation__natural_key` (unique) | indicator, area, period | The unique rule, the upsert, and "all years for one country and indicator". |
| `oda_observation` | `oda_observation__indicator_period` | indicator, period | "All countries for one indicator in a period range". Chart queries. |
| `oda_observation` | `oda_observation__area_period` | area, period | "All indicators for one country over time". |
| `oda_area` | `oda_area__code` (unique) | code | Lookup by code. |
| `oda_indicator` | `oda_indicator__provider_code` (unique) | provider, code | Lookup by code. |

Drupal normally adds one index per reference column automatically. The ones for
`indicator` and `area` on observations are removed in `OdaStorageSchema` because
the composite indexes above already cover them, and each extra index slows down
bulk writes.

### Required columns are NOT NULL

A column the entity marks as required is also `NOT NULL` in the database. Drupal
does this by itself only for entity keys (the core code has an open `@todo`), so
`OdaStorageSchema` adds it. It matters for the unique key: databases treat every
`NULL` as different from every other `NULL`, so an observation with a `NULL`
period would never be recognized as a duplicate. With `NOT NULL`, even plain SQL
that skips every check in the entity API cannot create one. A test inserts such a
row directly and expects the database to refuse it.

Optional columns (`value`, `obs_status`, and an indicator's `description` and
`source`) stay nullable.

### The number type

Drupal's default `float` field becomes a single-precision database column, which
keeps about 7 digits. A GDP such as `1802212206814.5` would be corrupted. The
`value` column is therefore overridden to `DOUBLE` in `OdaStorageSchema`. A test
writes and reads that exact number back.

## Mapping codes to entity IDs

Observation rows hold the **entity IDs** of the area and the indicator, not their
codes. A code and an ID are different things: `BRA` is a code, `1` is the ID the
database gave it, and no rule says one can be turned into the other. The
`oda_core.entity_id_mapper` service (`Drupal\oda_core\Mapping\EntityIdMapper`)
answers the question "which stored entity has this code?" and only that.

```php
$result = $mapper->mapAreas(['BRA', 'hic', 'ZZZ']);
$result->id('BRA');      // 1
$result->problem('ZZZ'); // UnresolvedCode: NotFound, with a message
```

| Rule | Detail |
|------|--------|
| Reads only | It never creates, updates or deletes, and never loads an entity. |
| Few queries | One aggregate query for each batch of 200 codes (`SELECT id, code ... WHERE code IN (...) GROUP BY id, code`). |
| Unique keys | Areas by `code` (`oda_area__code`). Indicators by `provider` and `code` (`oda_indicator__provider_code`). The same indicator code under two providers is two indicators. |
| Case | Area codes are matched in capitals, so `hic` finds `HIC`. Indicator codes and provider ids are matched **exactly**. |
| The database does not decide | The query narrows the candidates, then PHP checks exact equality. MySQL's default collation would otherwise match `bra` to `BRA` in silence. |
| Nothing is silently mapped | Each requested code comes back as a `ResolvedCode` (with the ID) or an `UnresolvedCode` (with a reason): `NotFound`, `CaseMismatch`, `Ambiguous` (all candidate IDs listed), or `InvalidCode`. |
| Order | Results keep the request order. A repeated code is looked up once. |

`Ambiguous` can only happen if the unique key is missing or was dropped. The mapper
reports it instead of picking one. The World Bank side
(`oda_worldbank.reference_mapper`) adds the lookup of metadata first. See
[world-bank-provider.md](world-bank-provider.md#mapping-codes-to-entity-ids) and
[ADR 0010](adr/0010-lookup-and-entity-id-mapping.md).

## Creating areas and indicators

Areas and indicators are created from what a provider describes, by one class:
`Drupal\oda_import\Sync\MetadataSynchronizer` (service `oda_import.metadata_synchronizer`).
A test fails if any other file in `oda_import` saves an entity. Nothing in
`oda_core` or `oda_worldbank` creates one.

| Rule | Detail |
|------|--------|
| What is set on a new Area | `code` (as the provider gives it, in capitals), `name`, and `type`, **explicitly**. An area with no known type is refused. The entity's default (`country`) is never relied on. |
| What is set on a new Indicator | `provider` (the plugin id), `code` (exactly as given), `name`, and `description` and `source` when the provider has them. |
| Create only | An entity that is already stored is **reused as it is**. No field is updated, so edits made on the site survive. A different name, type, description or source is reported as a warning. |
| Exact codes | Looked up with the mapper (above). A case variant is `CaseMismatch`, several entities is `Ambiguous`. Neither is used, and nothing is created beside them. |
| Valid first | A new entity must pass its own validation (length limits, the unique code) before it is saved. |
| All or nothing | Everything created in one run is saved in one transaction. If saving fails, the transaction is rolled back and nothing from that run remains. |
| Repeatable | A second run finds what the first created, and creates nothing. |
| Dry run | `dryRun: TRUE` reports what would be created (`WouldCreate`) and stores nothing. |

Observations are not created here. An observation needs the IDs of the entities that
this step makes sure exist, so the import plan comes first. See
[ADR 0011](adr/0011-metadata-synchronization-and-import-planning.md).

## Import runs (not part of the data model)

`oda_import` keeps a record of each import: an `oda_import_run` entity, and a table
`oda_import_run_request` with one row for each request that has ended. They describe
the *work*, not the *data*: nothing here points at an area, an indicator or an
observation, and the three entities above were not changed for them. A run is a few
hundred bytes, whatever the size of the import. See
[ADR 0013](adr/0013-import-runs-and-request-records.md) for the fields, the keys and
why a request can only be recorded once.

## Writing observations in bulk

Never save an import one entity at a time. Use:

```php
$storage = \Drupal::entityTypeManager()->getStorage('oda_observation');
$storage->upsertMultiple([
  ['indicator' => 1, 'area' => 3, 'period' => '2022', 'value' => 215313498.0],
  ['indicator' => 1, 'area' => 3, 'period' => '2023', 'value' => NULL, 'obs_status' => 'E'],
]);
```

* "Upsert" means: insert the row if the indicator, area and period are new,
  otherwise update that existing row. Running the same import twice changes
  nothing and creates no duplicates.
* Rows are validated first and written in chunks of 1,000 inside **one database
  transaction**. If any row is invalid, or any query fails, nothing is stored.
* If one call contains the same combination twice, the later row wins.
* The method returns the number of rows processed.
* It clears the `oda_observation_list` cache tag, so cached Views and charts
  refresh.

Restrictions you must know about:

* The caller supplies **IDs** of areas and indicators that already exist. The
  method does not check them (that would cost one query per row). Since there are
  no database foreign keys either, a stale ID would make an observation that points
  at nothing. The importer therefore looks every code of a batch up again, in bulk,
  immediately before it writes: see
  [ADR 0012](adr/0012-queue-worker-and-observation-import.md).
* Entity save hooks do not run for bulk writes.

In practice nothing calls this method by hand. Observations are written by
`Drupal\oda_import\Run\ObservationImporter`, from a queue, and a test fails if
any other file of that module writes them.

## Module dependency

`oda_core` declares one dependency, the core **Options** module, because the area
`type` is a list field and list fields come from it. This was found by a test: the
module worked on the dev site only because the Standard profile happens to enable
Options, and it would have failed on a site without it.

## Permissions

| Permission | Meaning |
|------------|---------|
| `administer oda data` | Create, edit and delete all three entity types. Marked as restricted: a risky permission to hand out. |
| `view oda data` | View the data. Granted to anonymous and authenticated users by this project's config. |

## Views

Each entity has `EntityViewsData`, so every field is available to Views as a
field, filter, sort and argument, with automatic relationships from observation
to area and to indicator. One addition: for observations, the `indicator` and
`area` columns use the `entity_reference` filter, so exposed filters show a
select list of names instead of asking for an ID.

## Known limitations

* **No database foreign keys.** Drupal does not create them for entity
  references. Deleting an area or an indicator leaves its observations behind.
  Nothing deletes them yet, and there is no admin UI that deletes an area.
  Decide how to handle it (cascade delete, or block deletion) when an admin UI is
  built.
* **Reference select lists stop at 100 entries** (a Views limit). See
  `docs/poc/views-charts-poc.md`.
* **No "region" or "income group" on areas, no "unit" on indicators.** They were
  not in the requirements. Add them when a feature needs them, with an update
  hook.
* **No field for the provider's 2-letter area code** (`XD` for `HIC`). The import
  plan carries it. A field needs an update hook and the owner's approval.
* **Stored metadata is never refreshed.** A name changed at the source is not
  applied. It is a warning on the next plan.

## Changing the model later

Add a base field in the entity class, then write an update hook in
`oda_core.install` that calls
`\Drupal::entityDefinitionUpdateManager()->installFieldStorageDefinition()`.
Never edit an installed table by hand. Tests that read the schema will tell you
if an index goes missing.
