# Laravel Settings repository rules

Read before changing settings definitions, scopes, secrets, revisions, history, storage, erasure or tests.

- Use the [public API](../public-api.md), [reference schema](../reference-schema.md) and [security checklist](../security-checklist.md) for affected contracts. The [README](../../README.md) explains how products register schemas, define scopes and supply history recorders.
- Preserve the storage and privacy boundaries. Organisation-scoped user settings have their own natural keys and revisions. Secrets are encrypted in storage, omitted from ordinary group reads and redacted in history. A history recorder that throws rolls back the write.
- Follow the [contribution rules](../../CONTRIBUTING.md). Use `bash scripts/mutate-per-class.sh` with PCOV or Xdebug. Every source file outside the product test fakes in `src/Testing/` must reach 95%. Files that produce no mutants are listed with a reason in `no_mutant_files`, and unlisted files with no mutants fail. CI also runs database-sensitive changes on MySQL, MariaDB and PostgreSQL.
