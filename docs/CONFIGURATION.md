# Configuration

This page lists every setting a developer is likely to need: the Drupal settings files,
environment variables, the exported site configuration, and the numbers that control the
import and the World Bank requests. It also says what is **not** in the repository on purpose.

No secrets are stored in the repository. The database connection, the hash salt and the
admin password are created per site, on your machine.

## Where configuration lives

| Layer | Location | Committed? | Purpose |
|-------|----------|------------|---------|
| Site settings | `web/sites/default/settings.php` | Yes | Drupal's main settings file. Loads DDEV's settings. |
| DDEV settings | `web/sites/default/settings.ddev.php` | No (generated, ignored) | Database connection and per-project values, created by DDEV |
| Local overrides | `web/sites/default/settings.local.php` | No (ignored) | Your own overrides. Not loaded by default. See below. |
| Services overrides | `web/sites/default/services.local.yml` | No (ignored) | Your own service settings |
| Exported site configuration | `config/sync/` | Yes | Everything you configure in the admin interface: content types, Views, roles, permissions, module list |
| Project code settings | `web/modules/custom/*/*.services.yml`, constants in PHP classes | Yes | Numbers and services that belong to the code |
| DDEV project | `.ddev/config.yaml` and `.ddev/commands/web/` | Yes | Containers, PHP and database versions, developer commands |

## Drupal settings files

### `web/sites/default/settings.php`

This is the committed settings file. The settings that matter for development:

| Setting | Value in the repository | Meaning |
|---------|-------------------------|---------|
| `$settings['config_sync_directory']` | `'../config/sync'` | Where configuration is exported to and imported from. The path is relative to the Drupal root (`web/`). |
| `$settings['hash_salt']` | `''` (empty) | Used for one-time links and tokens. **The committed value is empty on purpose.** DDEV generates a real salt in `settings.ddev.php`. A production site must set its own salt (see below). |
| `$settings['update_free_access']` | `FALSE` | Keeps `update.php` behind login. |
| `$settings['container_yamls']` | `$app_root . '/' . $site_path . '/services.yml'` | Loads the service definitions for the site. |
| `$settings['entity_update_batch_size']` | `50` | Batch size for entity updates. |
| `$settings['entity_update_backup']` | `TRUE` | Back up entity data before an entity update. |
| `$databases` | `[]` (empty) | The connection is provided by DDEV in `settings.ddev.php`. |

The file includes DDEV's settings only when the `IS_DDEV_PROJECT` environment variable is `true`:

```php
if (getenv('IS_DDEV_PROJECT') == 'true' && file_exists(__DIR__ . '/settings.ddev.php')) {
  include __DIR__ . '/settings.ddev.php';
}
```

### `settings.local.php` (your overrides)

The repository ignores `web/sites/*/settings.local.php`, so a file with that name is never committed.
The committed template is `web/sites/example.settings.local.php`. To use it:

```bash
# Project folder
cp web/sites/example.settings.local.php web/sites/default/settings.local.php
```

The include that loads it is **commented out** in `settings.php`. Enable it locally by uncommenting
the block that begins `# if (file_exists($app_root . '/' . $site_path . '/settings.local.php')) {`.
Do not commit that change. Keep the change in a local stash, or re-apply it after each pull.

### `web/sites/development.services.yml` and `default.services.yml`

`development.services.yml` is Drupal's template for development settings, such as disabling caches.
It is **not loaded** by this project. To use it, add it to `$settings['container_yamls']` in your
`settings.local.php`. `default.services.yml` is Drupal's standard file and should not be edited.

## Environment variables

| Variable | Set by | Used for | Notes |
|----------|--------|----------|-------|
| `IS_DDEV_PROJECT` | DDEV, automatically | Loads `settings.ddev.php` | Do not set it yourself |
| `ODA_ADMIN_PASSWORD` | You, before the installer runs | Sets the admin password during `install-site.php` | Optional. If it is not set, the installer generates a random password and never prints it. Use `read -s` so it stays out of your shell history (see [Installation](INSTALLATION.md#set-your-own-administrator-password-optional)). |
| `SIMPLETEST_BASE_URL` | `ddev phpunit` (default `http://localhost`) | Base URL for browser-based tests | Override only for a custom test setup |
| `SIMPLETEST_DB` | `ddev phpunit` (default `mysql://db:db@db/db`) | Database for Kernel and Functional tests | The default is DDEV's own development database user. It is not a production credential. Override it only in a custom test setup. |
| `BROWSERTEST_OUTPUT_DIRECTORY` | `ddev phpunit` | Where browser-test output goes | Default `/var/www/html/web/sites/simpletest/browser_output` |

Set a variable for one command only, without saving it:

```bash
# Project folder
SIMPLETEST_DB='mysql://user:pass@host/db' ddev phpunit
```

Do not write real credentials into `.ddev/config.yaml`, the committed scripts, or any file in the repository.

## Exported site configuration (`config/sync/`)

The repository holds the site's configuration. Installing with `--existing-config` makes the site match it.

| Item | Where |
|------|-------|
| Enabled modules | `config/sync/core.extension.yml`. The ODA modules listed there are `oda_core`, `oda_import` and `oda_worldbank`. `oda_gdp_dashboard` is not listed. |
| Views for the proof of concept | `views.view.oda_poc_table.yml`, `views.view.oda_poc_chart.yml`, `views.view.technical_blog.yml` |
| Charts settings | `config/sync/charts.settings.yml` (Chart.js from CDN: `cdn: true`) |
| Automated cron | `config/sync/automated_cron.settings.yml`: `interval: 10800` (3 hours) |
| Roles and permissions | `user.role.*.yml`. The anonymous role has `view oda data`. |
| Content types | `node.technical_article` (the blog) |

### The dev database is not the same as `config/sync/`

The repository does not change when a developer edits the site in the admin interface. Check for
differences with:

```bash
# Project folder
ddev dr config:status
```

Known difference: the `oda_gdp_dashboard` module is enabled on the development site
(`ddev dr en oda_gdp_dashboard`) but is not in `config/sync/core.extension.yml`.

Workflow for a configuration change:

1. Make the change in the admin interface, or with `ddev dr` commands.
2. Run `ddev dr config:status` to see the differences.
3. Export with `ddev dr config:export`, then review the files with `git diff`.
4. Commit the reviewed files. Ask the project owner before you commit configuration changes that
   affect the whole site.

To apply the repository's configuration to your database:

```bash
# Project folder
ddev dr config:import
```

This overwrites your database configuration with the repository's version.

## Numbers that control the import and the API

These values are in code. To change one, edit the file, then run the tests.

| Value | Where | Current | Meaning |
|-------|-------|---------|---------|
| Retry attempts | `oda_import.services.yml`, argument 1 of `oda_import.retry_policy` | `4` | Attempts in all. `1` means no retry. |
| First retry wait | same, argument 2 | `60` seconds | The wait after the first failure. It doubles each time, half of it random. |
| Longest wait | same, argument 3 | `3600` seconds | The cap on the wait. |
| Stale run limit | `oda_import.services.yml`, `oda_import.run_sweeper`, argument 4 | `86400` seconds | How long a run may sit still before it is treated as abandoned. |
| Queue time for cron | `ObservationImportWorker.php`, `#[QueueWorker]` `cron: ['time' => 300]` | `300` seconds | Time cron may spend on the import queue per run. |
| World Bank connect timeout | `oda_worldbank/src/WorldBank/Client.php`, `CONNECT_TIMEOUT` | `10.0` seconds | |
| World Bank request timeout | same, `TIMEOUT` | `90.0` seconds | Whole request |
| World Bank body limit | same, `MAX_BODY_BYTES` | `25 MiB` | Checked after download |
| Dashboard request timeout | `oda_gdp_dashboard/src/WorldBankGdpClient.php` | `20` seconds per request | Not the same as the provider's limits |
| Dashboard country cache | same, `getCountries()` | `86400` seconds (24 hours) | |
| Dashboard indicator cache | same, `getIndicator()` | `3600` seconds (1 hour) | |
| Largest page number | `oda_core/src/EventSubscriber/PageNumberGuard.php`, `MAX_PAGE` | `1000000` | Larger page numbers are answered as not found |
| Automated cron interval | `config/sync/automated_cron.settings.yml` | `10800` seconds | |

## Production settings

The development settings above are not suitable for a public site. Before you deploy:

- Set a real `$settings['hash_salt']`, stored outside the repository, for example in a file that the
  web server reads from an environment variable.
- Make `settings.php` read-only after deployment.
- Set `transaction_isolation = READ-COMMITTED` on the database server (see
  [Development setup](development-setup.md#before-production)).
- Decide how the Chart.js library is served. It currently loads from a CDN.
- Decide whether to install the Update Status module. It is not installed, because it contacts drupal.org.
- Build with `composer install --no-dev --prefer-dist`.

## What is never stored in the repository

- Passwords, API keys and tokens. The World Bank API needs no key.
- Database credentials. DDEV provides them in `settings.ddev.php`.
- The admin password and one-time login links.
- Private keys or SSH information.
- Local file paths and personal email addresses.
- Database dumps (`*.sql`, `*.sqlite` are ignored) and private files (`/private/` is ignored).

If you find a secret in the repository, do not copy it into an issue or a pull request. Follow the
steps in [SECURITY.md](../SECURITY.md).
