# 0006. Install `drupal/core` from source so tests can run

* Status: Accepted. Revisit if Drupal publishes a test-enabled package.
* Date: 2026-12-18

## Context

Drupal's automated tests (Unit, Kernel, Functional) extend base classes that ship
inside core, such as `Drupal\KernelTests\KernelTestBase`. After the first
`composer install` of Drupal 12.0.1, **those classes were missing**:
`web/core/tests/` did not exist, and neither did the `modules/*/tests/` folders.

We confirmed the cause:

* The published `drupal/core` repository carries a `.gitattributes` file at
  12.0.1 that says `tests export-ignore` with the comment "Exclude test code from
  packaged releases." Composer's default download is a zip built from that
  repository, so it leaves the tests out.
* The same repository at the same tag **does** contain `tests/` in its git
  history, and the git source install gets them.
* The `drupal/core-dev` package, which we require, lists PHPUnit, Mink and other
  tools, but not core's own test classes.

We searched Drupal.org for a documented Drupal 12 way to run tests from a Composer
install and found none. This decision is therefore our own workaround. It is not
an official Drupal procedure.

## Decision

Tell Composer to install `drupal/core` from its git source:

```json
"config": {
    "preferred-install": {
        "drupal/core": "source"
    }
}
```

`composer reinstall drupal/core` then clones the repository (about 270 MB) at
the exact version in `composer.lock`. The version does not change: still 12.0.1.

## Consequences

* The tests can run (`ddev phpunit`), including core test base classes, and the
  `phpunit.xml.dist` that core ships works as written.
* `web/core` becomes a git working copy. It is ignored by our own `.gitignore`,
  so it is never committed to the project repository.
* The first install is slower and larger. Subsequent `composer install` runs only
  fetch what changed.
* Composer will refuse to update `drupal/core` if someone edits files inside
  `web/core`. Do not edit core.
* A production deployment does not need tests. On a fresh build, run
  `composer install --no-dev --prefer-dist`. Composer's source reads that flag
  as "dist first", which overrides the setting above (confirmed in Composer's
  `DownloadManager::getAvailableSources()`). An *existing* checkout keeps its
  installation source on update.
* If Drupal later publishes a package with tests (for example a test-only
  companion package), switch to it and remove this setting.
