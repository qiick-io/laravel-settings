# Contributing

Open or pick an issue first. One topic per pull request.

Branch from `develop` as `<type>/<issue>-<kebab-slug>` (types: feat, fix, refactor, chore, docs, test, perf, ci, build, security).

Open pull requests against `develop` with a Conventional Commit title and a description of the behavior and its tests. Read the [repository instructions](AGENTS.md) before changing the package.

```bash
composer update
composer test
composer lint
composer analyse
bash scripts/mutate-per-class.sh
```

Every file in `src/` outside `src/Testing/` (product test fakes) must reach 95%. The few files where pest creates no mutant (interfaces, events, exceptions) are listed with their reason in `no_mutant_files`; any other file with no mutant fails. Mutation testing requires PCOV or Xdebug. Tests use an in-memory SQLite database by default. CI also runs the suite on MySQL, MariaDB and PostgreSQL when the change affects database code.

Add a [changelog fragment](changelog.d/README.md) for user-visible changes. Use [Conventional Comments](https://conventionalcomments.org/) in reviews.

## Security issues

Report vulnerabilities privately through GitHub as described in [SECURITY.md](SECURITY.md).

## Conduct

Everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).

## Licence

By contributing, you agree to license your contribution under the repository's [licence](LICENSE). File-specific licences are recorded in [REUSE.toml](REUSE.toml).
