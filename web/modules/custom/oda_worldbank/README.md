# ODA World Bank

Everything that is specific to the [World Bank Indicators API
(v2)](https://datahelpdesk.worldbank.org/knowledgebase/topics/125589-developer-information)
lives in this module, and nowhere else. It supplies one `DataProvider` plugin,
`worldbank`. The plugin type itself (the contract every provider implements) lives
in `oda_core`: see [`docs/data-provider-contract.md`](../../../../docs/data-provider-contract.md).

**Status: built (milestone M2), with metadata lookup and ID mapping added (M3
task 2) and a metadata adapter (M3 task 3).** The module builds addresses, fetches,
checks and normalizes World Bank data, looks up areas and indicators, says which
stored entity a code means, describes its areas and indicators to the importer, and
can preview data from the console. It **stores nothing**: no queue, no cron, no
entity is created or updated. Creating the missing areas and indicators, and
planning imports, is done by `oda_import`.

Full design: [`docs/world-bank-provider.md`](../../../../docs/world-bank-provider.md).

## What it does

```
DataRequest ─► UrlBuilder ─► Client ─► Validator ─► Normalizer ─► NormalizedResult
```

`oda_core` never sees a World Bank address or a World Bank JSON envelope. The
result uses the field names of the `oda_core` entities:

```php
['indicator' => 'SP.POP.TOTL', 'area' => 'BRA', 'period' => '2023',
 'value' => 211140729, 'obs_status' => '', 'fetched' => 1797581439]
```

## Services

| Service | Class | Responsibility |
|---------|-------|----------------|
| `oda_worldbank.url_builder` | `WorldBank\UrlBuilder` | Builds an address from validated parts only. Never from free text. |
| `oda_worldbank.client` | `WorldBank\Client` | One GET with Drupal's `http_client`. Timeouts, HTTP errors, no retries. |
| `oda_worldbank.validator` | `WorldBank\Validator` | Checks a decoded response and lists every problem, with exact counts. |
| `oda_worldbank.normalizer` | `WorldBank\Normalizer` | Converts a validated response into the platform's shape. |
| `oda_worldbank.metadata_lookup` | `Lookup\MetadataLookup` | Reads the whole areas list, or indicators by code, page by page. Checks the pages agree and the list is complete. No retries. |
| `oda_worldbank.reference_mapper` | `Lookup\ReferenceMapper` | Turns an `AreaDirectory` and a lookup result into `MappingEntry` lists, with `oda_core.entity_id_mapper`. Reads only. |
| `oda_worldbank.metadata_adapter` | `Metadata\MetadataAdapter` | Describes the areas and indicators of a scope in the platform's terms (from `MetadataLookup` and `AreaDirectory`), and normalizes observations with that description (through `Normalizer`). Stores nothing. |
| `logger.channel.oda_worldbank` | | Log channel used by the client. |

The plugin `worldbank` (`Plugin\DataProvider\WorldBankProvider`) joins the World Bank
services behind `Drupal\oda_core\DataProviderInterface`, and implements the optional
`Drupal\oda_core\Metadata\MetadataAwareProviderInterface` by handing both of its
methods to the adapter. It is found by `oda_core`'s plugin manager
(`plugin.manager.oda_data_provider`).

## Lookup and mapping (M3 task 2)

```php
$directory = $lookup->areas();                       // all areas, read page by page
$indicators = $lookup->indicators(['SP.POP.TOTL']);  // one request per code
$entries = $mapper->mapAreas($directory, [AreaReference::fromCode('BRA')]);
```

Each `MappingEntry` has a status: `Mapped` (with the entity ID), `Unresolved`,
`MissingEntity`, `Ambiguous` or `Rejected`, and a message. Nothing is created, and
nothing is mapped by guessing.

* **Income groups.** The areas list holds them as aggregates (`HIC`, `LIC`, `LMC`,
  `UMC`, `INX`). The data response names them `XD`, `XM`, `XN`, `XT`, `XY`, with an
  empty 3-letter code. `AreaDirectory::resolve()` connects them by the list's own
  `iso2Code`. No pair is in the code. The Area entity holds them as they are.
* **`Normalizer::normalize($response, $directory)`** keeps those observations
  (area `XD` becomes `HIC`). Through the plugin's plain `normalize()`, which takes no
  directory and was not changed, they are still left out and counted. Through
  `normalizeWithMetadata()` (below) they are kept.
* **Storage is not touched here.** `Lookup\ReferenceMapper` only calls
  `oda_core.entity_id_mapper`, which lives in `oda_core` because it reads storage.
  `ScopeGuardTest` still passes.

See [`docs/world-bank-provider.md`](../../../../docs/world-bank-provider.md) and
[ADR 0010](../../../../docs/adr/0010-lookup-and-entity-id-mapping.md).

## Describing metadata for the importer (M3 task 3)

```php
$description = $provider->describeMetadata($scope);                    // may use the network
$result = $provider->normalizeWithMetadata($response, $description);   // no network
```

`MetadataAdapter` answers both. `describeMetadata()` reads the whole areas list and
one lookup for each indicator, and returns a `MetadataDescription`: plain data with an
`AreaDescriptor` for each area (`code` as stored, `name`, `type` or `NULL`, the
2-letter code as an alias), an `IndicatorDescriptor` for each indicator, and a
`MetadataProblem` for each code it could not describe, with a reason (`Unknown`,
`Invalid` or `Conflict`). Nothing is dropped without a trace, and nothing is guessed:
an area the list gives no region has no type.

* **Income groups** (`XD`, `XM`, `XN`, `XT`, `XY`) are described from the areas list,
  as the aggregates `HIC`, `LIC`, `LMC`, `UMC` and `INX`. No income-group code or name
  is in `src`. A test scans for them.
* **`normalizeWithMetadata()`** rebuilds the directory from the description, fetches
  nothing, and keeps their observations.
* More than 60 distinct indicators are refused before anything is fetched.
* A description made by another provider is refused.

The adapter does not touch storage. Creating the entities is `oda_import`'s job
([ADR 0011](../../../../docs/adr/0011-metadata-synchronization-and-import-planning.md)),
and so is fetching the observations and writing them
([ADR 0012](../../../../docs/adr/0012-queue-worker-and-observation-import.md)). This
module is asked for data through `fetch()` and asked to place it through
`normalizeWithMetadata()`, and knows nothing of the queue that does the asking.

## The plugin contract (owned by `oda_core`)

A provider implements `Drupal\oda_core\DataProviderInterface`. The contract, the
request and result objects and the exceptions are in `oda_core`
([ADR 0009](../../../../docs/adr/0009-data-provider-contract-in-oda-core.md)).
This module only implements it:

| Method | Purpose |
|--------|---------|
| `getAttribution()` | The credit line to show with the data. |
| `getSupportedKinds()` | `observations`, `areas` and/or `indicators`. |
| `validateRequest($request)` | Throws `InvalidRequestException` listing every problem. |
| `getRequestUrl($request)` | The address that would be requested. Nothing is sent. |
| `fetch($request)` | The only method that uses the network. Returns a checked `RawResponse`. |
| `parseResponse($kind, $body, $origin)` | The same checks on saved text. Used for replays and tests. |
| `normalize($response)` | Returns a `NormalizedResult`. Unchanged. |

And, from the optional `MetadataAwareProviderInterface`:

| Method | Purpose |
|--------|---------|
| `describeMetadata($scope)` | Says what the scope's areas and indicators are. May use the network. Stores nothing. |
| `normalizeWithMetadata($response, $description)` | `normalize()` with the description at hand. Uses no network. |

To add another provider, put a class with the `#[DataProvider(id: ..., label: ...)]`
attribute in `src/Plugin/DataProvider/` of any module that depends on `oda_core`.
No change is needed here or in `oda_core`.
`oda_core/tests/modules/oda_core_test` is a working example.

## Supported request parts

| Part | Rule |
|------|------|
| Areas | 2 or 3 capital letters or digits, such as `BRA`, `1W`. `all` only alone, for observations. |
| Indicators | Pattern `^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`, up to 60. More than one needs `source`. |
| Date | A year, quarter (`2022Q3`) or month (`2022M01`), or a range of two of the same kind. |
| `source` | Whole number 1 to 9999. |
| Page and size | Page 1 to 1,000,000. Size 1 to 10,000 (our own limit). |
| Format | Always `format=json`. |
| Anything else | Refused. |

## Rules this module follows

* **No user input in addresses.** Every part is checked against a pattern first.
  Nothing is concatenated unchecked. The client refuses any address outside
  `https://api.worldbank.org/v2/`.
* **Public pages never call this module.** Only the importer (M3) and the preview
  command do.
* **No retries here.** The client sends one request. The importer decides about
  retries and reads `isRetryable()` on the exception: a 429 or any 5xx, a timeout
  and a transfer that broke are reported as worth another try, and it waits minutes
  rather than seconds before making one.
* **A 200 response can be an error.** The API reports problems in the body. They
  are found and raised, never turned into "no data".
* **A valid empty result is not an error.**
* **`null` is never turned into `0`.** Values are passed on exactly as sent.
* **Nothing is invented.** Missing metadata stays missing, and an area without a
  region has no type.
* **No secrets.** The API needs no key. The `User-Agent` is generic.
* **No storage.** A test fails if this module starts using entity storage, the
  database, queues, cron, `upsertMultiple()` or `\Drupal::`.

## Preview command

```bash
ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA,IND --date=2020:2022
```

| Option | Meaning |
|--------|---------|
| `--kind` | `observations` (default), `areas`, `indicators` |
| `--indicators`, `--areas` | Comma lists of codes |
| `--date` | `2022`, `2018:2022`, `2022Q1:2022Q4`, `2022M01` |
| `--source`, `--page`, `--per-page` | Source ID, page (default 1), size (default 10) |
| `--live` | Send the request for real |
| `--file` | Preview a saved response. Relative paths start in `web/`. |

With neither `--live` nor `--file` it only prints the address and says that nothing
was sent. It prints the check result, paging, credit, licence and a table of the
first rows, and it **never writes to the database**. Exit codes: `0` success, `1`
failure, `2` invalid input.

Examples with saved files (no network):

```bash
ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA \
  --file=modules/custom/oda_worldbank/tests/fixtures/observations-single-country.json
ddev dr oda:worldbank:preview --kind=areas \
  --file=modules/custom/oda_worldbank/tests/fixtures/areas-sample.json
```

## What we verified about the API (2026-12-18)

* A failure can come back as **HTTP 200** with a body like
  `[{"message":[{"id":"120","key":"Invalid value","value":"..."}]}]`. The client
  inspects the body, not only the status.
* Real **HTTP 502** responses with an HTML body occur (Cloudflare). They are
  transient, so they are reported as retryable. On 2026-12-18 the **data**
  addresses hung and then served a 502 WAF page for about six minutes while the
  **metadata** addresses answered normally, then recovered by themselves. The two
  paths can fail apart from each other.
* **Either code of an area may be used in a request, and the answer always uses
  the 2-letter one.** `/country/HIC/...` and `/country/XD/...` gave byte-identical
  answers, both naming the area `XD`. `/country/XD;HIC` returns one record, not
  two. One unknown code (`BRA;ZZZ`) fails the whole request.
* An uncached request can take **17 to 67 seconds**, and on one occasion a request
  got no bytes in 240 seconds. A repeat is fast. Timeouts: 10 s to connect, 90 s
  in total.
* `per_page` is text in some places and a number in others. Both are accepted.
* Multi-indicator requests need `source` (2 is World Development Indicators).
* An empty result is `[{"page":0,"pages":0,"per_page":0,"total":0,"sourceid":null,"lastupdated":null},null]`.
* In observation responses, **income groups** (`XD`, `XM`, `XN`, `XT`, `XY`) have an
  empty 3-letter code. The plain `normalize()` leaves them out, and a warning counts
  them. `normalizeWithMetadata()` keeps them.
* Default licence is CC BY 4.0. Attribution is required and is carried in every
  result.

Not verified against real data: the `F` (forecast) status, and nulls for a normal
country. Their fixtures are hand-built.

## Tests

No test uses the internet. Responses come from `tests/fixtures/` through a mocked
HTTP client. See `tests/fixtures/README.md` for which fixtures are real and which
are hand-built.

```bash
ddev phpunit web/modules/custom/oda_worldbank
ddev phpstan
ddev phpcs
```

* **Unit:** URL builder, validator, normalizer, client, the metadata adapter
  (including the five income groups), and a scope guard that fails if storage,
  queue or cron code appears, or if the generic provider parts come back into this
  module.
* **Kernel:** that the provider is found by `oda_core`'s manager and sits beside a
  provider from another module, the whole pipeline, the preview command through
  the real container, compatibility with `oda_core`, and that nothing is written.

The tests of the plugin type itself (the manager, the request and result objects,
the exceptions) are in `oda_core`.

## Known limitations

See the list in [`docs/world-bank-provider.md`](../../../../docs/world-bank-provider.md).
The main ones: income-group observations are left out by the plain `normalize()`
(it takes no directory, and was not changed) and kept by `normalizeWithMetadata()`,
`YTD`, `mrv` and other API parameters are not supported, and the body-size limit is
checked after the download.
