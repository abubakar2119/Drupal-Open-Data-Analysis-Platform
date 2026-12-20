# 0004. Keep site configuration in `config/sync`

* Status: Accepted
* Date: 2026-12-18

## Context

Drupal stores most site structure (content types, views, fields, permissions) in
the database as "configuration". To share it between machines, review it in Git
and rebuild a site from scratch, it has to be exported to files.

## Decision

* The sync directory is `config/sync`, **outside the web root**, set in
  `web/sites/default/settings.php`:
  `$settings['config_sync_directory'] = '../config/sync';`
* A new machine installs with `php scripts/install-site.php --existing-config`,
  which builds the whole site from the exported files in about five seconds.
* **The recorded install profile is `minimal`, not `standard`.** The site was
  first built from Drupal's Standard profile and exported. Installing that
  export then failed with "The selected profile has a hook_install()
  implementation and therefore can not be installed from configuration."
  (checked in `SystemRequirements.php` in Drupal core). Standard has a
  `hook_install()` and Minimal has none. Everything the site needs is in the
  exported files, so the project records `profile: minimal` in
  `config/sync/core.extension.yml` and the install script reads the profile name
  from there. The edit was two lines (`profile:` and the profile's own entry in
  the module list). A rebuilt site was compared with the exported config:
  `config:status` reported no differences.
* Export with `ddev dr config:export`, check with `ddev dr config:status`. The
  expected state after every change is "no differences".
* Running the script without `--existing-config` installs the Standard profile
  with none of this project's configuration. That is only a scratch site.
* Content (areas, indicators, observations, articles) is **not** configuration.
  It is created by seeding or importing, never by config import.
* Secrets are never exported. There are none today.

## Consequences

* Anyone can rebuild the structure of the site from Git.
* Config in the repository is the source of truth. Changing config only in the
  UI on a shared site loses it at the next import.
* The site UUID is part of the config. Two machines must share it, or an import
  into an existing site is refused. An install from `config/sync` takes the UUID
  from the files, so rebuilt sites match.
* The recorded profile is now `minimal`. We did not test importing this config
  into an older site that was installed with `standard`, and do not recommend it.
  Rebuild that site from the files instead.
* Environment-specific settings (for example the Chart.js CDN switch, or an API
  base URL override) will need a split or a `settings.php` override later. We do
  not use Config Split because it did not declare Drupal 12 support when checked.
