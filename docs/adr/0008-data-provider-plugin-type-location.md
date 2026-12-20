# 0008. Where the DataProvider plugin type lives

* Status: **Superseded by [0009](0009-data-provider-contract-in-oda-core.md).** It was accepted for M2, and the move it recommended has been made.
* Date: 2026-12-18

## Context

M2 needs a reusable plugin type, `DataProvider`, so that the importer can ask any
source for data without knowing the source. The task for M2 said to put it in
`oda_worldbank`.

That conflicts with the architecture in `docs/architecture.md`, where `oda_core`
is the shared base and the other modules depend only on it:

```
oda_import ───► oda_core ◄─── oda_worldbank
```

If the plugin type lives in `oda_worldbank`:

* `oda_import` would have to depend on `oda_worldbank` to use the type, although it
  is meant to work with any provider.
* A second provider (weather, education) would also have to depend on the World
  Bank module just to implement the contract.
* The dependency arrows would point sideways between modules that are meant to be
  independent.

What the plugin type is made of matters too. Part of it is generic (the contract,
the manager, the request and result objects, the exceptions). Part is specific to
the World Bank (the URL builder, client, validator, normalizer, the plugin
itself). Only the second part belongs in `oda_worldbank`.

The plugin *discovery* does not care where the contract lives. A provider is found
by scanning `src/Plugin/DataProvider/` of every enabled module, so a provider in
another module works wherever the contract is. A test proves it: the
`oda_worldbank_test` module supplies a `fake_weather` provider that knows nothing
about the World Bank.

## Decision

Follow the instruction for M2, and **keep the generic part physically separate** so
it can move without rewriting anything:

| Generic (moves later) | World Bank specific (stays) |
|-----------------------|-----------------------------|
| `src/Attribute/DataProvider.php` | `src/WorldBank/*` (UrlBuilder, Client, Validator, Normalizer) |
| `src/DataProviderInterface.php` | `src/Plugin/DataProvider/WorldBankProvider.php` |
| `src/DataProviderManager.php` | `src/Command/PreviewCommand.php` (see below) |
| `src/Model/*`, `src/Exception/*` | |

The World Bank classes only use the generic ones through their public names. The
generic classes know nothing about the World Bank, and a test (the fake provider)
keeps it that way.

**Recommendation: move the generic part to `oda_core` before M3.** `oda_core`
already is the module every other module depends on, and the types describe the
platform's data model (`DataKind` mirrors the three entities, and the normalized
rows use the entity field names). If `oda_core` should stay free of anything but
entities, a small module such as `oda_provider` is the alternative. Either choice
is acceptable. Leaving it in `oda_worldbank` is the one choice to avoid once there
is a second consumer.

How the move would work, so that the cost is known:

1. Create the new home and move the generic files.
2. Change the namespace `Drupal\oda_worldbank\...` to the new one in the moved
   files and in the `use` lines of the World Bank classes (a search and replace).
3. The service ID `plugin.manager.oda_data_provider`, the alter hook
   `oda_data_provider_info_alter`, the cache tag and the plugin directory
   `Plugin/DataProvider` **do not change**, so existing providers are still found.
4. Run the same tests. They do not depend on where the generic classes live.

The preview command is World Bank specific today (its name, its `--source`
option and its use of the `worldbank` plugin ID). When a second provider exists it
should become provider-neutral (a `--provider` option) and move with the generic
part.

## Consequences

* M2 follows the instruction, and nothing is built twice.
* Until the move, **`oda_import` must not be written against `oda_worldbank`**.
  The move is a small task that should be the first step of M3.
* The cost of the move is a rename, not a redesign, because of the separation
  above.
* If the owner prefers to keep the type in `oda_worldbank` permanently, nothing
  breaks. The cost is the extra dependency described in the context.
