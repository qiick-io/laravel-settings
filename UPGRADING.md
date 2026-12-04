# Upgrading

Public APIs can change during the 0.x pre-releases. Review the notes for the version you are installing or upgrading to.

Before the first release candidate, schema changes can update a table's original create migration. Migrations included in the release candidate are immutable.

## Upgrading from a beta

Published betas used disposable databases. Laravel records migration file
names, so `php artisan migrate` will not replay a create migration that ran
on a beta.

1. Select the disposable beta database in the application's configuration.
   `php artisan migrate:fresh --seed` drops **every** table on that connection.
   To keep settings values, first use the beta version to run
   `php artisan settings:export > settings.json`. Protect the archive and
   preserve the keys used to encrypt its secret values.
2. Run `php artisan migrate:fresh --seed` with the new package installed. If
   you saved an archive, validate it with
   `php artisan settings:import settings.json --dry-run` and restore it with
   `php artisan settings:import settings.json`.
3. Run `php artisan settings:check` before serving traffic. It checks the
   live columns, nullability, storage types, keys, indexes and lock rows.

If the product owns populated tables, keep the data and follow the
[product-owned migration steps](#adopting-settings-in-externa-1x).

## Code-quality renames in the next release

Class names and namespaces changed before 1.0; behaviour, configuration keys and Artisan command signatures did not. No deprecated aliases ship, so beta adopters must update imports, type hints and container bindings:

| Before | After |
| --- | --- |
| `Qiick\Settings\StaleSetting` | `Qiick\Settings\StaleSettingException` |
| `Qiick\Settings\UndecryptableSetting` | `Qiick\Settings\UndecryptableSettingException` |
| `Qiick\Settings\SettingTypeMismatch` | `Qiick\Settings\SettingTypeMismatchException` |
| `Qiick\Settings\Settings` | `Qiick\Settings\Contracts\SettingsContract` |
| `Qiick\Settings\SettingsActorResolver` | `Qiick\Settings\Contracts\SettingsActorResolverContract` |
| `Qiick\Settings\SettingsSchema` | `Qiick\Settings\Contracts\SettingsSchemaContract` |
| `Qiick\Settings\Console\SettingsImportCommand` | `Qiick\Settings\Console\Commands\ImportSettingsCommand` |
| `Qiick\Settings\Console\SettingsExportCommand` | `Qiick\Settings\Console\Commands\ExportSettingsCommand` |
| `Qiick\Settings\Console\SettingsReencryptCommand` | `Qiick\Settings\Console\Commands\ReencryptSettingsCommand` |
| `Qiick\Settings\Console\SettingsVerifyCommand` | `Qiick\Settings\Console\Commands\VerifySettingsCommand` |
| `Qiick\Settings\Console\CheckSettingsCommand` | `Qiick\Settings\Console\Commands\CheckSettingsCommand` |

The beta helpers `SettingsConfig::defaultMigrationLoading()` and `SettingsConfig::defaultStrictEncryption()` are removed before the RC; a published config that still calls them must use `true` directly. Internal names also changed without affecting callers: `SettingsConfig::boolean()` is now `bool()` and `SettingsReader::group()`'s `withSecretFlags` argument is now `shouldIncludeSecretFlags`. `ScopeRegistry::register()` keeps its `instanceLike` argument name, so calls such as `register('project', instanceLike: true)` keep working; a development build that briefly renamed it to `isInstanceLike` is not supported.

## 0.1.0-beta.2 to the next release

- **Scope ID writes (pre-RC).** Remove `settings.columns.legacy_scope_id` from published config. Writes and archive restores use the canonical string identifier in `settings.columns.scope_id`. If you enabled the bridge on a product-owned table, back up the table, verify that each row has the correct canonical ID, and switch product readers and writers to that column before upgrading. Make sure inserts can omit the old numeric column. This removal requires no schema change of its own for package-managed tables. Existing archives still restore.

- **Organisations, value versions and history (pre-RC).** `create_settings_table` gains `organisation_id`, `value_version` and the generated `organisation_key`, and the unique key becomes `(scope, scope_id, organisation_key, group, key)`: recreate the database. A product that owns an adopted table adds the three columns and replaces the unique index the same way before deploying; `settings:check` fails until it has. `OrganisationScopeUnsupportedException` is gone: `SettingsEraser` and `SettingsExporter` now honour an organisation ID, so an orchestrator that relied on the exception for organisation-scoped requests must expect the narrowed run instead. A product that wants settings history binds `SettingsChangeRecorderContract` or installs `qiick/laravel-audit`.

- **Versioned secret encryption.** New secrets carry `encryption = v2:<cipher>:<key id>` instead of `laravel-v1`, and the column is `string(64)` (was 16) in `create_settings_table`: recreate the database. Existing `laravel-v1` rows keep reading; `php artisan settings:reencrypt --dry-run`, then `settings:reencrypt`, moves them to the new marker. Key and cipher rotation steps: README, "Encryption format and key rotation".

The `create_settings_table` migration gains a nullable `updated_by` column (string(36)) and its `settings_updated_by_index`. The migration file name is unchanged, so `migrate` does not apply it to an existing database. Recreate the database (`php artisan migrate:fresh`) before the stable release; do not add a product migration for changes made to a create migration before 1.0. Back up settings with `settings:export` first if they must survive; archives do not carry `updated_by`.

The same create migration now uses NO PAD binary collations on MySQL (`utf8mb4_0900_bin`) and MariaDB (`utf8mb4_nopad_bin`), and stores `created_at` and `updated_at` as non-null `dateTime` with no database default. Package writers always set both; a product that inserts into `settings` directly must set them in UTC. An archive taken from a beta database can carry null stamps: `settings:import` restores those rows with the restore time. A beta database created with `utf8mb4_bin` or `TIMESTAMP` columns must be recreated; an in-place collation change would silently change uniqueness behaviour and a `TIMESTAMP` conversion would carry the server's time zone. Deleting and re-adding columns is not a supported upgrade path before 1.0.

`settings.migrations.load` now reads `SETTINGS_MIGRATIONS_LOAD` (default `true`). A config published from a beta keeps its literal; replace it with `env('SETTINGS_MIGRATIONS_LOAD', true)` to switch it per environment. A published config whose `migrations` section is empty or lacks `load` takes the shipped, env-resolved value.

Run `php artisan settings:check` after upgrading: it fails while the column is missing, because writes and erasure need it.

Writes record the actor's public UUID, never the internal user key. By default that is the `public_id` of the user on the default guard; console, queue and system writes, and users without a UUID `public_id`, store NULL. A product with API-key, MCP or other non-guard writers binds its own `Qiick\Settings\Contracts\SettingsActorResolverContract`. The eraser clears the erased user's public ID from rows they last wrote in other scopes and counts them as `anonymised`. Products with their own erasure report checks should expect a non-zero `anonymised` count.

Wire `Qiick\Settings\Export\SettingsExporter` into the product's GDPR export orchestrator next to the eraser. Its `export($userId, $userPublicId, $publicIds = [], $organisationId = null)` return shape is documented in [public-api.md](docs/public-api.md#erasure-and-gdpr-export); store names match `ErasureReport` and the method is read-only. Own-scope rows carry the person's public UUID as `scope_id` and include own secrets as `"value": {"value": null, "secret": true}` (there is no flat `secret` field), also for a declared secret whose row lacks the `encryption` marker, and with `metadata` null on every secret row; `cache:settings` is always listed with no rows, because the export reads durable data from the table only; rows the person only authored elsewhere are reduced to their natural key and `updated_at`. With an organisation ID, the export and the eraser narrow to that organisation's rows (see the organisations bullet above).

## 0.1.0-beta.1 to 0.1.0-beta.2

No public API, configuration or schema change since `0.1.0-beta.1`: an application on the beta needs no database refresh. Install from Packagist (`composer require qiick/laravel-settings:^0.1@beta`, which resolves `0.1.0-beta.2`) and remove the `repositories.qiick-settings` VCS entry the first beta needed.

Wire `Qiick\Settings\Erasure\SettingsEraser` into the product's erasure orchestrator for full user erasures (see the README). Products that keep their own settings storage until adoption move it to the package before the stable release.

## 0.1.0-beta.1

This is the first release. On a fresh database, install the package, register the application's `SettingsSchemaContract` implementations, and run `php artisan migrate`. The migrations create the `settings` table and seed all 64 write-lock rows. Run `php artisan settings:check` and `php artisan settings:verify` before deploying.

For a pre-release product adopting the package schema, move the existing definitions, defaults and secret declarations into tagged `SettingsSchemaContract` implementations. Move storage calls to `SettingsContract::set()` and the typed readers. Keep the product's authorization policies and domain methods in the product.

Back up the existing settings before replacing a product-owned create migration. A database built from the package migrations must contain only one create migration for the `settings` table. Move settings from the old schema using the product's migration plan. If the old store already works with `settings:export`, run it before replacing the schema and restore the archive into the empty `settings` table under the same `APP_KEY`. Run `settings:import <file> --dry-run` before restoring, then verify the restored rows.

## Adopting settings in externa 1.x

Adopt the package after its first stable release.

Keep the existing `settings` table and set `settings.migrations.load` to `false`. Use `scope_ref` as `settings.columns.scope_id` and register `project` as an instance-like scope. Switch all settings readers and writers to the canonical string reference before adoption and allow inserts to omit the old numeric column.

Use an additive product migration for the new settings columns (including the nullable `updated_by` string(36) and its index) and the internal `settings_write_locks` table. Seed that table with IDs 0 through 63 before enabling settings writes. Preserve the existing scope reference uniqueness and follow the product's encrypted-value backfill and verification plan. See the [reference schema](docs/reference-schema.md).
