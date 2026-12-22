# Contributing

Thank you for looking at this project. This page explains how to set up, make a change, check it,
and submit it. The short version is at the root in [CONTRIBUTING.md](../CONTRIBUTING.md).

Please also read the [Code of Conduct](../CODE_OF_CONDUCT.md). To report a security problem, follow
[SECURITY.md](../SECURITY.md), not a public issue.

## Before you start

1. **Set up the project** with [Installation](INSTALLATION.md). Make sure `ddev phpunit` passes on
   the unchanged code before you change anything, so you know the baseline.
2. **Read the decisions that affect your change.** The [Architecture decision records](adr/README.md)
   explain why the code is the way it is. Several are still proposed and waiting for the owner
   (ADR 0010 to 0013 at the time of writing).
3. **Ask before large or structural changes.** Check with the project owner before you:
   - change the database schema (adding fields, changing unique keys);
   - change the provider contract in `oda_core` (`DataProviderInterface`, the request and result objects);
   - add a dependency, or upgrade Drupal or a contributed module;
   - change the license, or add a file that claims a licence.

   These changes need an owner decision, so a pull request that makes them without asking may not be merged.

## Project rules

These rules come from the existing code and documentation. Follow them unless the owner agrees otherwise.

- **Provider code stays in its provider module.** `oda_core` and `oda_import` must not name a
  specific provider. A test enforces this in `oda_core`.
- **`oda_worldbank` writes nothing.** It builds, sends, checks and converts requests. A test
  enforces this.
- **The importer is the only code that writes observations** (`oda_import`, through
  `upsertMultiple()`). Do not write observations from a visitor's request.
- **Use dependency injection.** Do not call `\Drupal::service()` inside a class that can receive
  the service through its constructor.
- **Every PHP file starts with `declare(strict_types=1);`.**
- **Comments explain why, not what.**
- **Do not commit secrets, credentials, login links or personal data.** See
  [Configuration](CONFIGURATION.md#what-is-never-stored-in-the-repository).
- **Do not commit database dumps.** `*.sql` and `*.sqlite` are ignored. Keep them out of Git.
- **Exported configuration is reviewed, not edited by hand.** Export with `ddev dr config:export`, then
  read the diff.

## Workflow

### 1. Fork and clone

The repository is currently private. If you have collaborator access, clone it directly. Once it is
public, fork it on GitHub and clone your fork. In either case, add the upstream repository as a remote
so that you can fetch new changes:

```bash
# Host
git clone https://github.com/abubakar2119/Drupal-Open-Data-Analysis-Platform.git
cd Drupal-Open-Data-Analysis-Platform
git remote -v
```

With a fork, use your fork's URL for `clone` and keep the original as `upstream`:

```bash
# Host
git remote add upstream https://github.com/abubakar2119/Drupal-Open-Data-Analysis-Platform.git
git fetch upstream
```

### 2. Create a branch

Use a short, descriptive name. The repository does not define a naming scheme yet.

```bash
# Project folder
git checkout -b short-description-of-the-change
```

### 3. Make the change

Keep one logical change per branch. Keep the change to the files it needs. Keep the existing code's
style: Drupal coding standards, strict types, dependency injection.

Add or update a test for each behaviour you change. Tests use saved fixtures, never the live World Bank API.

### 4. Run the checks

```bash
# Project folder
ddev phpunit
ddev phpcs
ddev phpstan
ddev composer validate --strict
```

For what each check covers, and how to run one folder or one test, see [Testing](TESTING.md).

The current `main` branch has known findings: PHPCS reports one error and two warnings in
`oda_gdp_dashboard`. Do not add new findings. If you change those files, fix the findings you touch.

### 5. Check the configuration

If you changed the site in the admin interface, make sure the change is intended:

```bash
# Project folder
ddev dr config:status
ddev dr config:export
git diff config/sync
```

Commit the configuration only after you have read the diff, and only if the change belongs to the project.

### 6. Commit

Write a commit message that says what changed and why, in the imperative mood:

```text
Add retry limit to the observation worker

The worker retried failed requests without a bound. Limit it to the
attempts in the retry policy and drop items that cannot be read.
```

Do not include secrets, one-time login links or personal email addresses in the message.

### 7. Open a pull request

Push your branch, then open a pull request against `main`. Describe:

- what changed and why;
- which checks you ran and their results;
- whether the change touches the schema, the provider contract or the configuration;
- anything you are unsure about.

Keep the pull request focused. A smaller change is reviewed faster.

## Coding standards

| Standard | How to check | Notes |
|----------|--------------|-------|
| Drupal and DrupalPractice (PHPCS) | `ddev phpcs` | Configuration in `phpcs.xml.dist`. |
| Types (PHPStan) | `ddev phpstan` | Level 9 for the code of `oda_core`, `oda_worldbank` and `oda_import`, level 7 for tests. |
| Strict types | Manual | `declare(strict_types=1);` in every PHP file. |
| Indentation and line endings | `.editorconfig` | Two spaces, LF line endings. |
| Dependency injection | Manual | No `\Drupal::service()` in classes that can receive the service. |

`ddev exec vendor/bin/phpcbf` fixes simple style problems automatically. Use it with care, and run the
tests afterwards.

## Changing configuration

The site's configuration lives in `config/sync/`. The usual flow:

1. Change the site in the admin interface, or with `ddev dr` commands.
2. `ddev dr config:status` shows what changed.
3. `ddev dr config:export` writes it to `config/sync/`.
4. Review the files with `git diff`, and commit only what belongs to the project.

To apply the repository's configuration to your database, run `ddev dr config:import`. It overwrites your
database configuration with the repository's version.

## Database updates

If you add a database update, it goes in the module's `.install` file as `hook_update_N()`. Test it on a
fresh install and on a database that already has data. Note that `ddev dr updb` currently stops at a
requirements check on this project (see [Troubleshooting](TROUBLESHOOTING.md)), so check the update with
`ddev dr updatedb:status` and describe the requirement in your pull request.

## Documentation

When you change behaviour, update the documentation in the same pull request:

| If you change | Update |
|---------------|--------|
| Installation steps or commands | [INSTALLATION.md](INSTALLATION.md) |
| A setting, a limit or an environment variable | [CONFIGURATION.md](CONFIGURATION.md) |
| The modules, the data flow or the caching | [architecture.md](architecture.md) |
| The World Bank requests or the data contract | [world-bank-provider.md](world-bank-provider.md) |
| The tables, keys or fields | [data-model.md](data-model.md) |
| A test suite or a check | [TESTING.md](TESTING.md) |
| A known problem and its fix | [TROUBLESHOOTING.md](TROUBLESHOOTING.md) |
| A significant design decision | A new decision record in `docs/adr/` (see the existing records for the format) |

Keep the documentation accurate. If you find a statement that no longer matches the code, correct it.

## Review

The owner reviews changes. Reviews focus on correctness, the architecture rules above, tests and
documentation. There is no continuous integration (CI) workflow in the repository yet, so the checks in
this page are run by hand. Include their results in your pull request.

## Questions

Open an issue in the repository for a question about the code or the documentation. For a security
problem, follow [SECURITY.md](../SECURITY.md).
