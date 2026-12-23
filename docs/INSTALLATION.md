# Installation

This guide sets up a complete local development site for the Open Data Analysis
Platform on a new computer. It is written for a developer who has never worked on the
project and does not have the original developer's database or environment.

Every command is labelled with where it runs:

- **Host** means your normal terminal, in any folder.
- **Project folder** means your terminal, inside the cloned repository.
- **DDEV** commands are run from the project folder. DDEV runs them inside its containers.

## What you will have at the end

- A Drupal 12.0.1 site on PHP 8.5 and MariaDB 11.8, running in DDEV containers.
- The project configuration (from `config/sync/`) installed as the site configuration.
- Optionally, 120 sample World Bank observations, loaded from a file in the repository.
- Working proof-of-concept pages for tables and charts, and the GDP dashboard once you
  enable its module (see [step 9](#9-enable-the-gdp-dashboard-optional)).

For what the site does and what is still being built, read the
[README](../README.md) and [Architecture](architecture.md).

> **Access.** The repository is hosted on GitHub at
> `https://github.com/abubakar2119/Drupal-Open-Data-Analysis-Platform`. It is currently
> private, so you need collaborator access before the clone step will work.

> **What was verified.** The DDEV, Composer, install, configuration, seed, route, test and
> World Bank preview steps were run from a clean clone of the repository, in a separate DDEV
> project with its own database. Steps 2.1 to 2.3 (installing Git, Docker and DDEV on a new
> machine) follow the official instructions linked there, and were not repeated on a clean
> machine. The Composer step in that clean clone reused a copy of `vendor/`, so the fresh
> download of Drupal core from git is the part that was not reproduced end to end.

## 1. System requirements

| Requirement | Version used by the project | Source |
|-------------|-----------------------------|--------|
| Ubuntu | 26.04 LTS (the procedure was checked on 26.04.1) | Host OS |
| Git | Any recent version (2.53.0 was used for checking) | Host |
| Docker | Docker Engine or Docker Desktop, 29.x (29.10.1 was used for checking) | Host |
| DDEV | 1.25.6. The `drupal12` project type needs a recent DDEV | Host |
| Disk space | Measured on the review machine: the DDEV web image was 1.88 GB and the database image 919 MB. The project folder with `vendor/` and Drupal core was about 0.6 GB. Plan for at least 10 GB free; this is a recommendation, not a tested minimum. | Host and DDEV |
| Memory and CPU | Not measured as a minimum. The review machine had 14 GB of RAM and 8 CPU threads, and the site ran without problems. | Host |
| PHP, Composer, MariaDB, Node.js | **Not needed on the host.** The containers provide PHP 8.5.x, Composer 2, MariaDB 11.8 and Node.js 24 | DDEV containers |

Check the PHP version the project requires in `composer.json` (the `require` section) and in
`.ddev/config.yaml` (`php_version: "8.5"`, `database: mariadb 11.8`, `nodejs_version: "24"`).

## 2. Install the prerequisites on the host

Run these from any folder on the host.

### 2.1 Git

```bash
sudo apt update
sudo apt install -y git
git --version
```

Expected: a line such as `git version 2.53.0`.

### 2.2 Docker

Install **Docker Engine** using the official instructions for Ubuntu:
<https://docs.docker.com/engine/install/ubuntu/>. Docker Desktop for Linux also works.

After installing, let your user run Docker without `sudo`, then sign out and sign back in
(or restart the computer) so the group change takes effect:

```bash
sudo usermod -aG docker "$USER"
```

Verify:

```bash
docker --version
docker info
```

Expected: `docker info` prints server details and does not print an error such as
`permission denied` or `Cannot connect to the Docker daemon`.

### 2.3 DDEV

Install DDEV using the official instructions:
<https://docs.ddev.com/en/stable/users/quickstart/>. The project was checked with
**DDEV v1.25.6**. Any older DDEV may not support the `drupal12` project type.

Verify:

```bash
ddev version
```

Expected: a table whose `DDEV version` row shows `v1.25.6` or newer.

### 2.4 Composer (optional on the host)

Composer runs inside DDEV, so you do not need it on the host. Install it only if you want
to inspect the project without starting DDEV:

```bash
composer --version
```

## 3. Clone the repository

Host, in the folder where you keep your projects:

```bash
git clone https://github.com/abubakar2119/Drupal-Open-Data-Analysis-Platform.git
cd Drupal-Open-Data-Analysis-Platform
git status
```

Expected: `git status` reports `nothing to commit, working tree clean` on the `main` branch.

The directory name does not matter to DDEV. The DDEV project name is set in
`.ddev/config.yaml` as `name: oda-platform`, and the site URL is built from that name:
`https://oda-platform.ddev.site`. Check first that no other DDEV project already uses the
same name:

```bash
ddev list
```

If another project already uses `oda-platform`, stop it with `ddev stop <name>` first, or
change `name:` in `.ddev/config.yaml` on your own copy (do not commit that change).

## 4. Start DDEV

Project folder:

```bash
ddev start
ddev describe
```

Expected: `ddev start` ends with `Successfully started oda-platform` and a line such as
`Your project can be reached at https://oda-platform.ddev.site`. `ddev describe` lists the
`web` service (PHP 8.5, Docroot `web`) and the `db` service (MariaDB 11.8) as `OK`.

The first start downloads the container images and can take several minutes.

### Notes on the DDEV configuration

`.ddev/config.yaml` defines the project. These values matter:

| Setting | Value | Meaning |
|---------|-------|---------|
| `type` | `drupal12` | DDEV's Drupal 12 project type |
| `docroot` | `web` | Drupal's web root |
| `php_version` | `"8.5"` | PHP used inside the web container |
| `database` | `mariadb`, `11.8` | Database engine and version |
| `composer_version` | `"2"` | Composer 2 in the container |
| `nodejs_version` | `"24"` | Node.js in the container |
| `webserver_type` | `nginx-fpm` | Web server |

The file is committed. Do not change it for your own machine unless you need to. Local
settings belong in your global DDEV configuration (`ddev config global`).

## 5. Install the Composer dependencies

Project folder:

```bash
ddev composer install
```

Use `composer install`, not `composer update`. `install` reads `composer.lock` and
installs exactly the versions recorded there, so every developer gets the same code.
`update` looks for newer versions and rewrites the lock file, which changes the project's
dependencies. Only use `update` on purpose, when you are deliberately upgrading.

The command installs Drupal core, Drush 15, the Charts module and the development tools
(PHPUnit, PHPCS, PHPStan). Drupal core is installed from its git source so that the test
classes are present (see [ADR 0006](adr/0006-drupal-core-from-source-for-tests.md)). The
first run is therefore large and can be slow. Composer then caches the packages.

Expected: the command finishes with no error and exit code 0.

If it fails while cloning Drupal core, see [Troubleshooting](TROUBLESHOOTING.md#composer-install-fails-while-cloning-drupalcore).

## 6. Install Drupal from the exported configuration

Project folder:

```bash
ddev exec php scripts/install-site.php --existing-config
```

This creates the database tables and installs the site from `config/sync/`, the exported
configuration in the repository. It does **not** use the Standard install profile. The
project's configuration is built on the `minimal` profile, and Drupal cannot install from
configuration with a profile that has a `hook_install()`. The script reads the profile name
from `config/sync/core.extension.yml`.

Expected: `Site installed from config/sync.` and `Get a login link with: ddev exec dr user:login`.
It takes about five seconds.

The script refuses to run when the database already contains tables. To start again,
see [Troubleshooting](TROUBLESHOOTING.md#start-again-from-an-empty-database).

Do **not** run the same script without `--existing-config`. That installs a bare Standard
site with none of this project's configuration.

## 7. Check the installation

Project folder:

```bash
ddev dr status
ddev dr config:status
ddev dr updatedb:status
```

| Command | Expected result |
|---------|-----------------|
| `ddev dr status` | A table with `Drupal version : 12.0.1` and the site URL. |
| `ddev dr config:status` | `No differences between DB and sync directory.` |
| `ddev dr updatedb:status` | `No database updates required.` |

`ddev dr` runs Drush 15. This project does not have a `drush` command; always use `ddev dr`.

Do **not** run `ddev dr updb` on this project yet. It stops at a requirements check:
`Missing text_with_summary field type`. See
[Troubleshooting](TROUBLESHOOTING.md#ddev-dr-updb-stops-with-missing-text_with_summary-field-type).
`updatedb:status` is the correct check, and a fresh install needs no database update.

## 8. Log in as an administrator

The installer creates the user `admin` with a random password that is never printed.
Do not look for it in the repository, and do not write passwords into documentation or
commit messages.

Project folder:

```bash
ddev dr user:login
```

The command prints a one-time login link. Open it in your browser. The link is valid for
one use, and it is printed to your terminal only. Do not paste it into an issue, a commit
or a chat.

### Set your own administrator password (optional)

Set the password before installing, so that the installer uses it:

```bash
read -r -s -p "Admin password: " ODA_ADMIN_PASSWORD && echo
export ODA_ADMIN_PASSWORD
ddev exec php scripts/install-site.php --existing-config
unset ODA_ADMIN_PASSWORD
```

The `read -s` form keeps the password out of your shell history and off the screen.
This only applies when the installer runs. It does not change the password of an
existing site.

### Create another administrator

Project folder. Use `read -s` as above so the password is not typed in plain text:

```bash
read -r -s -p "New password: " NEW_PASS && echo
ddev dr user:create reviewer --mail='reviewer@example.com' --password="$NEW_PASS"
ddev dr user:role:add administrator reviewer
unset NEW_PASS
```

Replace `reviewer` and the email address with your own values. The role name
`administrator` is the one defined in `config/sync/user.role.administrator.yml`.

### Recover access

If you lose the admin password, run `ddev dr user:login` again to get a new one-time link.

## 9. Enable the GDP dashboard (optional)

The GDP dashboard is a code module in the repository, `web/modules/custom/oda_gdp_dashboard`.
**It is not enabled in the exported configuration**, so a fresh install from `config/sync/`
does not have it. Enable it on your local site:

```bash
ddev dr en oda_gdp_dashboard
```

Expected: the command lists `ODA GDP Dashboard (oda_gdp_dashboard)` and exits with 0.

Then open `https://oda-platform.ddev.site/oda/gdp-dashboard`. The dashboard is open to
anonymous visitors (`access content`). It shows GDP or population by year for one country.

Two things to know:

- **The dashboard calls the World Bank API from your browser request.** On a cache miss, the
  page makes live requests to `https://api.worldbank.org/v2`. Your computer needs internet
  access for the dashboard to show data. See
  [Architecture: visitor-facing World Bank calls](architecture.md#visitor-facing-world-bank-calls-the-gdp-dashboard).
- Enabling the module changes your local database only. It does not change the exported
  configuration, so `ddev dr config:status` will show a difference. Do not run
  `ddev dr config:export` to record it unless the project owner asks for that change.

To disable it again:

```bash
ddev dr pmu oda_gdp_dashboard
```

## 10. Load the sample data (optional)

```bash
ddev dr php:script ../scripts/seed-sample-data.php
```

The path starts with `../` because `dr php:script` resolves paths from `web/`.

Expected: `Processed 120 observations. The site now holds 6 areas, 2 indicators and 120 observations.`

The script is a development helper that reads `web/modules/custom/oda_core/tests/fixtures/worldbank-sample.json`.
It needs no internet access. Running it again updates the same rows and creates no duplicates.
It is **not** an import from the World Bank API.

## 11. Import World Bank data

There is **no command that imports World Bank data into the database yet.** The import
pipeline (`oda_import`) has the planner, the queue and the worker, but the parts that
start an import on a schedule, and the console command to queue one, are not built.
See the [Roadmap](../README.md).

What you can run today:

| Goal | Command | Stores data? |
|------|---------|--------------|
| See the request address only, without sending it | `ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA --date=2020:2022` | No |
| Send one real request and show the result | `ddev dr oda:worldbank:preview --indicators=SP.POP.TOTL --areas=BRA --date=2023 --per-page=1 --live` | No |
| Load the saved sample data | `ddev dr php:script ../scripts/seed-sample-data.php` (step 10) | Yes, sample only |

The live preview was checked during this documentation work. It returned HTTP 200 in about
15 seconds, with one record (population of Brazil, 2023, 211,140,729), and reported that
nothing was stored. A live request can take between 15 and 67 seconds. For the full option
list and the limitations, see [World Bank provider](world-bank-provider.md).

## 12. Verify the installation

Work through this checklist. Each line has the command or URL, and the expected result.

- [ ] **Site loads.** Open `https://oda-platform.ddev.site/`. The home page shows the Open
      Data Analysis Platform heading.
- [ ] **Database connects.** `ddev dr status` shows the Drupal version and the site URL
      without errors.
- [ ] **Configuration matches.** `ddev dr config:status` reports `No differences`
      (or only the GDP dashboard, if you completed step 9).
- [ ] **Required modules are enabled.** `ddev dr config:get core.extension module` lists
      `oda_core`, `oda_import`, `oda_worldbank`, `views`, `charts` and `charts_chartjs`.
- [ ] **Custom routes respond.** `https://oda-platform.ddev.site/oda/poc/table` returns the
      table page, and `/oda/poc/chart` returns the chart page. Both show the sample data
      once step 10 is done. `/blog` returns the blog listing.
- [ ] **World Bank integration works.** The live preview command in step 11 prints `HTTP 200`.
- [ ] **Data is stored.** After step 10, `ddev dr sql:query "SELECT COUNT(*) FROM oda_observation"` prints `120`.
- [ ] **Charts display.** `/oda/poc/chart` draws lines. Chart.js loads from a CDN, so
      this needs internet access.
- [ ] **Permissions work.** Open `/oda/poc/table` in a private browser window (anonymous).
      It shows the data, because the anonymous role in `config/sync/user.role.anonymous.yml`
      has `view oda data`. Log in as the admin and open `/admin/people` to confirm the
      administrative pages need an account.
- [ ] **Tests pass.** `ddev phpunit` ends with `OK`. See [Testing](TESTING.md).

## Next steps

- [Development setup](development-setup.md): the everyday workflow, cache and configuration commands.
- [Configuration](CONFIGURATION.md): settings, environment variables and configuration sync.
- [Testing](TESTING.md): the test suites and code-quality checks.
- [Troubleshooting](TROUBLESHOOTING.md): common problems and their fixes.
- [Contributing](CONTRIBUTING.md): how to make and submit a change.

## 13. Open the website

Once the site is installed, these addresses work for an anonymous visitor (no sign-in needed):

| Page | Address | Notes |
|------|---------|-------|
| Homepage (proof-of-concept chart) | `https://oda-platform.ddev.site/` | The site's front page is `/oda/poc/chart` |
| Data table | `https://oda-platform.ddev.site/oda/poc/table` | 25 rows per page |
| Chart explorer | `https://oda-platform.ddev.site/oda/poc/chart-explorer` | Choose an indicator and areas, then **Show** |
| GDP dashboard | `https://oda-platform.ddev.site/oda/gdp-dashboard` | Needs `ddev dr en oda_gdp_dashboard` (step 9) |
| Technical articles | `https://oda-platform.ddev.site/blog` | No articles are loaded by the project |
| Sign-in | `https://oda-platform.ddev.site/user/login` | Use `ddev dr user:login` for a one-time link |

For a guided walk through each page, see the [User guide](USER-GUIDE.md). For a short
list to tick through, see the [Quick testing checklist](QUICK-TESTING.md).

## 14. Common installation errors

Each entry names the symptom. The full explanation and fix is in [Troubleshooting](TROUBLESHOOTING.md).

| Symptom | Where to look |
|---------|---------------|
| `ddev start` says the router did not start (port in use) | [Troubleshooting: DDEV and Docker](TROUBLESHOOTING.md#ddev-and-docker) |
| `docker info` reports permission denied | [Troubleshooting: DDEV and Docker](TROUBLESHOOTING.md#docker-info-says-permission-denied-or-the-docker-daemon-is-not-running) |
| `composer install` fails while cloning drupal/core | [Troubleshooting: Composer](TROUBLESHOOTING.md#composer-install-fails-while-cloning-drupalcore) |
| `install-site.php` refuses to run because the database has tables | [Troubleshooting: Start again from an empty database](TROUBLESHOOTING.md#start-again-from-an-empty-database) |
| `ddev dr updb` stops with *Missing text_with_summary field type* | [Troubleshooting: Drupal and configuration](TROUBLESHOOTING.md#ddev-dr-updb-stops-with-missing-text_with_summary-field-type) |
| `ddev drush` does nothing or is not found | Use `ddev dr` instead. See [Troubleshooting](TROUBLESHOOTING.md#ddev-drush-says-the-command-is-not-found-or-does-nothing). |
