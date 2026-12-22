# World Bank provider design

How the platform asks the World Bank for data, checks the answer and turns it into
its own shape. This is milestone **M2**, with the metadata lookup and the code
mapping of **M3 task 2** (see
[Metadata lookup and ID mapping](#metadata-lookup-and-id-mapping-m3-task-2)) and the
metadata adapter of **M3 task 3** (see
[Describing metadata for the importer](#describing-metadata-for-the-importer-m3-task-3))
added at the end. Nothing here stores anything: the importer (`oda_import`) takes what
the provider describes and creates the missing areas and indicators, and later it
will write observations.

**Reading guide.** *Verified* means it was checked against the live API or its
documentation. *Hand-built* means we wrote it from the documentation, and it has
not been seen coming from the API. Both are marked where it matters.

Related: [architecture.md](architecture.md), [data-model.md](data-model.md),
[data-provider-contract.md](data-provider-contract.md) (the generic part),
[ADR 0009](adr/0009-data-provider-contract-in-oda-core.md), the module's
[README](../web/modules/custom/oda_worldbank/README.md).

## The idea in one paragraph

A **provider** is a small plugin that knows one outside source. You give it a
**request** ("population of Brazil and India, 2020 to 2022"). It builds the
address, fetches the answer, checks that the answer is sane, and hands back a
**normalized result**: plain rows that look like our own entities, plus *where the
data came from*. It never touches the database. The importer is a separate step.

```
 DataRequest ──► UrlBuilder ──► Client ──► Validator ──► Normalizer ──► NormalizedResult
 (what we want)  (the address)  (HTTP)     (is it sane?)  (our shape)    (rows + provenance)
                                  │            ▲
                                  └── raw JSON ┘   one pass: Client calls the Validator
```

## Plugin architecture

The plugin type itself (the `#[DataProvider]` attribute, `DataProviderInterface`,
the manager, the request and result objects and the exceptions) is **generic and
lives in `oda_core`**. It is described in
[data-provider-contract.md](data-provider-contract.md), together with how to add
another provider. This document covers what is specific to the World Bank.

What `oda_worldbank` adds to it:

| Part | Class | What it is |
|------|-------|------------|
| Provider | `Plugin\DataProvider\WorldBankProvider` | The plugin with id `worldbank`. A thin shell around the World Bank services, implementing `Drupal\oda_core\DataProviderInterface` and the optional `MetadataAwareProviderInterface`. |
| Services | `WorldBank\UrlBuilder`, `Client`, `Validator`, `Normalizer` | Everything that knows the World Bank API. See below. |
| Metadata | `Lookup\*`, `Metadata\MetadataAdapter` | Reading the areas and indicators lists, and describing them to the importer. See below. |
| Command | `Command\PreviewCommand` | A console preview that works only with this provider for now. |

`oda_worldbank` depends on `oda_core` and on nothing else. A second provider would
do the same (see [ADR 0009](adr/0009-data-provider-contract-in-oda-core.md)).

## Service responsibilities

| Service | Class | Does | Does not |
|---------|-------|------|----------|
| `oda_worldbank.url_builder` | `WorldBank\UrlBuilder` | Turns a `DataRequest` into an address. Validates every part first. | Send anything. |
| `oda_worldbank.client` | `WorldBank\Client` | Sends one GET with Drupal's `http_client`. Explains failures. Calls the validator. | Retry. Build addresses. Know the JSON layout. |
| `oda_worldbank.validator` | `WorldBank\Validator` | Checks a decoded response against the documented structure and reports every problem. | Change anything. Throw for a problem (it returns a result). |
| `oda_worldbank.normalizer` | `WorldBank\Normalizer` | Converts a *validated* response into the platform's shape. | Check anything on its own initiative. Store anything. |
| `oda_worldbank.metadata_adapter` | `Metadata\MetadataAdapter` | Describes a scope's areas and indicators in the platform's terms, from the lookup, and normalizes with that description. | Store anything. Use the entity mapper. Fetch observations. |
| `logger.channel.oda_worldbank` | | A log channel for the client. | |

Validation and normalization are separate on purpose. The validator is allowed to
be suspicious, and the normalizer is allowed to trust it. If the normalizer meets
a value the validator should have refused, it stops with a `LogicException`
instead of "fixing" the value.

No class in `src/` uses `\Drupal::` or looks up a service by name. Everything is
passed in through constructors. A test (`ScopeGuardTest`) fails if the module
starts using entity storage, the database, queues, cron, `upsertMultiple()` or the
static container.

## Supported API parameters

Base address: `https://api.worldbank.org/v2`. The client refuses any other
address.

| Part of the request | Rule | Why |
|---------------------|------|-----|
| Area codes | 2 or 3 capital letters or digits (`BRA`, `1W`, `XD`). Several are joined with `;`. `all` is allowed **only alone**, and only for observations. No duplicates. | Matches the codes the API uses. A code from a person can never add a path or a query. |
| Indicator codes | Start with a letter or digit, then letters, digits, `.`, `_`, `-`; at most 128 characters. Up to 60 per request, no duplicates. | Real codes include `SP.POP.TOTL` and `1.0.HCount.1.90usd`. The 60 limit is documented. |
| Several indicators | Needs the `source` option. | Documented: a multi-indicator request must name a source. |
| Indicators request | Exactly one indicator code. | The metadata request describes one indicator, which keeps the result simple. More can be allowed later. |
| Date | One period (`2022`) or a range (`2018:2022`). A period is a year, a quarter (`2022Q3`) or a month (`2022M01`). Both ends use the same kind, in order. | Documented forms. Anything else is refused. |
| `source` option | A whole number from 1 to 9999. Not allowed for areas. | Documented parameter. |
| Page | 1 to 1,000,000. Always sent, so the address is the same each time. | |
| Page size | 1 to 10,000. | **Our own limit.** The API served 20,000 in a test, but a page that large is 1.3 MB and could hit the body limit. |
| Format | Always `format=json`. | The API defaults to XML. |
| Length | At most 1,500 characters between slashes and 4,000 in the address. | Documented limits. |
| Any other option | **Refused**, not ignored. | A misspelt option must not silently do nothing. |

The query always has the same order (`format`, `date`, `source`, `page`,
`per_page`), so one request always gives one address.

Examples (verified live on 2026-12-18):

```
/country/BRA;IND/indicator/SP.POP.TOTL?format=json&date=2020:2022&page=1&per_page=10
/country/BRA/indicator/SP.POP.TOTL?format=json&date=2023&page=1&per_page=1
/country?format=json&page=1&per_page=10                         (areas)
/indicator/SP.POP.TOTL?format=json&page=1&per_page=10           (one indicator)
```

**Not supported**, on purpose (each is refused with a clear message, so it is
never silently dropped): `YTD`, `mrv`, `mrnev`, `gapfill`, `frequency`,
`footnote` and language prefixes. A date range that mixes kinds (`2012:2013Q1`)
or runs backwards is refused too. They can be added when something needs them.

## The normalized data contract

`provider->normalize()` returns a `NormalizedResult`:

| Field | Type | Meaning |
|-------|------|---------|
| `kind` | `DataKind` | What this result holds. |
| `provenance` | `Provenance` | Where the data came from: provider, attribution text (`The World Bank`), licence note, source ID, the source's own "last updated" date, the address, and when it was fetched. |
| `pagination` | `Pagination` | `page`, `pages`, `perPage`, `total` as integers (the API sends some as text). `hasNextPage()`. |
| `areas` | list | Filled for an areas request. |
| `indicators` | list | Filled for an indicators request. |
| `observations` | list | Filled for an observations request. |
| `warnings` | list of text | Things worth knowing that did not stop the result, with exact counts. |

Each row uses the **field names of the `oda_core` entities**, so the importer
only needs to swap codes for IDs:

```php
// observation  (oda_observation)
['indicator' => 'SP.POP.TOTL', 'area' => 'BRA', 'period' => '2023',
 'value' => 211140729, 'obs_status' => '', 'fetched' => 1797581439]

// area  (oda_area)
['code' => 'AFE', 'name' => 'Africa Eastern and Southern', 'type' => 'aggregate']

// indicator  (oda_indicator)
['provider' => 'worldbank', 'code' => 'SP.POP.TOTL', 'name' => 'Population, total',
 'description' => 'Total population is based on…', 'source' => 'World Development Indicators']
```

Rules the normalizer follows (each has a test):

| Rule | Detail |
|------|--------|
| `null` stays `null` | A missing value is never turned into `0`. |
| Numbers are not converted | An integer stays an integer, a decimal keeps the exact value the JSON gave. |
| Period is text | `'2023'`, `'2022Q3'`, `'2022M01'`. |
| Status | The API's `obs_status`, trimmed. Empty text when none. `F` marks a forecast (documented in the V2 features article). |
| Area type | `aggregate` when the region id is `NA`, `country` for any other region, and **`null` when there is no region**. The type is never guessed. |
| Names | Trimmed, because the API has trailing spaces. |
| Missing metadata | Stays missing (`null`). Nothing is invented. |
| Credit | Every result carries the attribution and licence note. |

What the result **does not** contain: entity IDs. `oda_core` rows need the ID of
the indicator and the area. Looking codes up and mapping them to IDs is described
in [Metadata lookup and ID mapping](#metadata-lookup-and-id-mapping-m3-task-2).
Creating the missing areas and indicators is a later M3 step.

### Which fields go where

| `oda_core` field | Comes from | Notes |
|------------------|------------|-------|
| Observation `indicator` | `indicator.id` | A code here. An entity ID after M3 maps it. |
| Observation `area` | `countryiso3code` | The 3-letter code. |
| Observation `period` | `date` | As text. |
| Observation `value` | `value` | `int`, `float` or `null`. |
| Observation `obs_status` | `obs_status` | |
| Observation `fetched` | the time the response arrived | Unix timestamp. |
| Area `code`, `name` | `id`, `name` of `/country` | |
| Area `type` | `region.id` | See above. |
| Indicator `code`, `name` | `id`, `name` of `/indicator/{code}` | |
| Indicator `source` | `source.value` | Kept for attribution. |
| Indicator `description` | `sourceNote` | |

A test (`OdaCoreCompatibilityTest`) holds the two modules together: the row keys
must equal the columns the bulk writer reads, the size limits in the validator must
equal the entity field lengths, the area types must be ones the entity accepts, and
normalized rows must pass the entity's own validation. If someone changes one side,
that test fails, not the importer.

## Error handling

Every failure has a type, a plain message, and a flag that says whether trying
again could help.

| What happened | Becomes | Retryable | Notes |
|---------------|---------|-----------|-------|
| The request is wrong (bad code, bad date, too long) | `InvalidRequestException` listing every problem | No | Nothing is sent. |
| Cannot connect, connection or total timeout | `TransportException` | **Yes** | Guzzle 8's `NetworkException` family. |
| Answer started and was cut short | `TransportException` | **Yes** | `ResponseTransferException`. |
| HTTP 429 or 5xx (for example Cloudflare's 502 page) | `TransportException` with the status | **Yes** | The HTML body is not shown. |
| Any other HTTP status (404, 400, 204…) | `TransportException` with the status | No | |
| Redirect away from HTTPS or more than 2 redirects | `TransportException` | No | |
| Body larger than 25 MiB | `TransportException` | No | Checked after download. |
| Empty body | `InvalidResponseException` | No | |
| Text that is not JSON | `InvalidResponseException`, with the first characters | No | |
| An error payload **with HTTP 200** (`[{"message":[{"id":"120",…}]}]`) | `InvalidResponseException` naming the API's error id and text | No | Never treated as "no data". |
| JSON that is not in the documented structure | `InvalidResponseException` listing the first problems and a count of the rest | No | |
| Valid response with no records (`total` 0) | **Not an error.** An empty result. | | Verified live: `[{"page":0,"pages":0,"per_page":0,"total":0,"sourceid":null,"lastupdated":null},null]`. |

There are **no automatic retries**. The client makes one request. Deciding
whether and when to retry (with delay and a limit) belongs to the import queue in
M3, which can read `isRetryable()`.

### What the validator checks

*Errors* make the response unusable. *Warnings* do not.

| Check | Level |
|-------|-------|
| Empty response, not a list, wrong top-level shape | Error |
| API error payload (list or object form) | Error |
| Header missing, or `page`, `pages`, `per_page`, `total` missing or not whole numbers (digit text is accepted) | Error |
| Page outside the announced pages | Error |
| Header announces records (`total` above 0) but the response holds none, or holds more than `total` | Error |
| Observation: no indicator code, no valid 3-letter area code (the key must exist and be text), period not a year, quarter or month, value not a number or `null`, status too long | Error |
| Area: missing or invalid code, missing name, name too long, malformed region | Error |
| Indicator: missing code or name, name too long, malformed source | Error |
| Area without a region, indicator without a source or description | Warning |
| Observation response without a `lastupdated` date (only when it holds data) | Warning |
| Observation without a 3-letter code (income groups) | Not a validator problem: the normalizer leaves it out and warns, with exact counts |

Only the first 50 problems are kept, but the **counts are exact**, and a message
says how many were not listed.

## Metadata lookup and ID mapping (M3 task 2)

Lookup and mapping **read and report only**. They fetch areas and indicators,
check them, and say which stored entity each code means. They do not import
observations, create or update an Area or Indicator, or retry.

```
 /country ─► MetadataLookup ─► AreaDirectory ─┐
                                               ├─► ReferenceMapper ─► MappingEntry list
 /indicator/{code} ─► MetadataLookup ─► IndicatorLookupResult ─┘            │
                                                                            ▼
                                         oda_core.entity_id_mapper (reads entity storage)
```

### The areas answer (verified live, 2026-12-18)

`/v2/country?format=json&per_page=400` answered in one page:
`[{"page":1,"pages":1,"per_page":"400","total":296}, [ ...296 records... ]]`.
217 of the records are countries and 79 are aggregates (region id `NA`).

| Field | Example | Notes |
|-------|---------|-------|
| `id` | `ABW`, `HIC` | The 3-letter code. This is the only code field of the list. All 296 are 3 characters, non-empty and unique. |
| `iso2Code` | `AW`, `XD` | All non-empty and unique in the live list. Kept as given. |
| `name` | `Aruba` | Four names have trailing spaces. Trimmed. |
| `region` | `{"id":"LCN","iso2code":"ZJ","value":"..."}` | Region id `NA` marks an aggregate. |
| `incomeLevel` | `{"id":"HIC","iso2code":"XD","value":"High income"}` | `{NA, NA, "Aggregates"}` for aggregates. |
| `adminregion`, `lendingType`, `capitalCity`, `longitude`, `latitude` | | Not kept: no `oda_core` field uses them. |

A page past the last returns `[{"page":2,"pages":1,...,"total":296},[]]`. The
lookup never asks for it.

### The indicator answer

`/v2/indicator/{code}?format=json` returns the same header, then records:

```json
{"id": "SP.POP.TOTL", "name": "Population, total", "unit": "",
 "source": {"id": "2", "value": "World Development Indicators"},
 "sourceNote": "Total population is based on…", "sourceOrganization": "…",
 "topics": [{"id": "19", "value": "Climate Change"}]}
```

`IndicatorMetadata` keeps the code, name, description (`sourceNote`), source id,
source name and source organization. Every part except the code and name is
optional, and a missing one stays `null`. An unknown code is **not** an HTTP error:
`/indicator/NOT.A.REAL.CODE` answers 200 with
`[{"message":[{"id":"120","key":"Invalid value",...}]}]`. The lookup records it as
an API error for that code. The same happens for `/country/ZZZ`.

### How a lookup is made safe

| Rule | Detail |
|------|--------|
| Pagination | Pages are read until the header's last page. The lookup never asks for a page past it. |
| Pages must agree | Every page must announce the same page count and total as page 1, and echo the page that was asked for. |
| The list must be complete | The record count must equal the announced total, or the lookup is refused. |
| Limits are checked first | 50 pages, 5,000 areas, 100 records for an indicator, 60 indicators per lookup. |
| Areas fail loudly | Any problem in the areas list is thrown. A partial list would make a missing area look unknown. |
| Indicators fail per code | An API error or a bad payload for one code is recorded for that code (`ApiError`). The other codes are still looked up. A transport failure stops the lookup. |
| Duplicates | A repeated code is looked up once, with a warning. Two different records for one code are a `Conflict`. |
| Invalid codes | A code that the URL builder refuses sends nothing. |
| No retries | Not here. The queue worker decides (ADR 0009). |

### The areas directory

`AreaDirectory` is built from the list and keeps what it received:

* Identical repeated records are kept once and reported.
* **Conflicting** records for one code are excluded, and reported with all their
  variants. They are never merged, and none is picked.
* A 2-letter code that two areas share is not indexed, and is reported.
* A record with an empty 2-letter code is kept (`iso2` is `null`). A record is
  never dropped for lacking one. The 3-letter code is the list's `id`, and a
  record whose `id` is not 3 characters has no `threeLetterCode()`. Nothing is
  inferred.
* `type` is `country` or `aggregate` from the region id, and `null` when the list
  gives no region. A country is never assumed.

### Which code a request may use, and which code comes back

Checked against the live API on 2026-12-18, one request at a time, with the
answers saved as fixtures (see the fixtures README). This settles a question the
importer turns on.

| Question | Answer |
|----------|--------|
| Are `HIC`, `LIC`, `LMC`, `UMC`, `INX` valid request codes? | **Yes**, for data and for the areas list. |
| Are `XD`, `XM`, `XN`, `XT`, `XY` valid request codes? | **Yes**, the same way. |
| Do the two differ? | **No.** `/country/HIC/indicator/SP.POP.TOTL?...` and the same with `XD` returned **byte-identical** answers, and so did all five pairs, the five together, and `BRA;XD` against `BRA;HIC`. |
| Which code does an answer use? | **Always the 2-letter one**, in `country.id`, for *every* area. A request for `HIC` is answered with `country.id` `XD`. A request for `BRA` is answered with `country.id` `BR`. |
| Which codes appeared in a real answer for all areas? | 266 rows for 2022, every `country.id` 2 letters. `countryiso3code` was non-empty for 261 and **empty for exactly the five income groups**. |
| What about both codes of one area at once? | `/country/XD;HIC` returns **one** record. The API de-duplicates them itself. |
| What does an unknown code do? | HTTP 200 with the `id` 120 "Invalid value" body, for `ZZZ` and for `ZZ` alike. **`BRA;ZZZ` fails the whole request**: no Brazil row comes back. |

Two consequences for the importer:

1. **The request code is free, the answer code is not.** A plan may ask with
   whichever name the caller used, and both work. But placing a row always means
   reading `country.id`, so the 3-letter code of a row either comes from
   `countryiso3code` or from the areas list. There is no third way.
2. **A request must hold only codes the list knows.** One unknown code loses the
   whole answer, which is why the planner puts only usable areas into a request.

### How the income groups are resolved

The income-group observations have an empty `countryiso3code` and the 2-letter
`country.id` `XD`, `XM`, `XN`, `XT` or `XY`. They are **in the areas list**, as
aggregates (live, 2026-12-18):

| Observation `country.id` | Areas list `id` | Name | Region id | Type |
|---|---|---|---|---|
| `XD` | `HIC` | High income | `NA` | aggregate |
| `XM` | `LIC` | Low income | `NA` | aggregate |
| `XN` | `LMC` | Lower middle income | `NA` | aggregate |
| `XT` | `UMC` | Upper middle income | `NA` | aggregate |
| `XY` | `INX` | Not classified | `NA` | aggregate |

All five pairs were confirmed again on 2026-12-18 by asking the live API for each
area on its own, by both of its codes (ten requests): each answered with one
record, `id` the 3-letter code, `iso2Code` the 2-letter one, region `NA`.

Three sources agree: the areas list, the `incomeLevel` object on every country
(for example `{HIC, XD, High income}`), and `/incomelevel`. The areas list and
`/incomelevel` also hold two more groups, `LMY`/`XO` and `MIC`/`XP`, as
aggregates. The real all-areas response that was saved had no observations for
them, and they resolve the same way if one appears. The table is **not in the code**. `AreaDirectory::resolve()` finds
the pair in whatever list it is given, and the tests pin the five pairs to the saved
capture.

* A reference with a 3-letter code is matched by that code only. If the list does
  not know it, it is **not** retried by its 2-letter code.
* A reference without a 3-letter code is matched by its 2-letter code.
* A 2-letter code that no area has is `UnknownIso2`. One that several areas have is
  `SharedIso2`. A reference with neither code is `MissingIdentifier`.
* If the list calls a match a country although the data gave no 3-letter code, the
  match is used, with a warning.

The Area entity can hold all five without a schema change: `code` holds `HIC`
(at most 16 characters) and `type` holds `aggregate`. `OdaCoreCompatibilityTest`
validates an Area for each, without saving it.

`Normalizer::normalize($response, $directory)` keeps these observations when it is
given the directory (area `XD` becomes `HIC`). Without a directory, or when the list
does not name the area, they are left out and counted in `warnings`, with the
reason.

### Mapping codes to entity IDs

Two classes, split by what each is allowed to touch:

| Class | Module | Job |
|-------|--------|-----|
| `Mapping\EntityIdMapper` (service `oda_core.entity_id_mapper`) | `oda_core` | Codes to entity IDs, reading storage. Knows no provider. |
| `Lookup\ReferenceMapper` (service `oda_worldbank.reference_mapper`) | `oda_worldbank` | Resolves references through the directory or lookup result, then calls the mapper once. Never touches storage. |

`MappingEntry` has one status for each case:

| Status | Meaning |
|--------|---------|
| `Mapped` | One stored entity matches exactly. The entry has its ID. |
| `Unresolved` | The lookup or directory could not say which code this is. The entry has the reason. |
| `MissingEntity` | The code is known, but no entity with it is stored. |
| `Ambiguous` | More than one entity has the code. All candidate IDs are given. None is chosen. |
| `Rejected` | The code is unusable (empty, spaces, too long), or only a case variant is stored. |

Rules: area codes are matched in capitals, indicator codes and provider ids exactly;
codes and entity IDs are never interchangeable; one query per 200 codes, with no
entity loaded; and the mapper cannot create or update anything (a test inspects its
source and checks every table before and after). See
[ADR 0010](adr/0010-lookup-and-entity-id-mapping.md).

## Describing metadata for the importer (M3 task 3)

The importer has to know which areas and indicators a scope involves, and the plugin
contract has no method for that. `WorldBankProvider` therefore implements the
optional `MetadataAwareProviderInterface` from `oda_core`
([data-provider-contract.md](data-provider-contract.md#the-optional-metadata-capability),
[ADR 0011](adr/0011-metadata-synchronization-and-import-planning.md)), and hands both of
its methods to one class: `Metadata\MetadataAdapter`
(service `oda_worldbank.metadata_adapter`). `normalize()` is **unchanged**.

```
 describeMetadata($scope)
   ─► MetadataAdapter::describe ─► MetadataLookup::areas()       the whole areas list
                                   MetadataLookup::indicators()  one request for each code
                                   AreaDirectory::resolve()      either code finds an area
                                 ─► MetadataDescription (plain data)

 normalizeWithMetadata($response, $description)
   ─► MetadataAdapter::normalize ─► directory rebuilt from the description ─► Normalizer
```

The adapter adds no new World Bank rule. It coordinates what task 2 built and puts
the answer in the platform's words. It never touches storage, and it does not use the
entity mapper: finding the stored entity for a code is the importer's job.

| Step | What happens |
|------|--------------|
| The scope | Only a request for observations can be described (`InvalidRequestException` otherwise). More than 60 distinct indicators are refused **before** anything is fetched. |
| The areas list | Always read in full, whichever areas are asked for, because the 2-letter codes that data uses are connected to the stored codes only by the list. A list that cannot be read in full is an exception. Nothing is kept. |
| Areas named in the request | Each name, in 2 or 3 letters, is resolved by the directory. `BR` and `BRA` are one area. Two names of one area (`XD` and `HIC`) are described once, with a warning. |
| Every area (`all`) | Every area of the list is described, with no "requested" name: 296 on the saved capture, 217 countries and 79 aggregates. |
| An area descriptor | `code` is the list's 3-letter code, which is what is stored. The alias is the 2-letter code, when the list has one. `type` is the list's (`country` or `aggregate`), and `NULL` for a record the list gives no region, never a guess. |
| An area that cannot be described | Unknown to the list: `Unknown`. A code that two different records claim, or a 2-letter code that two areas share: `Conflict`. A reference with neither code: `Invalid`. Each is a problem with a message, not a missing row. |
| An indicator | One lookup for each code. Name, `sourceNote` as the description, and the source's name as the source text. An unknown code is `Unknown`, a refused code is `Invalid`, two different records for one code are `Conflict`. |
| Normalizing with the description | The areas of the description make up an `AreaDirectory`, so **no list is fetched**, and `Normalizer::normalize($response, $directory)` runs as before. An observation that names its area only by an alias is kept, under the 3-letter code. |
| A description from another provider | Refused with a `LogicException`. |

The five income groups are the reason for all of this, and the adapter is where they
are solved. They are described from the list (see the table above, in
"How the income groups are resolved"), as aggregates with the 2-letter code as the
alias. **No income-group code or name is written in `src`.** A test scans the
module's PHP string literals for them. The normalizer keeps their observations,
including the one that has no value. The same response through the plugin's own
`normalize()` still leaves them out and counts them, and a test proves both.

Two things it does not do. It does not fetch observations, and it does not decide
what to do about a problem: the planner in `oda_import` does.

## Fixture-based testing

No automated test uses the internet. Responses come from files in
`web/modules/custom/oda_worldbank/tests/fixtures/`, delivered through a mocked
Guzzle handler. The mock fails the test if the code asks for more responses than
were queued, and a test asserts that exactly one request is made.

Each fixture is labelled in `tests/fixtures/README.md` as **real**, **real with an
edited header**, or **hand-built**:

| Case | Fixture | Origin |
|------|---------|--------|
| Normal country | `observations-single-country.json` | Real |
| Several countries | `observations-multi-country.json` | Real |
| Aggregate area | `observations-aggregate.json` | Real |
| Several indicators | `observations-multi-indicator.json` | Real |
| Income groups (no 3-letter code) | `observations-income-groups.json` | Real records, header edited |
| Null value | `observations-null-value.json` | Hand-built from a real file (real nulls exist only for "Not classified") |
| Forecast status | `observations-forecast.json` | **Hand-built.** `F` is documented but was not seen in the data we captured. |
| Several pages | `observations-page-1-of-3.json`, `observations-page-3-of-3.json` | Hand-built from real records |
| Empty result | `observations-empty.json` | **Real**, captured 2026-12-18 |
| Error with HTTP 200 | `error-invalid-value.json` | Real |
| Malformed JSON | `malformed-truncated.json` | Real, cut short |
| Incomplete metadata | `areas-incomplete.json`, `indicator-incomplete.json` | Hand-built |
| Areas, indicator | `areas-sample.json`, `indicator-population.json` | Real |

Tests by layer:

| Layer | What it covers |
|-------|----------------|
| Unit | URL builder (normal, several codes, ranges, hostile input), validator (every check above, with exact counts), normalizer (every fixture, null, forecast, exactness, areas, indicators), client (success, every HTTP status, every network failure type, bad JSON, error payloads, no retry, one request), the metadata adapter (countries by either code, the five income groups by both codes, conflicts, every-area, transport failures, the 60-indicator limit, income-group observations kept, no income-group literal in `src`), and the scope guard. The value objects and exceptions are tested in `oda_core`. |
| Kernel | That the World Bank provider is found by the `oda_core` manager, sits beside a provider from another module, and survives serialization; the whole pipeline with a mocked HTTP client, the preview command through the real container, compatibility with `oda_core`, and that **no entity is written**. The planner and synchronizer are tested in `oda_import` (`WorldBankPlanningTest`), with these same fixtures and a mocked HTTP client. |
| Functional | Not used. The module has no page or route to browse. The command is covered by Kernel tests with `CommandTester`, and by a manual `ddev dr` run. |

The tests were also checked the other way: four behaviours were broken on purpose
(skip the HTTP 200 error check, turn `null` into `0`, skip URL validation, send two
requests) and each time the matching tests failed. The files were then restored.

## Preview command

```bash
ddev dr oda:worldbank:preview [options]
```

| Option | Meaning | Default |
|--------|---------|---------|
| `--kind` | `observations`, `areas` or `indicators` | `observations` |
| `--indicators` | Comma list of indicator codes | |
| `--areas` | Comma list of area codes (lowercase is accepted and made capital) | |
| `--date` | `2022`, `2018:2022`, `2022Q1:2022Q4`, `2022M01` | |
| `--source` | World Bank source ID, for example `2` | |
| `--page`, `--per-page` | Paging | `1`, `10` |
| `--live` | Really send the request | off |
| `--file` | Preview a saved response instead of using the network | |

Exit codes: `0` success, `1` the request failed or the response is unusable, `2`
the command line is not valid.

Examples:

```bash
# 1. No flag: show the address only. Nothing is sent.
ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA,IND --date=2020:2022

# 2. Preview a saved response. No network. Relative paths start at web/.
ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA \
  --file=modules/custom/oda_worldbank/tests/fixtures/observations-single-country.json

# 3. Areas, from a saved file
ddev dr oda:worldbank:preview --kind=areas --areas=ABW,AFE,AFG \
  --file=modules/custom/oda_worldbank/tests/fixtures/areas-sample.json

# 4. A real request, one at a time, and it may take a minute
ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA --date=2023 --per-page=1 --live
```

Output of example 4 (live, 2026-12-18):

```
World Bank preview: observations
Address:  https://api.worldbank.org/v2/country/BRA/indicator/SP.POP.TOTL?format=json&date=2023&page=1&per_page=1
Sending the request. An uncached request can take a minute or more...
Response: HTTP 200 in 19.64 seconds
Check:    passed, 0 errors, 0 warnings
Paging:   page 1 of 1, 1 per page, 1 records in total
Credit:   The World Bank
Licence:  CC BY 4.0 (the default for World Bank datasets; the licence of a specific dataset can differ)
Source:   id 2, last updated 2026-12-16
Fetched:  2026-12-18 08:10:39 UTC

| indicator   | area | period | value     | status |
| SP.POP.TOTL | BRA  | 2023   | 211140729 |        |

Nothing was stored: this command does not write to the database.
```

The command has no dependency on entity storage, so it cannot create or update
anything. A Kernel test counts `oda_area`, `oda_indicator` and `oda_observation`
rows before and after every mode, including failures, and expects zero change. All
text that comes from the API is escaped before it is printed, so a name that
contains `<error>` is shown as text and cannot change the console formatting.

The module must be enabled on the site (`ddev dr en oda_worldbank`). It is, and
`config/sync/core.extension.yml` lists it.

## The GDP dashboard's client is separate

The GDP dashboard (`oda_gdp_dashboard`) has its own World Bank client, `WorldBankGdpClient`. It
is **not** the `worldbank` provider described above, and it does not use the provider's URL builder,
validator or normalizer. It differs from the provider in these ways:

| | Provider (`oda_worldbank`) | GDP dashboard (`WorldBankGdpClient`) |
|---|---|---|
| Used by | The importer (`oda_import`), through the plugin contract | The public `/oda/gdp-dashboard` page |
| When it calls the API | Only when an import runs | On a visitor's request, when its cache misses |
| Connect and total timeout | 10 seconds and 90 seconds | 20 seconds per request |
| Validation | Full validator with a report of every problem | Only checks that the answer has a data array |
| Body size limit | 25 MiB | None |
| Retries | None in the provider; the importer retries | None |
| Caching | None; the importer stores rows | Drupal cache: countries for 24 hours, series for 1 hour |
| Writes to the database | Only the importer | Never |

Requests made by the dashboard:

* `GET https://api.worldbank.org/v2/country?format=json&per_page=400`, for the country list.
* `GET https://api.worldbank.org/v2/country/<ISO3>/indicator/<code>?format=json&date=<start>:<end>&per_page=100`,
  for one country's series. `<code>` is `NY.GDP.MKTP.CD` (GDP) or `SP.POP.TOTL` (population).

The architecture of this path, its cache keys, failure behaviour and the open decision are in
[Architecture: visitor-facing World Bank calls](architecture.md#visitor-facing-world-bank-calls-the-gdp-dashboard).

## Known limitations

1. **Income groups are left out by the plugin's plain `normalize()`, and kept by
   `normalizeWithMetadata()`.** In a real all-areas response, 130 of 7,053 records
   (the income groups `XD`, `XM`, `XN`, `XT`, `XY`) have an *empty* 3-letter code.
   The areas list resolves them (see above), and `Normalizer::normalize($response,
   $directory)` keeps them. `DataProviderInterface::normalize()` takes no directory
   and was not changed, so through it they are still left out and counted in
   `warnings`. The importer must use `normalizeWithMetadata()` with the description
   the planner holds (M3 task 3, [ADR 0011](adr/0011-metadata-synchronization-and-import-planning.md)).
   Which of the two a caller used is the only difference in the result.
2. **The `F` (forecast) status and real `null` values for a normal country were not
   seen in the data.** Their fixtures are hand-built from the documentation. The
   only real nulls found were for "Not classified" (`XY`), which has no 3-letter code.
3. **No retries inside the provider.** By design. The importer owns retry policy.
4. **Timeouts versus a slow API.** Requests took 17 to 67 seconds when measured, and
   on 2026-12-18 one earlier attempt got no bytes in 240 seconds. The client allows
   10 seconds to connect and 90 for the whole request. A request that needs longer
   is reported as retryable, not retried.
5. **Body size is checked after download.** The 25 MiB limit stops the data from
   being used. It does not stop the download. Our page-size cap of 10,000 keeps
   normal responses far below it.
6. **One indicator per indicators request, and a limited set of period forms.**
   Other forms of the API (`YTD`, `mrv`, mixed frequency) are refused, not guessed.
7. **Unverified indicator code character set.** The documentation does not list it.
   The rule was widened to allow a leading digit and a hyphen because real codes
   need them. A real code with another character would be refused until the rule is
   changed.
8. **The preview command is World Bank specific.** The contract itself is generic
   and lives in `oda_core` (ADR 0009). A neutral `--provider` option can come with
   a second real provider.
9. **Not tested against the live API in automation**, by design. The live API was
   used by hand: two requests through the preview command and one capture of the
   empty-result shape on 2026-12-18.
