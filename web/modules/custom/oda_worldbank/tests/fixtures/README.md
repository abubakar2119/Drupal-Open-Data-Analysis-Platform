# Saved World Bank responses

These files are raw API response bodies, used by the automated tests so that no
test needs the internet. They are read as they would arrive from the API.

**Source and terms.** World Bank Indicators API v2
(`https://api.worldbank.org/v2`). The data is © The World Bank, published under
CC BY 4.0 unless a specific dataset says otherwise. Credit: "The World Bank:
World Development Indicators". The responses were captured on 2026-12-18; the
dataset's own "last updated" date inside them is 2026-12-16.

## How each file was made

Be careful with this table when you add a file: say honestly whether the API
sent it, or whether a person edited it.

| File | Made how | What it is for |
|------|----------|----------------|
| `observations-single-country.json` | **Real**, unchanged | Brazil population, 3 years. The normal case. |
| `observations-multi-country.json` | **Real**, unchanged | Brazil and India GDP, 2019 to 2022. Several areas. |
| `observations-aggregate.json` | **Real**, unchanged | The World (an aggregate) population. |
| `observations-multi-indicator.json` | **Real**, unchanged | Two indicators at once. `sourceid` is `null` here. |
| `error-invalid-value.json` | **Real**, unchanged | An error sent with HTTP 200 and no data. |
| `areas-sample.json` | **Real**, unchanged | Aruba, "Africa Eastern and Southern" (an aggregate, region `NA`) and Afghanistan. Page 1 of 99. `per_page` is text here. |
| `indicator-population.json` | **Real**, unchanged | The description of `SP.POP.TOTL`. |
| `observations-income-groups.json` | Real records, **header edited** | Records chosen from a real one-year response for all areas: Brazil, the World, and three income groups. The income groups have an **empty 3-letter code**, and "Not classified" has a real `null` value. The header's totals were changed to match the 5 records. |
| `malformed-truncated.json` | Real response, **cut off** | A response that ends in the middle of a record (invalid JSON). |
| `observations-null-value.json` | **Hand-built** from `observations-single-country.json` | Brazil 2024 has `"value": null`. Real nulls exist only for "Not classified", which has no 3-letter code, so a null for an ordinary country was made by hand. |
| `observations-forecast.json` | **Hand-built** from `observations-single-country.json` | Brazil 2025 has `"obs_status": "F"`. The World Bank documents `F` as "forecast" (V2 features article). No real response with a status was found. |
| `observations-page-1-of-3.json`, `observations-page-3-of-3.json` | **Hand-built** from real records | Paging headers (`pages: 3`, `total: 5`, `per_page: 2`) around real records. |
| `observations-empty.json` | Real, unchanged | A request for a year with no data (Brazil, `date=1800`), captured on 2026-12-18: every number is `0`, `sourceid` and `lastupdated` are `null`, and the records are `null`. The validator also accepts `[]` instead of `null`. |
| `areas-incomplete.json` | **Hand-built** from `areas-sample.json` | Aruba has no `region`; "Africa Eastern and Southern" has an empty region. The area type cannot be known. |
| `indicator-incomplete.json` | **Hand-built** from `indicator-population.json` | No `source` and no `sourceNote`. |
| `areas-all.json` | **Real**, unchanged | The whole `/country` list (`per_page=400`, one page): 296 areas, 217 countries and 79 aggregates, captured on 2026-12-18. It holds the five income groups as aggregates: `HIC` (2-letter `XD`), `LIC` (`XM`), `LMC` (`XN`), `UMC` (`XT`) and `INX` (`XY`). A snapshot: the real list changes now and then, so tests read facts from it that do not depend on the count of countries. |
| `incomelevels.json` | **Real**, unchanged | The `/incomelevel` list captured on 2026-12-18: seven levels, with the 2-letter code of each (`HIC` is `XD`...). It is the second, independent source for the income groups. |
| `areas-page-beyond-last.json` | **Real**, unchanged | What `/country?per_page=400&page=2` answers when there is only one page: `page` 2, `pages` 1 and an empty list. The validator refuses it, so a lookup must never ask for a page after the last. |
| `areas-page-1-of-3.json`, `areas-page-2-of-3.json`, `areas-page-3-of-3.json` | Real records, **header composed** | The records of `areas-all.json` in their real order, cut into the three pages a request with `per_page=100` gives (100, 100 and 96 records). The headers were written by hand in the real format (`per_page` is text). |
| `areas-income-groups.json` | Real records, **header edited** | Seven records of `areas-all.json`: Brazil, the World, and the five income groups. Small enough to read at a glance. |
| `areas-duplicate-codes.json` | **Hand-built** from real records | Brazil twice, identical; two different areas that both have the code `AAA`; two areas (`XX1`, `XX2`) that share the 2-letter code `ZZ`; and India. The API has not been seen to send duplicates. |
| `areas-optional-missing.json` | **Hand-built** | Areas with details missing: an empty 2-letter code, no region, a region with only an `id`, empty details (`""`), and no income level. The real list always has them, so this is made up to test the cases. |
| `areas-empty.json` | **Hand-built** | An empty result in the shape seen live for an empty data request (all numbers `0`, `sourceid` and `lastupdated` `null`, records `null`). An empty areas list has not been seen. |
| `indicators-duplicate.json` | **Hand-built** from `indicator-population.json` | The same indicator twice in one response. |

### Captured on 2026-12-18 to settle the area-code question

These six are **real and unchanged**, headers included. They were captured to
answer "which area codes may a request use, and which codes come back?" Each is
the exact body of one live request, listed with it.

| File | Made how | The request it is the answer to | What it shows |
|------|----------|--------------------------------|---------------|
| `observations-income-groups-live.json` | **Real**, unchanged | `/country/XD;XM;XN;XT;XY/indicator/SP.POP.TOTL?format=json&date=2022&page=1&per_page=50` | All five income groups in one answer, with a real header. The same request by `HIC;LIC;LMC;UMC;INX` gave **byte-identical** bytes. "Not classified" has a real `null` value. Unlike `observations-income-groups.json`, nothing here was edited. |
| `observations-all-areas-2022.json` | **Real**, unchanged | `/country/all/indicator/SP.POP.TOTL?format=json&date=2022&page=1&per_page=400` | Every area for one year: 266 rows on one page. Exactly 5 of them (the income groups) have an empty 3-letter code. Every row names its area by a **2-letter** code. |
| `observations-country-and-income-group.json` | **Real**, unchanged | `/country/BRA;XD/indicator/SP.POP.TOTL?format=json&date=2022&page=1&per_page=50` | A country and an income group in one answer. `BRA;HIC` gave byte-identical bytes. |
| `observations-income-group-single.json` | **Real**, unchanged | `/country/HIC/indicator/SP.POP.TOTL?format=json&date=2022&page=1&per_page=50` | Asked by the **3-letter** code, answered with `country.id` `XD` and an empty 3-letter code. The request code does not decide the answer's code. |
| `areas-income-groups-live.json` | **Real**, unchanged | `/country/HIC;LIC;LMC;UMC;INX?format=json&page=1&per_page=10` | The five in the areas list, with a real header. By the 2-letter codes: byte-identical. |
| `areas-both-codes-of-one-area.json` | **Real**, unchanged | `/country/XD;HIC?format=json` | **One** record. The API itself treats the two codes as one area. |

## Things the real files show that are easy to get wrong

* An error is sent as HTTP 200: `[{"message":[{"id":"120","key":"Invalid value",...}]}]`.
* `per_page` is a number in data responses and text (`"3"`) in metadata responses.
* `sourceid` is `null` when several indicators are requested.
* `country.id` is a 2-letter code (`BR`) and `countryiso3code` is the 3-letter
  one (`BRA`). The income groups have only the 2-letter code.
* An aggregate is recognised in the areas list by `region.id` equal to `NA`.
* The income groups are in the areas list as aggregates. Their `iso2Code` is the
  `country.id` that data responses give (`XD`), and their `id` is the 3-letter
  code that data responses leave empty (`HIC`). An unknown area or indicator
  gets the same `id` 120 error as above, with HTTP 200.
* Every country carries `incomeLevel` (`id`, `iso2code`, `value`) too. For a
  country, `iso2code` is the code of its income group (`XT` for `UMC`).
* A value is a JSON number, or `null` for "no data".
* **A request accepts either code of an area, and the answer always uses the
  2-letter one.** `/country/HIC/...` and `/country/XD/...` returned byte-identical
  answers on 2026-12-18, and both name the area `XD` with an empty
  `countryiso3code`. So the code a caller asks with says nothing about the code
  that comes back, for any area: asking for `BRA` also answers `country.id` `BR`.
  Only the areas list joins the two.
* **Asking for both codes of one area returns one record, not two.** The API
  itself de-duplicates `XD;HIC`.
* **One bad code fails the whole request.** `/country/BRA;ZZZ/...` returns the
  error above, not Brazil's row, so a request must hold only codes the list knows.

The shapes the API documents are in the World Bank Data Help Desk articles
"API Basic Call Structures", "Country API Queries", "Indicator API Queries" and
"New Features and Enhancements in the V2 API".

## Adding or refreshing a fixture

1. Request it once, by hand, with `ddev dr oda:worldbank:preview ... --live`, or
   with `curl` using `format=json`.
2. Save the body unchanged.
3. Add a row above that says whether it is real or edited.

Tests must never request these from the internet.
