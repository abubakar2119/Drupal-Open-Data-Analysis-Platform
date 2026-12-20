# Architecture decision records

An ADR is a short note that records **one decision, why we made it, and what it
costs us**. When someone asks "why is it built this way?" in a year, the answer
is here instead of in someone's memory.

| # | Decision | Status |
|---|----------|--------|
| [0001](0001-drupal-12-and-php-8-5.md) | Build on Drupal 12 and PHP 8.5 | Accepted |
| [0002](0002-custom-content-entities-for-data.md) | Store data in lightweight custom content entities | Accepted |
| [0003](0003-views-and-charts-for-visualization.md) | Visualize with Views + the Charts module | Accepted, with a patch to review |
| [0004](0004-configuration-management.md) | Keep site configuration in `config/sync` | Accepted |
| [0005](0005-tooling-choices.md) | Tooling: Drush 15 RC, code generator dev branch, Guzzle update | Accepted, revisit at Drush 15 stable |
| [0006](0006-drupal-core-from-source-for-tests.md) | Install `drupal/core` from source so tests can run | Accepted |
| [0007](0007-technical-blog-on-the-platform.md) | Host the technical blog on the platform itself | Accepted |
| [0008](0008-data-provider-plugin-type-location.md) | Where the DataProvider plugin type lives (first placement, in `oda_worldbank`) | Superseded by 0009 |
| [0009](0009-data-provider-contract-in-oda-core.md) | The DataProvider contract lives in `oda_core` | Accepted |
| [0010](0010-lookup-and-entity-id-mapping.md) | Metadata lookup and code-to-entity-ID mapping: placement, income groups, case rules | Proposed, implemented in M3 task 2 |
| [0011](0011-metadata-synchronization-and-import-planning.md) | Metadata synchronization and import planning: an optional provider capability, create-only sync, the planner | Proposed, implemented in M3 task 3 |
| [0012](0012-queue-worker-and-observation-import.md) | Queue worker and observation import: one item per request, a versioned payload, bounded retries | Proposed, implemented in M3 task 4 |
| [0013](0013-import-runs-and-request-records.md) | Import runs and the record of each request: counted once by the database, status read from the records | Proposed, implemented after M3 task 4 |

Decisions 1 to 4 and 7 were chosen by the project owner before implementation
began. Decisions 5 and 6 were forced by what we found when setting up, and are
the ones worth reviewing. Decision 8 followed an instruction that conflicted with the
module layout, and decision 9 corrected it. Decisions 10, 11 and 12 were made by
the implementation (the placement was forced by the module guard tests, decision
11 by the rule that the generic contract stays as it is, and decision 12 by how
Drupal's queue treats an item that throws) and still need the owner's review.
Decision 13 followed the owner's approval of its design, including the second
table for the record of each request, and also awaits review.

## Template

```markdown
# NNNN. Title

* Status: Proposed | Accepted | Superseded by NNNN
* Date: YYYY-MM-DD

## Context
What problem are we solving, and what did we verify?

## Decision
What we chose, in one or two sentences.

## Consequences
What gets easier, what gets harder, what we must watch.
```
