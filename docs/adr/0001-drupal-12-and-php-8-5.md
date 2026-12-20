# 0001. Build on Drupal 12 and PHP 8.5

* Status: Accepted
* Date: 2026-12-18

## Context

The project owner chose Drupal 12 as a fixed requirement. Drupal 12.0.1 was the
current release when we set up (checked against the Drupal.org package feed on
the day, not assumed from earlier research).

Verified facts:

* Drupal 12.0.1 requires **PHP 8.5 or newer**. It also moves to Symfony 8.x and
  Guzzle 8.x.
* DDEV 1.25.6 has a `drupal12` project type, and its PHP 8.5 and MariaDB 11.8
  images work.
* The Charts module, 5.2.4 at the time of writing, declares support for
  `^10.3 || ^11 || ^12`.

## Decision

Run on **Drupal 12.0.1, PHP 8.5, MariaDB 11.8**, inside DDEV. Our modules declare
`core_version_requirement: ^12` and use Drupal 12 APIs only: PHP attributes for
entity types and hooks, no annotations, no procedural hooks.

## Consequences

* We use the newest APIs, and our code will not need a rewrite for Drupal 12.
* The set of contributed modules that work today is smaller. At the last check,
  several popular modules did not yet declare Drupal 12 support (for example
  Paragraphs, Feeds, Config Split, Views Data Export). We avoid depending on
  them. See `docs/architecture.md`.
* Drupal 12 is young, so we will hit bugs that older versions have already
  shaken out. The Charts problem in ADR 0003 is the first example.
* The host machine needs Docker. A host PHP is not required for the site itself.
