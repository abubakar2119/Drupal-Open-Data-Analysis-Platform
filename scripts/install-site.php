<?php

/**
 * @file
 * Installs Drupal into the database defined in settings.php.
 *
 * Why this script exists: Drush 15 (the only Drush line compatible with
 * Drupal 12) has no "site:install" command, and the core "dr install" command
 * only supports SQLite. This script calls Drupal core's own installer, the same
 * function both of them use, so it works with the DDEV MariaDB database and
 * can also rebuild a site from the exported configuration.
 *
 * Usage (run inside the DDEV web container):
 *
 * @code
 * ddev exec php scripts/install-site.php --existing-config # from config/sync
 * ddev exec php scripts/install-site.php                   # scratch site
 * @endcode
 *
 * Options:
 * - --existing-config: install from the configuration in config/sync. This is
 *   the normal way to set the project up. The install profile is read from
 *   config/sync/core.extension.yml (it is "minimal"). Drupal cannot install
 *   from configuration with a profile that has a hook_install(), which rules
 *   out the "standard" profile that the configuration was first built with.
 * - --site-name="Name": site name for a scratch site. With --existing-config
 *   the name comes from the exported configuration instead.
 *
 * Without --existing-config the script installs the "standard" profile with
 * none of this project's configuration. It is only useful for starting an
 * experiment from nothing.
 *
 * The admin password is taken from the ODA_ADMIN_PASSWORD environment variable
 * or, if that is not set, generated randomly and never printed. Use
 * "ddev exec dr user:login" to get a one-time login link.
 *
 * This script refuses to run when the database already contains tables.
 */

use Drupal\Component\Serialization\Yaml;

if (PHP_SAPI !== 'cli') {
  exit(1);
}

$options = getopt('', ['existing-config', 'site-name:']);
$existing_config = array_key_exists('existing-config', $options);
$site_name = $options['site-name'] ?? 'Open Data Analysis Platform';

$project_root = dirname(__DIR__);
chdir($project_root . '/web');
$class_loader = require_once 'autoload.php';
require_once 'core/includes/install.core.inc';

$password = getenv('ODA_ADMIN_PASSWORD') ?: bin2hex(random_bytes(16));

$parameters = [
  'interactive' => FALSE,
  'site_path' => 'sites/default',
  'parameters' => [
    'profile' => 'standard',
    'langcode' => 'en',
  ],
  'forms' => [
    // Database settings are not listed here on purpose: settings.php already
    // includes the DDEV-generated connection, so the installer skips that step.
    'install_configure_form' => [
      'site_name' => $site_name,
      'site_mail' => 'noreply@example.com',
      'account' => [
        'name' => 'admin',
        'mail' => 'admin@example.com',
        'pass' => [
          'pass1' => $password,
          'pass2' => $password,
        ],
      ],
      // The Update Status module contacts drupal.org. Dependency security is
      // checked with "composer audit" instead (see docs/development-setup.md).
      // NULL, not FALSE: for a checkbox, FALSE means "nothing was submitted"
      // and Drupal falls back to the default, which is checked.
      'enable_update_status_module' => NULL,
      'enable_update_status_emails' => NULL,
    ],
  ],
];

if ($existing_config) {
  // The profile named in the exported configuration has to be the one used
  // to install it.
  $extension = Yaml::decode(file_get_contents($project_root . '/config/sync/core.extension.yml'));
  $parameters['parameters']['profile'] = $extension['profile'];
  $parameters['parameters']['existing_config'] = TRUE;
}

try {
  install_drupal($class_loader, $parameters);
}
catch (\Throwable $e) {
  fwrite(STDERR, 'Installation failed: ' . $e->getMessage() . PHP_EOL);
  exit(1);
}

echo ($existing_config ? 'Site installed from config/sync.' : 'Site installed.') . PHP_EOL;
echo 'Get a login link with: ddev exec dr user:login' . PHP_EOL;
