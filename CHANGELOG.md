# Changelog

All notable changes to this project are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The project has no
released versions yet.

## [Unreleased]

### Added

- Documentation for installation, configuration, testing, troubleshooting and
  contribution: `docs/INSTALLATION.md`, `docs/CONFIGURATION.md`, `docs/TESTING.md`,
  `docs/TROUBLESHOOTING.md` and `docs/CONTRIBUTING.md`.
- Repository governance files: `CONTRIBUTING.md`, `SECURITY.md`, `CODE_OF_CONDUCT.md`
  and this changelog.
- A rewritten `README.md`, with the verified feature list, architecture diagram,
  screenshots, project status and known limitations.

### Changed

- `docs/architecture.md`: the statement that visitor pages never call the World Bank
  API is corrected. The GDP dashboard makes live requests on cache misses, and the
  dashboard's caching is documented.

### Known issues

- `ddev dr updb` stops with a requirements error about the `text_with_summary` field type.
- `oda_gdp_dashboard` has no tests and fails PHPCS with one error and two warnings.
- The GDP dashboard is enabled on the development site but is not in `config/sync/`.
- The committed `settings.php` has an empty `hash_salt`. Production must set one.

## History

Commits on `main`, newest first, as recorded in Git. Dates are commit dates.

- `4a6e503` (2026-12-22): Add project screenshots.
- `110b00c` (2026-12-22): Add live World Bank GDP and population dashboard.
- `e5c92ac` (2026-12-20): Answer oversized table page numbers with not found, not an error.
- `d71e292` (2026-12-20): Enable oda_import on the development site.
- `81abf16` (2026-12-20): Drupal open data analysis platform.
