# The DataProvider contract

How a source of open data plugs into the platform. The contract lives in
**`oda_core`**, so the importer and any number of provider modules use it without
depending on each other ([ADR 0009](adr/0009-data-provider-contract-in-oda-core.md)).
The World Bank is the first provider: [world-bank-provider.md](world-bank-provider.md).

**Reading guide.** Everything here is built and tested. Nothing in the contract
stores data. Writing to the database is the job of the importer (M3).

## The idea in one paragraph

A **provider** is a small plugin that knows one outside source. You give it a
**request** ("population of Brazil and India, 2020 to 2022"). It fetches the
answer, checks that the answer is sane, and hands back a **normalized result**:
plain rows that look like our own entities, plus *where the data came from*.
Whoever calls a provider never needs to know the source's addresses or JSON.

```
  oda_import (M3) ─────┐
  console commands ────┼──► DataProviderManager (oda_core) ──► provider plugin
  tests ───────────────┘            finds by id                 (any module)
                                                                    │
                          DataRequest ──► fetch() ──► RawResponse ──► normalize() ──► NormalizedResult
```

## Who owns what

| Module | Owns |
|--------|------|
| `oda_core` | The attribute, the interface, the manager, the request and result objects, the exceptions. Knows **no** provider. |
| `oda_worldbank` | The World Bank provider and everything specific to that API. Depends on `oda_core`. |
| `oda_import` (M3) | Synchronizing metadata and planning imports (built), later scheduling and writing observations. Depends on `oda_core`. Asks the manager for a provider by id. |
| any other `oda_*` | A new provider plugin. Depends on `oda_core`. |

```
oda_import ───► oda_core ◄─── oda_worldbank
                   ▲
                   └───────── oda_weather (a future provider)
```

## The parts

| Part | Class | What it is |
|------|-------|------------|
| Attribute | `Drupal\oda_core\Attribute\DataProvider` | `#[DataProvider(id, label, description)]` marks a class as a provider. |
| Contract | `Drupal\oda_core\DataProviderInterface` | What every provider can do. |
| Manager | `Drupal\oda_core\DataProviderManager` | Finds providers in every enabled module. Service `plugin.manager.oda_data_provider`, also available for autowiring by its class name. |
| Requests and results | `Drupal\oda_core\Model\*` | `DataKind`, `DataRequest`, `RawResponse`, `NormalizedResult`, `Provenance`, `Pagination`, `ValidationResult`, `ValidationIssue`, `IssueSeverity`. Plain, read-only objects. |
| Failures | `Drupal\oda_core\Exception\*` | `DataProviderException` and its three children. |

Discovery uses PHP attributes (Drupal 12 style). The manager looks in
`src/Plugin/DataProvider/` of every enabled module. Definitions are cached under
the tag `oda_data_provider_plugins`, and other modules can change them through
`hook_oda_data_provider_info_alter()`.

## The contract

```php
interface DataProviderInterface extends PluginInspectionInterface {
  public function getAttribution(): string;               // the credit line to show
  public function getSupportedKinds(): array;             // which DataKind values
  public function validateRequest(DataRequest $request): void;   // throws, lists all problems
  public function getRequestUrl(DataRequest $request): string;   // nothing is sent
  public function fetch(DataRequest $request): RawResponse;      // the ONLY network method
  public function parseResponse(DataKind $kind, string $body, string $origin): RawResponse; // offline twin of fetch()
  public function normalize(RawResponse $response): NormalizedResult;
}
```

Why it has this shape:

* **Nothing is specific to one source.** A request is a kind, area codes,
  indicator codes, a period range, a page and a size. Source-only knobs go into an
  `options` array. A provider refuses names it does not know.
* **Three kinds of request** (`DataKind`): `observations`, `areas`, `indicators`.
  They mirror the three `oda_core` entities. The World Bank needs all three,
  because an observation response does not say whether an area is a country or a
  region. Only the areas list does.
* **`fetch()` is the only method that uses the network.** Everything else can run
  offline, which is what makes the tests possible.
* **`parseResponse()`** runs the same checks on saved text. Tests and previews use
  it to replay stored responses.
* **Failures are exceptions** that extend `DataProviderException`. Each can say
  whether trying again could help (`isRetryable()`), so the importer does not need
  to know a source's details.

### The normalized result

`normalize()` returns a `NormalizedResult`: `kind`, `provenance` (provider,
attribution text, licence note, source ID, the source's own "last updated" date,
address, fetch time), `pagination`, and one of `areas`, `indicators` or
`observations`, plus `warnings`. Rows use the **field names of the `oda_core`
entities**. The details and rules are in
[world-bank-provider.md](world-bank-provider.md#the-normalized-data-contract).
Rows hold codes, not entity IDs. Mapping codes to IDs is the importer's job.

## The optional metadata capability

Some sources cannot be understood without their own lists of areas and indicators.
The World Bank, for one, sends five income groups with no 3-letter code, and only its
areas list says that `XD` means `HIC`. `normalize(RawResponse)` has no place for such
a list, and it was **not changed** ([ADR 0011](adr/0011-metadata-synchronization-and-import-planning.md)).
A provider that needs one implements a second interface, which extends the contract:

```php
interface MetadataAwareProviderInterface extends DataProviderInterface {
  public function describeMetadata(DataRequest $scope): MetadataDescription;      // may use the network, stores nothing
  public function normalizeWithMetadata(RawResponse $response, MetadataDescription $metadata): NormalizedResult;  // no network
}
```

A provider without it works as before. The importer asks with `instanceof` and
reports a provider that does not have the capability.

| Object (`Drupal\oda_core\Metadata`) | What it holds |
|-------------------------------------|---------------|
| `MetadataDescription` | The provider id, a list of areas, a list of indicators and a list of problems. Plain data, no service, so a plan can carry it. |
| `AreaDescriptor` | The code the platform stores, the name, the type (`country`, `aggregate` or `NULL` when the source does not say), aliases (other codes the source's data uses), and the name the request used. |
| `IndicatorDescriptor` | The code, the name, the description and the source text, the last two `NULL` when the source has none. |
| `MetadataProblem` | A requested code that has no description, with the reason and a message. Only for areas and indicators. |
| `MetadataFailure` | The reasons: `Unknown`, `Invalid`, `Conflict`. |

Rules for a provider that implements it:

* **Describe or report, never drop.** Every area and indicator in the scope comes
  back as a descriptor or as a problem with its reason.
* **Nothing is guessed.** What the source does not say stays `NULL`. An area whose type
  the source does not give is not made a country.
* **The code is the one the platform stores**, once, even when the source's data uses
  another code for it. The other code is an alias.
* **A request for every area** is described with every area the source has.
* **`describeMetadata()` stores nothing** and fails as `fetch()` does
  (`InvalidRequestException`, `TransportException`, `InvalidResponseException`).
* **`normalizeWithMetadata()` uses no network.** For a response that needs no metadata
  its result equals `normalize()`.

The World Bank implementation is `Metadata\MetadataAdapter` in `oda_worldbank`; the
plugin hands both calls to it.

## Adding another provider

1. Create a module, for example `oda_weather`, that depends on `oda_core`.
2. Add a class in `src/Plugin/DataProvider/` with the `#[DataProvider]` attribute,
   implementing `DataProviderInterface` and `ContainerFactoryPluginInterface`.
3. Enable the module.

```php
#[DataProvider(
  id: 'weather',
  label: new TranslatableMarkup('Weather service'),
  description: new TranslatableMarkup('Daily temperatures.'),
)]
class WeatherProvider extends PluginBase implements DataProviderInterface, ContainerFactoryPluginInterface {
  // Keep injected services in "protected" properties. DependencySerializationTrait
  // cannot restore "private" ones when a plugin is serialized.
}
```

Nothing in `oda_core` changes. Plugins are created by id:

```php
$provider = $this->providerManager->createInstance('weather');
```

A complete small example is in
`oda_core/tests/modules/oda_core_test/src/Plugin/DataProvider/FakeWeatherProvider.php`.

## How it is tested

| Test | What it proves |
|------|----------------|
| `oda_core` Kernel `DataProviderManagerTest` | With **only `oda_core`** and a test module enabled (no World Bank, no importer), the manager finds a provider from another module, it follows the contract, it can refuse a request, definitions can be altered, an unknown id is an error. |
| `oda_core` Unit `ProviderModelTest` | The request, result and exception objects. |
| `oda_core` Unit `ProviderIndependenceTest` | The shared files (the metadata classes included) never name a provider or the importer, and `oda_core` depends on no provider module. |
| `oda_core` Unit `MetadataContractTest` | The generic contract still has its seven methods and the same `normalize()` signature. The capability adds only the two metadata methods. The value objects are plain, read-only data. |
| `oda_worldbank` Kernel `DataProviderManagerTest` | The World Bank provider is found by the `oda_core` manager and survives serialization. |
| `oda_worldbank` Kernel `ProviderCoexistenceTest` | Two providers from two modules are found side by side. |
| `oda_worldbank` Unit `ScopeGuardTest` | The generic parts did not come back into `oda_worldbank`. |

## Known limits

* The preview command (`oda:worldbank:preview`) is World Bank specific. A neutral
  `--provider` option is worth adding when a second real provider exists.
* The contract has no retry or caching rules on purpose. The importer decides, and
  reads `isRetryable()` on the exception.
* Namespaces changed in M3 task 1: `Drupal\oda_worldbank\{Attribute,Model,Exception}`
  and the interface and manager are now `Drupal\oda_core\...`. No compatibility
  aliases were kept, because nothing outside this repository used them yet.
