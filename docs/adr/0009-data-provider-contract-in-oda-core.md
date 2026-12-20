# 0009. The DataProvider contract lives in `oda_core`

* Status: Accepted. Supersedes [0008](0008-data-provider-plugin-type-location.md).
* Date: 2026-12-18

## Context

ADR 0008 recorded that the `DataProvider` plugin type was built inside
`oda_worldbank` because M2 asked for it, and that this breaks the module layout:
`oda_import` and every future provider would have to depend on the World Bank
module. It recommended moving the generic part to `oda_core` before M3, and the
project owner approved that move.

## Decision

Move the generic part to `oda_core`. Keep only World Bank specifics in
`oda_worldbank`.

| Now in `oda_core` | Stays in `oda_worldbank` |
|-------------------|--------------------------|
| `Attribute\DataProvider` | `WorldBank\{UrlBuilder, Client, Validator, Normalizer}` |
| `DataProviderInterface` | `Plugin\DataProvider\WorldBankProvider` |
| `DataProviderManager`, service `plugin.manager.oda_data_provider` | `Command\PreviewCommand` |
| `Model\*` (requests, results, validation results) | the World Bank fixtures and tests |
| `Exception\*` | |
| the test module `oda_core_test` with a `fake_weather` provider | |

The move was a rename, as ADR 0008 predicted. Three things did **not** change, so
providers keep being found: the service id `plugin.manager.oda_data_provider`, the
alter hook `oda_data_provider_info_alter`, and the plugin directory
`Plugin/DataProvider`.

Nothing was kept under the old names. The code was never released and nothing
outside the repository used it, so a compatibility layer would only add code to
maintain.

## Consequences

* `oda_import` depends on `oda_core` only. A second provider depends on `oda_core`
  only. The dependency picture in `docs/architecture.md` is true again.
* `oda_core` now holds provider code, and it must stay free of any one provider.
  A test (`ProviderIndependenceTest`) fails if the shared files name a provider or
  the importer, or if `oda_core` depends on a provider module.
* A second test (`ScopeGuardTest` in `oda_worldbank`) fails if the generic parts
  come back into the World Bank module.
* The plugin type is now tested with **only `oda_core` enabled**, which proves it
  needs no provider module.
* `oda_core` is larger. If it grows further, the provider contract can become its
  own module with another rename. That is not needed now.
* The contract is described in [data-provider-contract.md](../data-provider-contract.md).
