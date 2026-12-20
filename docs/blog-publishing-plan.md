# Technical blog: structure and publishing plan

The blog lives on this Drupal site ([ADR 0007](adr/0007-technical-blog-on-the-platform.md)).
This page describes what was **built** (the content structure) and what is
**proposed** (the articles and the order to publish them). **No articles have been
written or created yet.** The structure is empty and ready.

## What exists now

A content type **Technical article** (machine name `technical_article`), and a
listing page at **`/blog`**.

| Field | Machine name | Type | Required | Notes |
|-------|--------------|------|----------|-------|
| Title | `title` | Text | Yes | Built into every node. |
| Body | `body` | Formatted text with summary | Yes | The article text. |
| Summary | `body` (summary part) | Plain text | No | Drupal's built-in summary of the body. It is shown on the `/blog` list. If left empty, Drupal shows the first 600 characters of the body instead. |
| Published date | `created` ("Authored on") | Date | Yes (defaults to now) | See the decision below. |
| Related dataset | `field_related_dataset` | Reference to one or more **Indicators** | No | See the decision below. |
| Source / reference links | `field_references` | Link, many values | No | Each link has an optional title. |

Editors with the **Content editor** role can create and edit technical articles.
Anyone can read published ones.

### Two decisions you should review

**1. "Published date" uses Drupal's built-in "Authored on" date, not a new field.**
Every node already has a date that Drupal uses for sorting, feeds and display.
A second "published date" field would be a second place to type the same date and
would drift out of sync. Editors can change "Authored on" to back-date or
future-date an article. The trade-off is that the label in the form says
"Authored on". It can be renamed in the form display without a new field if you
want.

**2. "Related dataset" points at an Indicator, because there is no Dataset entity
yet.** In this platform an indicator with all its areas and years is the unit
people think of as a dataset (for example "GDP (current US$)"). The earlier plan
had a separate Dataset configuration entity (provider, indicators, countries,
schedule). That belongs to the importer phase. When it exists, add a second
reference field to it. The field allows several indicators, since one article often
compares two.

## The proposed articles

Eight articles, in the order they make sense to publish. Each is tied to a
milestone of the [roadmap](implementation-roadmap.md) so it can be written with the
code fresh. Status of every row today:
**not written**.

| # | Working title | Publish after | What the reader learns | Show |
|---|----------------|--------------|------------------------|------|
| 1 | Why we are building an open data platform on Drupal | M0 to M1 (done) | The goal, the five decisions, and what was ruled out. | The architecture diagram. |
| 2 | Writing a custom Drupal module: a tour of `oda_core` | M0 to M1 (done) | Module anatomy: `info.yml`, permissions, entity classes, tests. | The file tree. |
| 3 | Custom content entities for hundreds of thousands of rows | M0 to M1 (done) | Why not nodes. Attribute-based entity types, schema, indexes, the unique key, the `DOUBLE` surprise. | The `SHOW CREATE TABLE` output, before and after. |
| 4 | Views + Charts: one line per country from long-format data | M0 to M1 (done) | The proof of concept, the Drupal 12 patch, the sort-by-period rule. | The live chart from `/oda/poc/chart`. |
| 5 | Talking to the World Bank API without trusting it | M2 | What we measured: 17 to 67 second responses, HTTP 200 errors, 502s, XML default. | The saved raw responses. |
| 6 | Importing and normalizing data safely | M2 to M3 | Long format, upsert, idempotency, transactions, why chunks of 1,000. | A before/after row count from running an import twice. |
| 7 | Queues and cron: importing in the background | M3 | Queue API, cron budgets, retry and suspend exceptions, locks. | A run log. |
| 8 | Testing and performance: what broke and what we measured | M4 onward | Test strategy, the missing core test classes, query plans, caching. | The test results and timings. |

Articles 1 to 4 can be written from work that already exists. Articles 5 to 8
need the importer (M2 and M3), which is the next implementation phase.

The eight topics the owner listed map to these articles as: architecture (1),
custom module development (2), World Bank API integration (5), importing and
normalization (6), Queue and Cron (7), custom content entities (3), Views + Charts
(4), testing and performance (8).

## How an article is produced

1. **Draft** with the real output: commands, tables, screenshots. Copy results
   from the running system, never from memory.
2. **Mark facts and opinions.** The project's convention is **Confirmed** (we
   checked it, with the date) and **Recommendation** (our judgment). Keep it.
3. **Explain in simple language first,** then show the code.
4. **Link** the article to the indicators it discusses with "Related dataset", and
   to external documentation with "Source / reference links".
5. **Review** by a second person, then publish. Unpublished drafts are visible
   only to editors.
6. **After a milestone changes the facts,** update the article and mention it.
   Do not leave the old statement standing.

## Not decided yet

* Whether article text (content) should be exported to Git. Drupal's content export
  is experimental, so for now articles live in the database and in backups.
* Clean URLs such as `/blog/my-title`. The Pathauto module declares Drupal 12
  support and would do it. Not installed, since it is not needed yet.
* Comments. The blog type has none, to avoid moderation work.
