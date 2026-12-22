# Security Policy

## Supported versions

The project has no released versions yet. Only the `main` branch is maintained. Security fixes
go to `main`.

## Reporting a vulnerability

**Do not open a public issue, pull request or discussion for a security problem.** A public report
can expose users before a fix exists.

Report the problem privately:

> **[Private reporting channel to be added by the project owner.]**
>
> This placeholder must be replaced before the repository is made public. It is intentionally
> not filled in with an address that has not been verified.

When you report, include:

- the affected file, module and commit (for example `web/modules/custom/oda_worldbank/src/WorldBank/Client.php`
  at commit `4a6e503`);
- the steps to reproduce, and the expected and actual behaviour;
- the impact you expect (for example, data exposure, unauthorised access, or a denial of service);
- whether you have shared the details with anyone else.

Do not include live credentials, one-time login links, or personal data in the report. If you need to
show a credential exposure, describe its location (file and commit) and do not copy the value.

## What to expect

The project is currently maintained by its owner. Please allow time for a reply. The owner will confirm
receipt, assess the report, and work on a fix. You will be told when a fix is available, and you may
be asked to help verify it.

## Scope

In scope: the code in `web/modules/custom/`, the configuration in `config/sync/`, the scripts in
`scripts/`, and the DDEV setup in `.ddev/`.

Out of scope: vulnerabilities in Drupal core, in contributed modules, or in the World Bank API. Report
those to their own maintainers. If a dependency has a known advisory, `ddev composer audit` will show it,
and an issue or a pull request that updates the dependency is welcome.

## Known security-relevant configuration

These are documented, not vulnerabilities, but a production site must address them:

- `$settings['hash_salt']` is empty in the committed `settings.php`. DDEV provides a salt for local
  development. A production site must set its own salt outside the repository. See
  [Configuration](docs/CONFIGURATION.md#production-settings).
- The GDP dashboard calls the World Bank API from visitor requests and has no rate limit. See
  [Architecture](docs/architecture.md#visitor-facing-world-bank-calls-the-gdp-dashboard).
- The Charts module loads Chart.js from a public CDN, so the browser contacts that CDN.
