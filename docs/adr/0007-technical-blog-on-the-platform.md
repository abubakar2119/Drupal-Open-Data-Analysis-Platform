# 0007. Host the technical blog on the platform itself

* Status: Accepted
* Date: 2026-12-18

## Context

The owner wants to document the build through technical articles. The articles
will explain the project and its data, so keeping them next to the data they
describe has value: an article can link to an indicator, and a chart can sit
beside the paragraph that explains it.

## Decision

Publish the blog on the same Drupal site, as a **content type**
(`technical_article`) with a listing View at `/blog`. Articles are ordinary nodes:
editors write them in Drupal's standard editor, and the site's normal publishing
workflow, permissions and caching apply.

Observations are **not** nodes (ADR 0002). Only the prose is.

Details of the content type and the publishing plan are in
`docs/blog-publishing-plan.md`.

## Consequences

* No second system to host, secure or keep in sync.
* Articles are content, not configuration. The content *structure* is exported to
  `config/sync`; the articles themselves live in the database and need a content
  export (Drupal core's `content:export` is experimental) or a database backup to
  move between sites.
* A blog and a data platform have different audiences. If they diverge, the
  blog content type can be split into its own module or site without touching the
  data model.
