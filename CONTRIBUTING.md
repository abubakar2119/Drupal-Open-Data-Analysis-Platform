# Contributing

Thank you for your interest in the Open Data Analysis Platform.

- **Setup:** follow [docs/INSTALLATION.md](docs/INSTALLATION.md).
- **Full contribution guide:** [docs/CONTRIBUTING.md](docs/CONTRIBUTING.md). It covers the project rules, the
  workflow, the checks and the pull request.
- **Code of Conduct:** [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md). Please read it before you take part.
- **Security issues:** do not open a public issue. Follow [SECURITY.md](SECURITY.md).

In short: make one focused change on a branch, run `ddev phpunit`, `ddev phpcs`, `ddev phpstan` and
`ddev composer validate --strict`, update the documentation, and open a pull request. For changes to the
database schema, the provider contract, dependencies or the licence, ask the project owner first.
