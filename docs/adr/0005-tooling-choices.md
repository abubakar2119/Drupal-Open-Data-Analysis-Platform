# 0005. Tooling: Drush 15 RC, the code generator dev branch, a Guzzle update

* Status: Accepted. Revisit when Drush 15 has a stable release.
* Date: 2026-12-18

## Context

Setting up the project turned up three tooling facts that the earlier research
did not cover. All were checked on 2026-12-18 against Composer metadata.

1. **Drush 13 does not install on Drupal 12.** It needs Guzzle 7 and Symfony 6 or
   7, while Drupal 12 uses Guzzle 8 and Symfony 8. Composer refused it. The only
   Drush line that resolves is **15.0.0-rc1**, a release candidate.
2. **Drush 15 is a thin layer over Drupal's own console, `dr`.** There is no
   `drush` program to run (`vendor/bin/drush` is a stub that prints a hint).
   There is also no `site:install` command, and `dr install` only supports SQLite.
   Drush 15 also stopped discovering Drush-style command classes inside modules.
3. **`composer audit` reported a high-severity advisory** against
   `guzzlehttp/guzzle` 8.8.0 (a proxy header leak, PKSA-m2sm-vwsc-j9wy). 8.8.1
   contains the fix.

## Decision

* Require `drush/drush:^15@rc` and `chi-teck/drupal-code-generator:^4@dev`. Drush
  15 needs the code generator, and its newest stable release (4.2.0) allows only
  Symfony 7, which Drupal 12's Symfony 8 excludes. Only the `4.x-dev` branch
  allows Symfony 8, and Drush 15 RC1 explicitly accepts `^4@dev`.
* Use `dr` for everyday tasks. A DDEV wrapper makes it `ddev dr ...`.
* Install the site with our own script, `scripts/install-site.php`, which calls
  Drupal core's `install_drupal()`. It is short and has no extra dependencies.
* Write `oda_import`'s command-line tools as plain Symfony Console commands with
  `#[AsCommand]` in `src/Command/`. Core's `ConsoleCompilerPass` registers them.
* Update Guzzle to 8.8.1 with `composer update guzzlehttp/guzzle`. `composer audit`
  is clean afterwards.

## Consequences

* We depend on a release candidate and a development branch. Both are in
  `require`, not `require-dev`, so a `--no-dev` production build still installs
  them. That keeps `dr` available on the server, but it is a risk to review
  before launch: pin exact versions, or move to Drush 15 stable when it ships.
* Commands differ from older Drupal guides. `ddev drush ...` will not work. Use
  `ddev dr ...`. This is documented in `docs/development-setup.md`.
* Our install script mirrors what `drush site:install` used to do. If Drush 15
  stable adds a site install command, replace the script.
