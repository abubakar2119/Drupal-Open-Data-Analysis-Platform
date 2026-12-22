# Development setup

How to run the platform on your own computer, and the everyday commands. Nothing
here needs a PHP or database install on your machine: everything runs inside
[DDEV](https://ddev.com/) containers.

## What you need

| Tool | Version used | Notes |
|------|--------------|-------|
| Docker | 29.x | Docker Desktop or Docker Engine. |
| DDEV | 1.25.6 | The project type `drupal12` needs a recent DDEV. |
| Git | any recent | |

The containers provide PHP 8.5, MariaDB 11.8, Node.js 24 and Composer 2. Drupal 12
requires PHP 8.5 or newer, so a host PHP older than that does not matter, because
the host PHP is never used by the site.

## First-time setup

From the project folder:

```bash
ddev start                  # builds and starts the containers
ddev composer install       # downloads Drupal, Drush, Charts and the dev tools
```

The first `composer install` is slow and large because Drupal core is installed
from its git source so the tests can run (see
[ADR 0006](adr/0006-drupal-core-from-source-for-tests.md)). It is cached after
that.

Then install Drupal from the exported configuration:

```bash
ddev exec php scripts/install-site.php --existing-config
```

This takes about five seconds. It uses the `minimal` install profile because
Drupal cannot install from configuration with the Standard profile (it has a
`hook_install()`). See [ADR 0004](adr/0004-configuration-management.md).
Running the script **without** `--existing-config` installs a bare Standard site
with none of this project's configuration. That is only for experiments.

The script creates the user `admin` with a **random password that is never
printed**. Either log in with a one-time link:

```bash
ddev dr user:login
```

or choose the password yourself by setting it before you install:

```bash
ODA_ADMIN_PASSWORD='something long and private' ddev exec php scripts/install-site.php --existing-config
```

The script refuses to run if the database already has tables, so it cannot
overwrite a working site by accident.

Optionally load the sample data (6 areas, 2 indicators, 120 real World Bank
observations):

```bash
ddev dr php:script ../scripts/seed-sample-data.php
```

It is safe to run again. It updates rows instead of duplicating them.

## Open the site

```bash
ddev describe     # shows the URL and ports
```

Pages to try after seeding: `/` (shows the proof-of-concept chart),
`/oda/poc/table`, `/oda/poc/chart`, `/oda/poc/chart-explorer`, `/blog`.

The public pages use Drupal 12's `default_admin` theme for now. A front-end
theme has not been chosen, and Drupal 12.0.1 core ships only `default_admin`,
`stark` and `starterkit_theme`. The login form under the charts is part of that
placeholder layout.

The step-by-step guide, with the expected result of each command, is in
[INSTALLATION.md](INSTALLATION.md). The commands below are the everyday ones.

**Do not run `ddev dr updb` on this project yet.** It stops at a requirements check
(`Missing text_with_summary field type`). Check for pending updates with
`ddev dr updatedb:status` instead. See [Troubleshooting](TROUBLESHOOTING.md).

## Why `dr` and not `drush`

Drupal 12 works with **Drush 15**, which is a thin layer over Drupal's own `dr`
console. There is no `drush` program. This project adds a DDEV command so you can
type:

```bash
ddev dr cache:rebuild
ddev dr config:export
ddev dr config:status
ddev dr php:script ../scripts/seed-sample-data.php   # paths are relative to web/
ddev dr watchdog:show
ddev dr list                                         # every available command
```

Details in [ADR 0005](adr/0005-tooling-choices.md).

## Everyday commands

| Task | Command |
|------|---------|
| Run all custom-module tests | `ddev phpunit` |
| Run one folder or file | `ddev phpunit web/modules/custom/oda_core/tests/src/Kernel` |
| Run one test method | `ddev phpunit --filter testUpsertIsIdempotent web/modules/custom/oda_core` |
| Check coding standards | `ddev phpcs` |
| Check types (PHPStan) | `ddev phpstan` |
| Preview World Bank data, nothing stored | `ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA` |
| Fix simple style problems | `ddev exec vendor/bin/phpcbf` |
| Export configuration | `ddev dr config:export` |
| See unexported changes | `ddev dr config:status` |
| Clear caches | `ddev dr cache:rebuild` |
| One-time admin login link | `ddev dr user:login` |
| Check dependencies for known vulnerabilities | `ddev composer audit` |
| Validate `composer.json` | `ddev composer validate --strict` |

### Tests

`ddev phpunit` runs Drupal core's PHPUnit setup (`web/core/phpunit.xml.dist`) with
the DDEV database and web server already filled in. Tests never call the live
World Bank API; they use saved files from
`web/modules/custom/oda_core/tests/fixtures/`.

Test types, in order of speed:

* **Unit:** plain PHP, no Drupal. Milliseconds.
* **Kernel:** a minimal Drupal with chosen modules and a real database. Most of
  our tests are here.
* **Functional:** a full site and web browser simulation. Slowest.

Kernel and Functional tests create temporary tables in the same database, with a
random prefix, and remove them afterwards. They never touch your site's tables.

### Configuration workflow

1. Change something in the admin interface (for example a View).
2. `ddev dr config:status` shows what changed.
3. `ddev dr config:export` writes it into `config/sync/`.
4. Review the files in Git before committing. Never edit them blindly.

To apply configuration someone else changed: `ddev dr config:import`.

Background in [ADR 0004](adr/0004-configuration-management.md).

## Coding standards

* Drupal and DrupalPractice rules, from `phpcs.xml.dist`. Run `ddev phpcs`.
* Type checking with PHPStan (it comes with `drupal/core-dev`, together with the
  Drupal, PHPUnit and deprecation extensions). Run `ddev phpstan`. It makes two
  passes:
  * the **code** (`src/` of `oda_core`, `oda_worldbank` and `oda_import`) at **level 9**, from
    `phpstan.neon.dist`;
  * the **tests** at **level 7**, from `phpstan.tests.neon.dist`. Drupal's test
    base classes return untyped services, which the strictest levels report on
    every line.

  There is no baseline file and no broad ignore. The one ignore is narrow and
  explained in the file (Drupal's `new static` in plugin `create()` methods; core
  ignores the same rule). Any argument is passed to PHPStan, for example
  `ddev phpstan analyse --level=5 web/modules/custom/oda_core/src`. Use PHPCS
  `phpcbf` with care: it removed a needed semicolon after a closure inside an
  arrow function once, and PHPCS did not notice that the file no longer parsed.
  Lint (`php -l`) or run the tests after using it.
* `declare(strict_types=1);` in every PHP file.
* Dependency injection. No `\Drupal::service()` inside classes that can receive
  services in their constructor.
* Comments explain **why**, in plain language. The code shows what.
* `.editorconfig` sets 2-space indentation and LF line endings. Most editors read
  it automatically.

## Security notes

* The admin password is never stored in the repository or printed.
* `web/sites/default/settings.php` contains the DDEV database settings through an
  include that DDEV generates. Do not commit any other credentials.
* The World Bank API needs no key. If a future provider does, keep it out of
  configuration (use an environment variable or the Key module).
* Update Status is not installed because it contacts drupal.org. Check
  dependencies with `ddev composer audit`.

## Before production

The settings a production site needs, and the limits of the GDP dashboard, are in
[Configuration](CONFIGURATION.md#production-settings) and
[Architecture](architecture.md#visitor-facing-world-bank-calls-the-gdp-dashboard).
The table below lists the warnings this development machine shows.

The site's status report (`dr php:eval` with `system.manager`, or
`/admin/reports/status` when logged in) shows four warnings on a development
machine. None is a bug in this project. Each is something to settle before going
live:

| Warning | Why it appears here | What to do in production |
|---------|--------------------|--------------------------|
| Configuration files: `settings.php` is not protected | DDEV keeps `settings.php` writable (`skip_permissions_hardening`). | Make `settings.php` read-only after deployment. |
| Transaction isolation level is `REPEATABLE-READ` | It is MariaDB's default. Drupal recommends `READ COMMITTED`. | Set `transaction_isolation = READ-COMMITTED` on the database server. This is a recommendation for bulk imports: the lighter level takes fewer locks while many rows are written. We have not measured it. |
| Chart.js is loaded from a CDN | The Charts default. | Install Chart.js locally (see `charts_chartjs/README.md`) and turn the CDN off. Planned for M4. |
| Update notifications are not enabled | The Update Status module is not installed on purpose, because it contacts drupal.org. | Keep relying on `composer audit`, or install Update Status on the production site if contacting drupal.org is acceptable. |

Also build with `composer install --no-dev --prefer-dist` (see
[ADR 0006](adr/0006-drupal-core-from-source-for-tests.md)), and review the
tooling risks in [ADR 0005](adr/0005-tooling-choices.md).

## Troubleshooting

This section covers the setup problems most often seen. The complete list, with
the observed errors and the fixes, is in [TROUBLESHOOTING.md](TROUBLESHOOTING.md).

**`ddev start` reports that the router did not start (port in use).**
DDEV's router wants host ports 80, 443 and one more. Another program (on this
development machine, a container or another local service can hold one). The web and
database containers still run. Find the web container's direct port:

```bash
docker port ddev-oda-platform-web 80/tcp
```

and open `http://127.0.0.1:<that port>/`. The port changes after each restart.
To fix it properly, free the port or change DDEV's router ports with
`ddev config global --router-http-port=... --router-https-port=...`. Those are
global settings that affect your other DDEV projects, so this project does not
change them.

**You edited a file and the container does not see it.**
This machine uses DDEV's Mutagen file sync. Changes sync a moment later. Force it
with `ddev mutagen sync`. New files in `.ddev/commands/web/` need `ddev restart`
(that is how `ddev phpstan` was added). Files written inside the container, such
as `ddev dr config:export`, reach your folder after the next sync too.

**`ddev dr oda:worldbank:preview` says the namespace has no commands.**
The module is not enabled. Run `ddev dr en oda_worldbank`. Relative `--file`
paths start in `web/`, because Drush changes into the Drupal root.

**`ddev drush` says command not found or does nothing.** Use `ddev dr`.

**A chart page is blank.** Check that the Charts patch is applied:
`ddev composer install` re-applies it. See
[ADR 0003](adr/0003-views-and-charts-for-visualization.md).

**Start over completely.** This deletes the local database:

```bash
ddev delete --omit-snapshot   # asks for confirmation; removes this project's containers and database
ddev start && ddev composer install
ddev exec php scripts/install-site.php --existing-config
ddev dr php:script ../scripts/seed-sample-data.php
```
