# Troubleshooting

Each entry gives the symptom, the cause that was observed or verified in this repository,
and the fix. Commands are labelled: **Host** runs in any terminal, **Project folder** runs
in the cloned repository, and **DDEV** commands run from the project folder.

Entries marked *observed* were reproduced during the documentation review. Entries marked
*known issue* describe a problem that is still open in the code.

## Contents

- [DDEV and Docker](#ddev-and-docker)
- [Composer](#composer)
- [Drupal, Drush and configuration](#drupal-drush-and-configuration)
- [Database](#database)
- [World Bank API and the GDP dashboard](#world-bank-api-and-the-gdp-dashboard)
- [Import queue](#import-queue)
- [Charts and Views](#charts-and-views)
- [Code-quality checks](#code-quality-checks)

## DDEV and Docker

### `ddev start` reports that the router did not start (port in use)

**Cause.** DDEV's router needs host ports 80, 443 and one more. Another program can hold one
of them. The web and database containers can still be running.

**Fix.** Find the web container's direct port, then open the site through it:

```bash
# Host
docker port ddev-oda-platform-web 80/tcp
```

Open `http://127.0.0.1:<port>/` with the port printed by that command. The port changes after a
restart. To fix it properly, stop the program that holds the port, or change the router ports for
all your DDEV projects with `ddev config global --router-http-port=<port> --router-https-port=<port>`.
Those settings are global, so they affect your other projects too.

### `docker info` says permission denied, or the Docker daemon is not running

**Cause.** Your user is not in the `docker` group, or the group change has not taken effect.

**Fix.** Add your user to the group, then sign out and back in:

```bash
# Host
sudo usermod -aG docker "$USER"
```

If `docker info` still fails, check that the daemon runs: `systemctl status docker`.

### A file change does not appear inside the container

**Cause.** The project uses DDEV's Mutagen file sync, which copies changes into the container with
a short delay.

**Fix.** Wait a moment, then check the sync state:

```bash
# Project folder
ddev mutagen status
```

Files you create under `.ddev/commands/web/` need a restart before DDEV picks them up: `ddev restart`.

### `ddev start` is slow on the first run

The first start downloads the DDEV images. This is normal and happens once per DDEV version.

## Composer

### `composer install` fails while cloning drupal/core

*Observed.* The install failed with:

```text
Failed to download drupal/core from source: Failed to clone https://github.com/drupal/core.git via https, ssh protocols
... RPC failed; curl 92 ...
git@github.com: Permission denied (publickey).
```

**Cause.** `composer.json` sets `"preferred-install": {"drupal/core": "source"}`, so Composer clones
Drupal core from GitHub instead of downloading a zip. The HTTPS clone can be cut off by an unstable
connection. The SSH fallback is denied when no SSH key is available to the DDEV containers.

**Fix.**

1. Retry on a stable network. Composer keeps the packages it has already downloaded, so a retry
   continues where it stopped:

   ```bash
   # Project folder
   ddev composer install
   ```

2. If the SSH fallback is the one that fails, load your SSH key into DDEV's agent, then retry:

   ```bash
   # Host
   ddev auth ssh
   ```

   `ddev auth ssh` asks for the password of your private key and gives it to the `ddev-ssh-agent`
   container. It does not store the key in the repository.

### `curl error 28` while downloading a package

*Observed.* A single download, such as `phpstan/phpstan`, ran past the time limit:

```text
curl error 28 while downloading https://codeload.github.com/... Operation timed out after 300000 milliseconds
```

**Fix.** Run `ddev composer install` again. Composer resumes from the packages it already has.

### `composer install` is slow

The first install is large because of the git source download. Later installs are quick. If you
change networks or DDEV projects, the cache may not be shared, and the first install is slow again.

### `composer audit` fails with no message

*Observed.* In the review environment, `composer audit` exited with status 1 and no message. With
`-vvv`, the output showed that the Drupal security advisories request succeeded, and that the
Packagist security advisories request was still pending when the command ended.

**Cause.** `composer audit` needs internet access to `packages.drupal.org` and `packagist.org`.
A slow or blocked connection makes it fail.

**Fix.** Check that the containers can reach the internet, then run it again with `-vvv` to see
which request fails:

```bash
# Project folder
ddev composer audit -vvv
```

### `composer validate --strict` reports a problem

Run `ddev composer validate --strict` and fix the reported file. The committed `composer.json`
validated successfully during the review.

## Drupal, Drush and configuration

### `ddev drush` says the command is not found, or does nothing

**Cause.** Drush 15 removed the `drush` program. This project provides `dr` instead.

**Fix.** Use `ddev dr` for every Drush command, for example `ddev dr cache:rebuild`.

### `ddev dr cex` or `ddev dr pml` says the command is not defined

**Cause.** Those aliases do not exist in Drush 15. *Observed.*

**Fix.** Use the full names: `ddev dr config:export`, and `ddev dr config:get core.extension module`
to list enabled modules. `ddev dr list` shows every command and its aliases.

### `ddev dr updb` stops with "Missing text_with_summary field type"

*Known issue, observed on a fresh install.*

```text
[error] Missing text_with_summary field type: The text_with_summary field type has been moved to a
contributed module. Add it with 'composer require drupal/text_with_summary' ...
[ERROR] Requirements check reports errors. Resolve them and run updatedb again.
```

**Cause.** `config/sync/field.storage.node.body.yml` and `config/sync/field.field.node.technical_article.body.yml`
use the `text_with_summary` field type. Drupal 12 moved that type out of core, but the project
does not require the contributed module. `updb` runs this requirements check before it does
anything, so it fails even when no update is pending.

**What to do now.**

- Check for pending updates with `ddev dr updatedb:status`. It reports `No database updates required.`
  on a fresh install, so you do not need `updb` for a new site.
- Do not add the contributed module to fix this without a decision from the project owner. Adding a
  dependency changes the project, so it needs review.

### `ddev dr config:status` lists differences after a fresh install

**Cause.** The database has changes that are not in `config/sync/`. Examples:

- Enabling the GDP dashboard (`ddev dr en oda_gdp_dashboard`) adds the module to the database only.
- Changes made in the admin interface, such as editing a View, are not exported until you run
  `ddev dr config:export`.

**Fix.** Decide whether the change belongs in the project:

- If it is a local experiment, leave it. It does not affect other developers.
- If it belongs in the project, check `ddev dr config:status`, review the file changes with Git, then
  export with `ddev dr config:export`. Ask the project owner before committing configuration changes.
- To discard a local change instead, import the exported configuration with `ddev dr config:import`.
  It overwrites your local configuration with the repository's version.

### `ddev dr config:import` says there are changes to import

Read the list first with `ddev dr config:status`, and decide as in the entry above.

### "Site installed" fails: the database already contains tables

**Cause.** `scripts/install-site.php` refuses to run on a database that already has tables. This is
deliberate, so that the installer never overwrites a site.

See [Start again from an empty database](#start-again-from-an-empty-database).

### Start again from an empty database

This deletes the local database and all local content. Use it only on your own development machine,
and only when the content is not needed.

```bash
# Project folder
ddev delete --omit-snapshot
ddev start
ddev composer install
ddev exec php scripts/install-site.php --existing-config
```

`ddev delete` asks for confirmation. It removes this project's containers and database. It does not
change the repository.

Do not use `ddev dr sql:drop` on a database you care about. It drops every table, and there is no undo.

### `ddev dr user:login` prints a link that does not work

Links are valid for one use. Run `ddev dr user:login` again to get a new one. If the site URL changed,
run `ddev describe` and use the URL in its first line.

## Database

### The site cannot connect to the database

**Fix.** Check that the database container is running and healthy:

```bash
# Project folder
ddev describe
```

The `db` row should show `OK` with MariaDB 11.8. If it does not, run `ddev restart`.

### A query returns unexpected counts after a re-run of the seed script

The seed script updates existing rows and creates no duplicates. A higher count means rows were added
by something else, such as an import or a manual change. Check with:

```bash
# Project folder
ddev dr sql:query "SELECT COUNT(*) FROM oda_observation"
```

After a fresh install and one run of the seed script, the count is `120`. This was checked during the review.

## World Bank API and the GDP dashboard

### The GDP dashboard says "The World Bank service is temporarily unavailable"

**Cause.** The dashboard could not get a valid answer from `https://api.worldbank.org/v2`, within 20 seconds
per request. The error is logged to the `oda_gdp_dashboard` channel.

**Fix.** Read the logged error:

```bash
# Project folder
ddev dr watchdog:show --type=oda_gdp_dashboard
```

Check that the containers can reach the internet. Then reload the page. A successful answer is cached,
so a later visit may succeed even if the API is briefly slow.

### A live World Bank request takes a minute or more

*Observed.* Live requests took 15 to 67 seconds during the review. The client allows 10 seconds to connect
and 90 seconds for the whole request (`oda_worldbank`), and the dashboard allows 20 seconds per request.
A slow answer can therefore fail on the dashboard while the preview command succeeds.

**Fix.** Try a smaller request first, for example one indicator, one country and one record:

```bash
# Project folder
ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA --date=2023 --per-page=1 --live
```

### The dashboard shows "No data" for some years

The World Bank has no value for those years. The dashboard shows the gap as "No data". This is the source's
answer, not an error.

### `oda:worldbank:preview` says the namespace has no commands

**Cause.** The `oda_worldbank` module is not enabled.

**Fix.**

```bash
# Project folder
ddev dr en oda_worldbank
```

## Import queue

### The import queue has items, but nothing is imported

Check the queue first:

```bash
# Project folder
ddev dr queue:list
```

The queue named `oda_import_observations` shows its number of items. Items are processed by cron. Run
cron by hand with:

```bash
# Project folder
ddev dr system:cron
```

Then check the log for `oda_import`:

```bash
# Project folder
ddev dr watchdog:show --type=oda_import
```

### The queue is empty and no import ever runs

This is expected. Nothing in the repository queues an import yet. Scheduling and the console command
that starts an import are not built. See [Architecture](architecture.md) for the current state.

### An import run stays open after a crash

Runs left behind by a crash are closed by `RunSweeper`. The sweep runs when a plan with the same work is
queued again. It does not run on a schedule yet. See [Architecture](architecture.md).

## Charts and Views

### `/oda/poc/chart` loads, but no chart is drawn

**Cause.** The Charts module needs a one-line patch for Drupal 12.0.1. Composer applies it automatically
from `patches.lock.json`. Chart.js also loads from a public CDN (`cdn: true` in `config/sync/charts.settings.yml`).

**Fix.**

1. Check that the patch is recorded. The `patches/` folder and `patches.lock.json` must be committed.
2. Run `ddev composer install` again.
3. Allow the browser to reach the CDN. Chart.js does not load without it.
4. Clear caches: `ddev dr cache:rebuild`.

See [ADR 0003](adr/0003-views-and-charts-for-visualization.md).

### The table or chart page is empty

Check whether the database has observations:

```bash
# Project folder
ddev dr sql:query "SELECT COUNT(*) FROM oda_observation"
```

A zero count means you have not loaded data. Run `ddev dr php:script ../scripts/seed-sample-data.php`.

### A page number beyond the last page returns "Not found"

This is intentional. A page number above one million is answered as not found, to avoid a Views pager
issue in Drupal core. See `PageNumberGuard` in `web/modules/custom/oda_core/src/EventSubscriber/`.

## Code-quality checks

### `ddev phpcs` reports errors or warnings

*Observed.* On the current `main` branch, PHPCS reports one error and two warnings, all in the
`oda_gdp_dashboard` module:

- `GdpDashboardController.php`, line 21: missing function doc comment.
- `GdpDashboardBlock.php`, lines 25 and 27: `\Drupal` calls should be replaced by dependency injection.

The other custom modules pass. Fix the reported lines by hand. The automatic fixer,
`ddev exec vendor/bin/phpcbf`, can change code in ways that break the file. Run the tests or
`php -l` after using it.

### `ddev phpstan` reports errors

PHPStan analyses `oda_core`, `oda_worldbank` and `oda_import` (the `src` folders) at level 9, and the
tests at level 7. It does not analyse `oda_gdp_dashboard`. Both passes were clean during the review.

### PHP syntax error after a change

```bash
# Project folder
ddev exec php -l web/modules/custom/<module>/src/<File>.php
```

Fix the reported line. `php -l` checks syntax only; run `ddev phpunit` for behaviour.

## Still stuck?

Open an issue in the repository (see [Contributing](CONTRIBUTING.md)). Include the output of
`ddev describe`, the exact command, and the full error text. Remove passwords, login links and
email addresses before you paste anything.
