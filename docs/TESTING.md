# Testing

This page explains which tests exist, how to run each check, which checks run inside DDEV, and
which ones need more than the standard setup. Results from the most recent review are at the
end of the page.

All commands run from the **project folder** and use DDEV. Use `ddev` commands, not the host PHP.

## Summary

| Check | Command | Runs in DDEV? | Needs internet? | Changes data? |
|-------|---------|---------------|-----------------|---------------|
| Unit and Kernel tests (PHPUnit) | `ddev phpunit` | Yes | No (uses saved fixtures) | Only temporary, prefixed tables |
| Coding standards (PHPCS) | `ddev phpcs` | Yes | No | No |
| Type checking (PHPStan) | `ddev phpstan` | Yes | No | No (writes a cache) |
| PHP syntax | `ddev exec php -l <file>` | Yes | No | No |
| Composer file | `ddev composer validate --strict` | Yes | No | No |
| Known vulnerabilities | `ddev composer audit` | Yes | **Yes** (advisory services) | No |
| Configuration differences | `ddev dr config:status` | Yes | No | No |
| Live World Bank request | `ddev dr oda:worldbank:preview ... --live` | Yes | **Yes** | No (stores nothing) |

## Automated tests (PHPUnit)

### Running them

```bash
# Project folder
ddev phpunit
```

With no arguments the command runs every test under `web/modules/custom`. Run a folder or a file
with a path:

```bash
# Project folder
ddev phpunit web/modules/custom/oda_core/tests/src/Kernel
ddev phpunit --filter testUpsertIsIdempotent web/modules/custom/oda_core
```

Expected: PHPUnit ends with `OK (<n> tests, <n> assertions)`. A line `OK, but there were issues!`
means the tests passed but PHPUnit recorded deprecations, risky tests or skips. Read the
summary above that line.

### How the command is set up

`.ddev/commands/web/phpunit` runs PHPUnit with Drupal core's configuration, `web/core/phpunit.xml.dist`.
It sets three variables, which you can override for one run:

| Variable | Default | Meaning |
|----------|---------|---------|
| `SIMPLETEST_BASE_URL` | `http://localhost` | Base URL for browser-based tests |
| `SIMPLETEST_DB` | `mysql://db:db@db/db` | Database used by Kernel and Functional tests |
| `BROWSERTEST_OUTPUT_DIRECTORY` | `/var/www/html/web/sites/simpletest/browser_output` | Output of browser tests |

Kernel tests use the DDEV database. Each test creates its own tables with a random prefix and
removes them afterwards, so they never touch the site's tables. This is standard for Drupal's
test system. The tests were run on a separate DDEV project with its own database, so the active
development site was not used.

### Test types in this repository

| Type | Count (files) | Where | What it covers |
|------|---------------|-------|----------------|
| Unit | 26 | `web/modules/custom/*/tests/src/Unit/` | Plain PHP, no Drupal bootstrap. Validators, URL builder, retry policy, task codec, scope guards. |
| Kernel | 31 | `web/modules/custom/*/tests/src/Kernel/` | A minimal Drupal with real database tables. Entity CRUD, schema and unique keys, upserts, access, Views, Charts, module install, the import planner and queue. |
| Functional | 0 | — | No Functional (browser) tests exist yet. |

The test modules are in `web/modules/custom/oda_core/tests/modules/`.

### Fixtures: no live API calls

The tests never call the World Bank API. They use saved responses in each module's `tests/fixtures/`
folder, and a mocked HTTP client where the code makes a request. Some fixtures are real responses,
and some are written by hand from the API documentation. The
[World Bank provider](world-bank-provider.md#fixture-based-testing) page lists which is which.

### Scope guards

Several unit tests check the structure of the code. For example, the `oda_worldbank` tests fail if
that module starts to write entities, and the `oda_core` tests fail if its shared files name a provider.
They protect the architecture described in [Architecture](architecture.md).

## Coding standards (PHPCS)

```bash
# Project folder
ddev phpcs
ddev phpcs web/modules/custom/oda_core
```

The configuration is `phpcs.xml.dist`. It applies the Drupal and DrupalPractice standards to the custom
modules.

Expected: no output and exit code 0 when the code is clean. Any error or warning is listed with its file and line.

To fix simple style problems automatically:

```bash
# Project folder
ddev exec vendor/bin/phpcbf
```

Use the fixer with care. It can change code in ways that break the file. Run `ddev phpunit` or
`ddev exec php -l <file>` after using it.

## Type checking (PHPStan)

```bash
# Project folder
ddev phpstan
```

With no arguments, two passes run and both are always reported:

1. The code in the `src` folders of `oda_core`, `oda_worldbank` and `oda_import`, at **level 9**
   (`phpstan.neon.dist`).
2. The tests, at **level 7** (`phpstan.tests.neon.dist`). Drupal's test base classes return untyped
   services, which the strictest levels report on every line.

Expected: both passes end with `[OK] No errors`.

Pass your own arguments to run one pass with a different configuration:

```bash
# Project folder
ddev phpstan analyse --level=5 web/modules/custom/oda_core/src
ddev phpstan clear-result-cache
```

PHPStan does not analyse `oda_gdp_dashboard`. There is no baseline file, and the only ignored
rule is narrow and explained in the configuration file.

## Syntax checks

```bash
# Project folder
ddev exec php -l web/modules/custom/oda_import/src/Plan/ImportPlanner.php
```

Or check every custom PHP file at once:

```bash
# Project folder
ddev exec 'find web/modules/custom scripts -name "*.php" -print0 | xargs -0 -n1 php -l | grep -v "No syntax errors"'
```

No output means every file is valid.

## Composer checks

```bash
# Project folder
ddev composer validate --strict
ddev composer audit
```

`validate --strict` checks `composer.json` and `composer.lock` against the schema. It works offline.

`audit` checks the installed packages against known advisories. It **needs internet access**.
If it fails with no message, see [Troubleshooting](TROUBLESHOOTING.md#composer-audit-fails-with-no-message).

## Configuration checks

```bash
# Project folder
ddev dr config:status
```

Expected on a fresh install from `config/sync/`: `No differences between DB and sync directory.`
On a development site that has changes, the command lists the differing items. This is not a test
failure, but it shows that the database and the repository disagree.

## Live World Bank request

A live check confirms that the integration works against the real API. It stores nothing.

```bash
# Project folder
ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA --date=2023 --per-page=1 --live
```

Expected: `Response: HTTP 200`, `Check: passed, 0 errors, 0 warnings`, and `Nothing was stored`.
A live request can take 15 to 67 seconds. The test suite does not use this command.

## Running checks before a pull request

A short sequence that covers the checks in this page:

```bash
# Project folder
ddev phpunit
ddev phpcs
ddev phpstan
ddev composer validate --strict
```

For a change to one module, run its folder first (`ddev phpunit web/modules/custom/<module>`), then
the full suite.

## Known gaps

- No Functional (browser) tests exist. Views pages and the dashboard are not tested in a browser.
- `oda_gdp_dashboard` has **no tests**, and it is not covered by PHPStan. Its PHPCS findings are listed below.
- `composer audit` cannot run offline.
- The Charts module's `charts_chartjs_requirements` hook triggers deprecation notices in five
  `ChartsViewTest` tests. The hook is in third-party code, and the notices are reported by PHPUnit.

## Latest results

These results come from a review on 2026-12-22. The checks ran in a separate DDEV project cloned
from `main` at commit `4a6e503`, with its own database. The active development site was only read
(`config:status`, route status), not changed.

| Check | Result |
|-------|--------|
| `ddev phpunit` | **OK, but there were issues.** 1,091 tests, 11,178 assertions, 0 failures, 0 errors. 34 deprecations, all from the Charts module's `charts_chartjs_requirements` hook, triggered by five `ChartsViewTest` tests. |
| `ddev phpstan` | **Passed.** Code at level 9: `[OK] No errors`. Tests at level 7: `[OK] No errors`. |
| `ddev phpcs` | **Failed:** 1 error and 2 warnings, all in `oda_gdp_dashboard`. The error is a missing function doc comment in `GdpDashboardController.php` (line 21). The warnings are `\Drupal` calls in `GdpDashboardBlock.php` (lines 25 and 27). The three custom modules covered by PHPStan report no PHPCS findings. |
| PHP syntax (`php -l`) on all custom PHP | Passed. No syntax errors. |
| `ddev composer validate --strict` | Passed: `./composer.json is valid`. |
| `ddev composer audit` | **Not completed.** The command exited 1 with no message. The advisory request to Packagist did not complete in the review environment. Run it again with network access. |
| `ddev dr config:status` (fresh install from `config/sync/`) | Passed: `No differences between DB and sync directory.` |
| `ddev dr config:status` (active development site, read only) | Differences found: `oda_gdp_dashboard` is enabled in the database only, and the GDP dashboard block and the `oda_poc_chart` View differ from the exported versions. |
| `ddev dr oda:worldbank:preview --live` | Passed: `HTTP 200` in about 15 seconds, one record, nothing stored. |

The PHPCS findings are reported here and not fixed. Fixing them changes the dashboard module's
code, and this review did not change application code.
