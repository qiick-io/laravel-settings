# Changelog

This project follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0-rc.9] - 2026-12-31

### Changed

- **Project governance.** The governance and contribution guides document maintainer responsibilities and private reporting. The code of conduct includes the full Contributor Covenant 2.1.
- **Instituta indexing.** Pin app-ui to the standards release with visible managed-file markers (app-ui #526), re-sync fleet-managed agent and check files, and replace remaining HTML comment placeholders in `SECURITY.md` and `CODE_OF_CONDUCT.md`.
- **Public API list.** [docs/public-api.md](docs/public-api.md) now names the public members of `Definition`, `ErasureReport` and `SettingChangeData` and the mode constants of `SettingsEraser`. `ScopeRef::organisationKey()` is marked `@internal`: it returns a storage detail and no product calls it.

### Fixed

- **Erasure errors.** `SettingsEraser::erase()` now also replaces the deadlock error that Laravel raises inside the caller's transaction with `Could not erase user settings.`. That error repeated the SQL and the person's public UUID in its message.

### Upgrade notes

- No schema, migration or config change. Drop product use of `ScopeRef::organisationKey()` and check code that matches erasure deadlock exception text. See [UPGRADING.md](UPGRADING.md#100-rc8-to-100-rc9).

## [1.0.0-rc.8] - 2026-12-28

### Changed

- **Settings revisions.** Document when a form opened before erasure can overwrite newer settings, and how the host application can invalidate affected forms. The README and the public API no longer call the revision monotonic across erasure: erasing a user, or deleting an organisation's user and custom scopes, removes their revision rows, so a later write starts the group again at revision 1.
- **Revision limit.** The public API documents that a group holds at most 2,147,483,647 revisions, after which `set()` and `forget()` throw `OverflowException`. The behaviour is unchanged.
- **Input and owners.** The public API says that the package checks a value's type but not its size, and not whether the owner a `ScopeRef` names exists. Validate request input and take the owner from an authorised record before `set()`. A call without a scope uses the instance scope.
- **Transactions around erasure.** Call the eraser and `DeleteOrganisationSettingsAction` near the end of short transactions: both hold every settings write lock until the outer commit. Other long-lived processes can serve memoised settings for up to five seconds afterwards.
- **Database errors.** Laravel database exceptions from failed writes can include non-secret values, encrypted secret payloads and user UUIDs. The public API says to sanitise them before logging or returning them.
- **Internal methods.** The public API names `Definition::inherits()` and `Definition::version()` as internal.

### Fixed

- **Person exports.** Read settings and group revisions from the primary database so replica lag does not omit recent changes or include rows already erased on the primary.
- **Undeclared key errors.** A typed read of an undeclared key repeats the key in its `InvalidArgumentException` only when the key is printable and at most 191 characters. Any other key gets `The settings key is not declared.`, so request text passed as a key can no longer add lines to a log or fill it.

### Security

- **Organisation-scoped settings.** Document the host application's authorisation checks for organisation-bound scopes and inherited values, including secrets.

### Upgrade notes

- No schema, migration or config change. Check code that matches the text of the undeclared key error, open forms that can outlive an erasure, and authorisation before organisation-bound scopes. See [UPGRADING.md](UPGRADING.md#100-rc7-to-100-rc8).

## [1.0.0-rc.7] - 2026-12-26

### Added

- **Failing rows.** `settings:verify` prints each failing row as one JSON line with its ID, group, key, scope and the reason. It never prints a value, ciphertext or encryption marker.

### Changed

- **Isolation levels.** The documentation names the default isolation levels as the supported ones and says when the caller must retry.
- **Support policy.** `SECURITY.md` says how long a major version is supported. The current major version gets every fix. The previous one gets security fixes for 6 months after the next one ships, and never past the end of security support of the newest Laravel version it supports. New Laravel versions are added in minor releases.

### Fixed

- **Writes that race an erasure.** On MySQL and MariaDB, `set()` and `forget()` no longer fail with "A settings group revision row is unavailable" when the user is erased or the organisation is deleted at the same moment.
- **Memo growth.** A process that reads the settings of many owners no longer keeps every expired entry in memory.
- **Deeply nested archives.** `settings:import` accepts a value nested 511 levels, which `settings:export` already wrote.
- **Erasure during re-encryption.** `settings:reencrypt` no longer leaves a revision row for a user who is erased while the command runs.
- **Blank environment values.** `SETTINGS_MIGRATIONS_LOAD=` and `SETTINGS_ACCEPT_LEGACY_SECRETS=` mean the default instead of stopping the boot.
- **Operator messages.** `settings:reencrypt` names `settings.encryption.accept_legacy` when it refuses legacy secrets, and `settings:check` no longer sends every schema problem to the beta upgrade notes.

### Upgrade notes

- If `1.0.0-rc.5` or older erased users after the `settings_group_revisions` table existed, remove the rows it left. See [UPGRADING.md](UPGRADING.md#100-rc6-to-100-rc7).

## [1.0.0-rc.6] - 2026-12-24

### Added

- `settings.encryption.accept_legacy` (`SETTINGS_ACCEPT_LEGACY_SECRETS`, default `false`) accepts `v2` and `laravel-v1` secrets during an upgrade. `settings:check` prints a warning while it is on.

### Changed

- README and install docs no longer name the current release candidate. Install the release candidate with `qiick/laravel-settings:^1.0@rc` until `1.0.0`. The Packagist badge includes prereleases. The README release test checks that badge and constraint.
- `conventions.adopted` drops F38 until `SECURITY.md` records the 2028-03-17 support date at the 1.0.0 tag. F43 stays unlisted until the full Contributor Covenant text and the OpenSSF Best Practices badge are done.
- `settings:import` refuses an archive that repeats a top-level member such as `settings`.
- When `settings:export` fails, it names `settings:verify` and `settings:reencrypt` as the next steps.
- **Contributing:** a pull request now records its changes in its own file in `changelog.d/` instead of `CHANGELOG.md`. The release pull request folds the files into the new version section. CI fails when a pull request adds lines under `[Unreleased]`.
- **Group revision store.** The new `settings_group_revisions` table holds one row per settings group. `settings:check` requires it. `ErasureReport` and `SettingsExporter::export()` list it as the store `settings_group_revisions`.
- **Organisation deletion.** `DeleteOrganisationSettingsAction` keeps the revision of the organisation's own groups and advances it, so a form opened before the deletion is stale if the organisation's UUID is written again.
- `set()` refuses a `json` value nested deeper than 31 levels on every engine. MariaDB cannot store more, and MySQL and MariaDB failed with a raw `QueryException`. Stored values that are deeper still read.
- `set()` waits for a held write lock once on MySQL and MariaDB, then throws a `RuntimeException` that says the write can be retried. Before, it waited three full lock timeouts.
- A `settings.migrations`, `settings.columns` or `settings.encryption` section that is not an array stops the boot. Before, it was ignored.
- `settings:check` fails without a usable `APP_KEY` when a schema declares a secret.

### Fixed

- **Large backups.** `settings:export`, `settings:import` and `settings:verify` read the store and the archive in pieces. With 100,000 settings each command peaks below 40 MB, where export needed 158 MB and import 430 MB. The archive format is unchanged.
- **Consistent export.** An export reads one committed state of the store while other processes write, and verifies every row before it prints anything.
- **Deadlocks on MySQL and MariaDB.** Concurrent first writes for different users no longer deadlock at `REPEATABLE READ`. Writers lock existing rows by primary key instead of a range of `settings`.
- **Stale settings in long-running processes.** The settings memo now expires after five seconds. A singleton or a daemon command that keeps one `SettingsContract` instance sees changes from other processes. Before, it kept the first values it read until the process restarted.
- An upcaster that throws no longer breaks its whole group or `settings:verify`. The setting reads as its default and reports `SettingTypeMismatchException`, and the row counts as invalid.
- Erasure, organisation deletion and import wait for running writers on PostgreSQL at `REPEATABLE READ` and `SERIALIZABLE`. Before, they failed under write load.

### Security

- **Legacy secret formats are refused by default.** The `v2` and `laravel-v1` formats carry nothing that ties a ciphertext to settings, so a person who can write to the database could store any value the application had encrypted elsewhere, and `settings:reencrypt` then made it a normal `v3` secret. Both formats now need `settings.encryption.accept_legacy`.

### Upgrade notes

- **From `1.0.0-rc.5`:** run `php artisan migrate` before the new code serves requests. The migration only creates `settings_group_revisions` and changes no existing row. A product with `settings.migrations.load` set to `false` creates the table itself. Orchestrators that match the erasure or export store names exactly need the new name. See [UPGRADING.md](UPGRADING.md#100-rc5-to-100-rc6).
- **From `1.0.0-rc.5`:** run `php artisan settings:verify` before the upgrade. The new version no longer reads secrets in the `v2` and `laravel-v1` formats. If the command reports secrets without row binding, run `php artisan settings:reencrypt` on the old version, or follow [UPGRADING.md](UPGRADING.md#legacy-secrets).

## [1.0.0-rc.5] - 2026-12-22

### Fixed

- `settings.migrations.load` now treats the environment strings `0` and `1` as booleans. Laravel's `env()` leaves those values as strings, so boot and `settings:check` previously failed with `settings.migrations.load must be a boolean.`
- Typed reads, `secret()`, `settings:verify` and `settings:reencrypt` decode stored JSON with the package decoder, so a host `Json::decodeUsing()` callback cannot rewrite those reads.
- `forEdit()` reports `has_<secret>` only when that scope's ciphertext decrypts. Copied v3 ciphertext no longer looks present. A missing `APP_KEY` keeps the rest of the edit payload and reports the secret as absent.
- `settings:import` accepts a UTF-8 BOM at the start of the archive file.

### Upgrade notes

- **From `1.0.0-rc.4`:** no public API or schema change. `SETTINGS_MIGRATIONS_LOAD` of `0` or `1` now boots. Secret presence in `forEdit()` requires a successful decrypt. Host JSON decoder callbacks no longer rewrite typed reads, verification or re-encryption. See [UPGRADING.md](UPGRADING.md#100-rc4-to-100-rc5).

## [1.0.0-rc.4] - 2026-12-21

### Fixed

- A JSON setting whose stored number is outside the finite float range now uses the declared default, reports `SettingTypeMismatchException`, and fails `settings:verify`. Previously the reader returned `INF` and verification still passed.
- Archive export and import keep JSON integers beyond `PHP_INT_MAX` as the stored digits. Verification no longer rounds those integers to floats when it decodes JSON. The archive copies stored JSON text: `JSON_BIGINT_AS_STRING` would rewrite the numbers as JSON strings on re-encode, and refusing them would block a backup of valid stored JSON. `SettingsVerification::isValid()` still hands upcasters the model-decoded value, so those integers still reach an upcaster as rounded floats.

### Upgrade notes

- **From `1.0.0-rc.3`:** no public API or schema change. Review out-of-range numbers that now use the default and fail verification. A JSON setting stored as `{}` still reads as `[]`. `bool()` still returns `bool`: a null boolean default reads as `false` from `bool()` and as `null` from `all()`. A product still on `1.0.0-rc.1` that configures a custom `settings.columns.scope_id` must set `settings.migrations.load` to `false` before boot, because that check landed after rc.1. See [UPGRADING.md](UPGRADING.md#100-rc3-to-100-rc4).

## [1.0.0-rc.3] - 2026-12-17

### Added

- `DeleteOrganisationSettingsAction` deletes all settings for one organisation under the write locks. After commit it clears the settings memo and dispatches `OrganisationSettingsDeletedEvent` with the public organisation UUID and deleted row count for product audit listeners.
- Root `llms.txt` and a README "what / who / not for" section so agents, GitHub and Packagist share one description.
- Per-organisation settings: `settings.organisation_id` plus a generated `organisation_key` in the unique key `(scope, scope_id, organisation_key, group, key)`; `ScopeRef::userInOrganisation()`, `ScopeRef::inOrganisation()` and `ScopeRef::of(..., $organisationId)`. The write-lock bucket hashes the organisation too.
- `Definition::inherits()` (internal): opt-in reads from user in organisation to organisation to instance to default. `forEdit()` stays the scope's own.
- `Definition::version($version, $upcaster)` and `settings.value_version` (internal): older value shapes are upcast on read; a newer row reads the default and reports `SettingTypeMismatchException`.
- `SettingsChangeRecorderContract` with `SettingChangeData`, called inside the write transaction with old and new values (secrets `[redacted]`); `NullSettingsChangeRecorder` is the default binding.
- `SettingsEraser` and `SettingsExporter` accept an organisation ID and narrow to its rows; export rows carry `organisation_id`. `OrganisationScopeUnsupportedException` is removed.
- Archive version 2 carries `organisation_id` and `value_version`. Both versions accept user-scope rows with lowercase public UUIDs. `settings:check` requires the new columns.
- `settings.updated_by` records the public UUID of the last writer, NULL for console and system writes; the eraser clears it for the erased user.
- `SettingsActorResolverContract` lets a product attribute API-key, MCP and other non-guard writes; the default reads the default guard user's `public_id`.
- `settings:check` fails when the `settings` table lacks `updated_by`.
- `SettingsExporter::export()` answers GDPR Art. 15 / 20 requests from the same two stores as the eraser. It is read-only, returns a documented JSON shape, exports own-scope rows with a public scope ID, reduces rows authored in another scope to their natural key and last-write time, discloses own secrets as `"value": null` with `"is_secret": true`, and is covered by the X1–X12 conformance checks.

### Upgrade notes

- **From `1.0.0-rc.2`: `SettingsExporter` rows changed shape.** Every cell is a scalar or null. `value` and `metadata` are JSON text (decode with `json_decode()`), and an own secret is `"value": null` with `"is_secret": true`. Update any code that reads the GDPR export. No config or schema change. See [UPGRADING.md](UPGRADING.md#100-rc2-to-100-rc3).
- Public class names, namespaces and command class names changed before 1.0. Update imports and container bindings using the table in [UPGRADING.md](UPGRADING.md#code-quality-renames-for-10).
- Recreate the settings tables in a disposable beta database to apply the updated create migration. It widens `scope_id` to 64 characters and `encryption` to 255, adds the nullable `updated_by` column, and uses NO PAD binary collations and UTC `dateTime` columns. Before restoring a beta archive, map user-scope IDs to the owners' lowercase public UUIDs. See [Upgrading from a beta](UPGRADING.md#upgrading-from-a-beta).
- Beta configs that call `SettingsConfig::defaultMigrationLoading()` or `SettingsConfig::defaultStrictEncryption()` must use the literal `true` before the RC; both helpers are removed. Wire `SettingsExporter` into the product's GDPR export orchestrator next to the eraser.

### Security

- New and updated secrets use `v3:<cipher>:<key id>` and authenticate the row identity. `settings:verify` flags unbound secrets and `settings:reencrypt` upgrades them in place. New writes and `settings:check` require AES-256-CBC or AES-256-GCM. Existing supported envelopes can still be read under their configured key and cipher.
- User scopes store lowercase public UUIDs for global and per-organisation settings. Update events and change records carry the same UUIDs, and GDPR erasure and export match the owner by public UUID.
- Archive validation and import mark the decoded rows as sensitive parameters and no longer pass on the JSON decoder's exception, so a stack trace that records arguments (`zend.exception_ignore_args=0`) never carries archive values or ciphertext.

### Changed

- Require PHP 8.4 or later.
- `settings.created_at` and `settings.updated_at` are non-null, folded into `create_settings_table`; recreate the database. An archive row with null stamps is restored with the restore time.
- `settings.migrations.load` reads `SETTINGS_MIGRATIONS_LOAD` (default `true`).
- **Breaking:** `SettingsExporter` rows hold only scalar or null cells, the fleet export contract (F37), which freezes at 1.0. `value` and `metadata` are JSON text instead of decoded objects and lists, and an own secret is `"value": null` with the new `"is_secret": true` cell instead of the nested `{"value": null, "secret": true}`. Own-scope rows always carry `is_secret`. See [UPGRADING.md](UPGRADING.md).
- Release provenance (F36): the release workflow calls the attesting `release-sbom.yml` with `id-token: write` and `attestations: write`, so a release gets a source archive and CycloneDX SBOM with build provenance.
- `SECURITY.md` follows the fleet template (F38, F41): a supported-versions table whose `1.x` end date is set at the 1.0.0 release, a **Security updates** section, and a CVE ID on every published advisory.
- REUSE (F44): CI runs `reuse lint` through the reusable `reuse.yml`, and the `REUSE.toml` catch-all uses `closest` precedence so a file's own SPDX header wins.
- PR titles accept the `security` commit type (F45). `qiick-standards.json` lists F36, F37, F38, F41, F44 and F45 as adopted, so their checks fail instead of warn.
- Public names that keep their form without a role suffix are recorded in [ADR 0008](docs/adr/0008-public-names-kept-for-1-0.md).
- `SettingsExporter` reads durable data from the `settings` table only and lists `cache:settings` with no rows instead of reading the in-process memo. The internal `SettingsGroupMemo::exportScope()` is removed.
- `SettingsExporter` treats a row as a secret when its key is declared `->secret()` even if the row lacks its `encryption` marker, and exports a secret row's `metadata` as null, so neither a legacy plaintext secret nor a digest in product metadata leaves the package.
- A published config missing a nested key (for example `'migrations' => []`) now takes the shipped value for it, so `SETTINGS_MIGRATIONS_LOAD` applies there too.
- `settings:export` keeps a beta database's null stamps as null; only `settings:import` fills them with the restore time.
- Renamed exceptions with a role suffix: `StaleSetting` → `StaleSettingException`, `UndecryptableSetting` → `UndecryptableSettingException`, `SettingTypeMismatch` → `SettingTypeMismatchException`.
- Moved interfaces to `Contracts` with a role suffix: `Settings` → `Qiick\Settings\Contracts\SettingsContract`, `SettingsActorResolver` → `Qiick\Settings\Contracts\SettingsActorResolverContract`, `SettingsSchema` → `Qiick\Settings\Contracts\SettingsSchemaContract`.
- Moved commands to `Console\Commands` and made their names verb-first: `SettingsImportCommand` → `ImportSettingsCommand`, `SettingsExportCommand` → `ExportSettingsCommand`, `SettingsReencryptCommand` → `ReencryptSettingsCommand`, `SettingsVerifyCommand` → `VerifySettingsCommand`; `CheckSettingsCommand` kept its name and moved namespace.
- Published configuration now uses literal defaults instead of calling package code; the two static default helpers are removed before the RC, so no deprecated aliases ship.
- MySQL and MariaDB use NO PAD binary collations (`utf8mb4_0900_bin` / `utf8mb4_nopad_bin`) for the natural key, so trailing spaces are part of its identity on every engine. All date columns are `dateTime` with values written from PHP in UTC and no database default.
- The in-process memo has no persistent cache keys, so its identities need no version segment. `docs/public-api.md` now states that adding a method to an application-implemented contract is a breaking change, and `docs/reference-schema.md` records why no `schema_version` column is added before 1.0.
- Renamed internal `SettingsConfig::boolean()` to `bool()` and `SettingsReader::group()`'s `withSecretFlags` argument to `shouldIncludeSecretFlags`.
- Named storage limits and archive constants, split `SettingsArchive::restore()` into validation and write steps, and split the service provider's registration by feature. No behaviour changed.
- `settings:import` reports malformed JSON as an invalid archive (`InvalidArgumentException`) instead of passing `json_decode()`'s `JsonException` on.
- GDPR export returns decoded JSON for non-secret values and metadata and formats timestamps in UTC as RFC 3339.

### Removed

- Removed `settings.columns.legacy_scope_id` and numeric scope ID dual writes. Writes and archive restores use the canonical string identifier configured by `settings.columns.scope_id`. See [UPGRADING.md](UPGRADING.md#010-beta2-to-the-10-release-candidate) for existing configurations.

### Fixed

- Reject a custom `settings.columns.scope_id` at boot when package migrations are enabled and explain how to configure a product-managed table.
- Reject a configured scope ID column that collides with organisation or value-version columns and reject edit fields that collide with secret presence flags.
- Read the value replaced by a write from the current locked row, including when a MySQL or MariaDB caller opened an earlier repeatable-read snapshot.
- Settings writes recreate missing lock buckets after a schema dump or table truncation. Schema check failures link to the upgrade guide.

## [0.1.0-beta.2] - 2026-11-27

Release candidate contract for 1.0. No public API, configuration or schema change since `0.1.0-beta.1`.

### Upgrade notes

- No database refresh. Install from Packagist and drop the VCS repository entry the first beta needed; see [UPGRADING.md](UPGRADING.md#010-beta1-to-010-beta2).

### Changed

- Fleet security checks in CI.
- The mutation gate lists the files where pest creates no mutant, with the reason, and fails on any other file without mutants.
- The README has the qiick banner, a threat model and Packagist install instructions, and `docs/standards-traceability.md` maps the design's standards to the code and tests.

## [0.1.0-beta.1] - 2026-11-26

First beta of `qiick/laravel-settings`. Public APIs and schema can change before 1.0.0.

### Upgrade notes

- Install the beta using its tagged version, register the application's settings schemas, and run `php artisan migrate`, `php artisan settings:check` and `php artisan settings:verify`.
- The package creates `settings` and seeds `settings_write_locks`. Products adopting an existing `settings` table should follow [UPGRADING.md](UPGRADING.md#010-beta1) before migrating.
- Restore backups only into an empty `settings` table. The application's current `APP_KEY` must match the key used to export the archive.

### Added

- Composer package scaffold, Laravel discovery, configuration publishing and the `settings:check` deploy command.
- Shared compatibility matrix, four database targets and per-class mutation testing.
- The `settings` table with a non-null natural key, JSON columns, revision and encryption metadata.
- The internal Eloquent setting model and table availability in `settings:check`.
- Settings scope references for the instance, organisations, users and application-registered scopes.
- Tagged application schemas with typed definitions, explicit scopes and lazy defaults.
- Typed settings reads and transactional writes with monotonic group revisions.
- Laravel-encrypted secrets with strict validation and redacted representations.
- Request- and job-scoped settings memoization invalidated after commit.
- Storage verification, previous-key rotation and versioned JSON backup and restore commands.
- `SettingsUpdatedEvent` for committed group writes, with scope, group and key names.
- Fleet `SettingsEraser` for user-scoped rows and memo entries, with dry-run reporting.

### Fixed

- Resolve tagged schemas once per request or job and preserve the cause of schema failures.
- Memoize declared values in groups that contain orphaned settings rows.

[Unreleased]: https://github.com/qiick-io/laravel-settings/compare/v1.0.0-rc.9...develop
[1.0.0-rc.9]: https://github.com/qiick-io/laravel-settings/compare/v1.0.0-rc.8...v1.0.0-rc.9
[1.0.0-rc.8]: https://github.com/qiick-io/laravel-settings/compare/v1.0.0-rc.7...v1.0.0-rc.8
[1.0.0-rc.7]: https://github.com/qiick-io/laravel-settings/compare/v1.0.0-rc.6...v1.0.0-rc.7
[1.0.0-rc.6]: https://github.com/qiick-io/laravel-settings/compare/v1.0.0-rc.5...v1.0.0-rc.6
[1.0.0-rc.5]: https://github.com/qiick-io/laravel-settings/compare/v1.0.0-rc.4...v1.0.0-rc.5
[1.0.0-rc.4]: https://github.com/qiick-io/laravel-settings/compare/v1.0.0-rc.3...v1.0.0-rc.4
[1.0.0-rc.3]: https://github.com/qiick-io/laravel-settings/compare/v1.0.0-rc.2...v1.0.0-rc.3
[0.1.0-beta.2]: https://github.com/qiick-io/laravel-settings/compare/v0.1.0-beta.1...v0.1.0-beta.2
[0.1.0-beta.1]: https://github.com/qiick-io/laravel-settings/compare/830363d05e59b6f113ea639bb4df1e5d9119461e...v0.1.0-beta.1
