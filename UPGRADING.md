# Upgrading

Public APIs can change during the 0.x pre-releases. Review the notes for the version you are installing or upgrading to.

Before the first release candidate, schema changes can update a table's original create migration. Migrations included in the release candidate are immutable.

## 1.0.0-rc.8 to 1.0.0-rc.9

Run `composer update qiick/laravel-settings`. There is no schema, migration or config change, and no public class or method signature changes.

**`ScopeRef::organisationKey()`.** The method is now documented as `@internal`. It returns the organisation storage key for a scope and is not part of the supported public API. Stop calling it from product code; the scope factories, `scope`, `id`, and `organisationId` remain public.

**Erasure deadlock errors.** When erasure runs inside the caller's transaction and hits a deadlock, `SettingsEraser::erase()` now throws `Could not erase user settings.` instead of Laravel's database exception. That message repeated SQL and the person's public UUID. Update code or tests that match the old exception text.

## 1.0.0-rc.7 to 1.0.0-rc.8

Run `composer update qiick/laravel-settings`. There is no schema, migration or config change, and no public class or method signature changes.

**Undeclared key errors.** A typed read of an undeclared key still throws `InvalidArgumentException`. The message is still `Setting <key> is not declared.` for a printable key of at most 191 characters. Any other key now gets `The settings key is not declared.`. Update code or tests that match the message text.

**Person exports.** `SettingsExporter::export()` reads from the write connection, so with read replicas it now loads the primary database. The return shape is unchanged.

**Revisions after erasure.** Erasing a user, or deleting an organisation, removes the revision rows of the affected user and custom scopes. If the same scope and group are written again, the revision starts over, so an old form can match the new revision. Invalidate forms opened before the erasure and require a fresh read before the next save. See [Revision checks after erasure](docs/public-api.md#revision-checks-after-erasure).

**Organisation-bound scopes.** Before you build a scope with `userInOrganisation()`, `inOrganisation()` or `of()`, check that the caller may access both the owner and the organisation. An inheriting read, `secret()` included, can return the organisation's value.

**Host application checks.** The package does not limit a value's size or check that a scope's owner exists, and database exceptions from failed writes can contain setting values and user UUIDs. Validate request input, take the owner from an authorised record, and sanitise those exceptions before you log or return them. Run the eraser and organisation deletion near the end of short transactions. See the [public API](docs/public-api.md).

## 1.0.0-rc.6 to 1.0.0-rc.7

Run `composer update qiick/laravel-settings`. There is no schema, migration or config change.

**Erasures that ran on `1.0.0-rc.5` or older.** Those releases do not know the `settings_group_revisions` table. If one of them erased a user or deleted an organisation after the table existed (on a node that was not updated yet during a rolling deploy, or after a rollback), the user's UUID is still in that table. Once every node runs the new release, repeat those erasures, or remove all such rows at once:

```sql
DELETE FROM settings_group_revisions
WHERE scope <> 'organisation'
  AND (scope = 'user' OR organisation_key <> '')
  AND NOT EXISTS (
    SELECT 1 FROM settings
    WHERE settings.scope = settings_group_revisions.scope
      AND settings.scope_id = settings_group_revisions.scope_id
      AND settings.organisation_key = settings_group_revisions.organisation_key
      AND settings."group" = settings_group_revisions."group"
  );
```

On MySQL and MariaDB, write `` `group` `` instead of `"group"`. With a custom `settings.columns.scope_id`, use that name in `settings.scope_id`. The statement keeps the revisions of groups that still have settings, and those of an organisation's own groups.

**Blank environment values.** `SETTINGS_MIGRATIONS_LOAD=` and `SETTINGS_ACCEPT_LEGACY_SECRETS=` without a value now mean the default. They stopped the boot before.

**`settings:verify` output.** The command now prints one JSON line for each failing row before the counts. The exit codes are unchanged. Update scripts that parse the output. For a user scope, `scope_id` is the user's `public_id`, so treat stored output as personal data.

**Writes that race an erasure.** On MySQL and MariaDB, a `set()` or `forget()` that waits for an erasure now succeeds after it instead of failing, as on the other engines, and stores new data. Stop the user's writes before you call the eraser: see [Erasure and GDPR export](docs/public-api.md#erasure-and-gdpr-export).

## 1.0.0-rc.5 to 1.0.0-rc.6

**Before you upgrade, run `php artisan settings:verify` on `1.0.0-rc.5`.** The new version no longer reads secrets in the legacy `v2` and `laravel-v1` formats. If the command reports secrets without row binding, run `php artisan settings:reencrypt` on `1.0.0-rc.5` and verify again. Release candidates only write `v3`, so this affects stores that started on a beta or that a product adopted. If you have already upgraded, follow [Legacy secrets](#legacy-secrets).

Then run `composer update qiick/laravel-settings`, `php artisan migrate` before the new code serves requests, and `php artisan settings:check`.

**Group revisions table.** The new migration creates `settings_group_revisions` and changes no existing row. Existing groups keep their revision without a backfill, and the previous release keeps working on the migrated database, so a rollback of the code needs no schema change. Erasures that the previous release runs on the migrated database leave rows in the new table: see [the next section up](#100-rc6-to-100-rc7). During a rolling deploy on MySQL or MariaDB, avoid `set()` with `expectedRevision` inside your own transaction: a transaction that read settings before a writer on the previous release committed can miss that writer's revision.

**Product-managed tables.** A product with `settings.migrations.load` set to `false` adds the table in its own migration. Copy the [package migration](database/migrations/2026_12_24_000000_create_settings_group_revisions_table.php). The column is always `scope_id` here, whatever `settings.columns.scope_id` names.

**Erasure and GDPR export.** `ErasureReport::$stores` and `SettingsExporter::export()` gain the store `settings_group_revisions`. Update orchestrators and tests that compare the store names or total counts exactly.

**Stricter checks.** A `settings.migrations`, `settings.columns` or `settings.encryption` section that is not an array now stops the boot. `settings:check` fails without a usable `APP_KEY` when a schema declares a secret. `settings:import` refuses an archive that repeats a top-level member.

**Writes.** `set()` refuses a `json` value nested deeper than 31 levels. Deeper values that are already stored still read. On MySQL and MariaDB, a write lock that another transaction holds past the lock wait timeout throws a `RuntimeException`, and the call can be retried.

**Settings memo.** Values that one `SettingsContract` instance has read expire after five seconds. A request that runs longer can see a new value part way through.

## 1.0.0-rc.4 to 1.0.0-rc.5

Run `composer update qiick/laravel-settings`. There is no schema or migration change.

**Environment booleans.** `SETTINGS_MIGRATIONS_LOAD` of `0` or `1` is accepted as `false` or `true`. Laravel's `env()` leaves those strings uncast; boot and `settings:check` previously failed with `settings.migrations.load must be a boolean.`

**JSON decoder.** Typed reads, `secret()`, `settings:verify` and `settings:reencrypt` decode stored JSON with the package decoder. A host `Json::decodeUsing()` callback cannot rewrite those reads.

**Secret presence.** `forEdit()` reports `has_<secret>` only when that scope's ciphertext decrypts. Copied v3 ciphertext no longer looks present. A missing `APP_KEY` keeps the rest of the edit payload and reports the secret as absent.

**Archive BOM.** `settings:import` accepts a UTF-8 BOM at the start of the archive file.

## 1.0.0-rc.3 to 1.0.0-rc.4

Run `composer update qiick/laravel-settings`. There is no schema or migration change.

**Boolean reads.** `SettingsContract::bool()` still returns `bool`. When the definition has no default, or the default is null, `bool()` reads a missing value as `false` while `all()` returns `null`.

**Empty JSON objects.** A JSON setting stored as `{}` still reads as `[]` from `array()`, `all()` and `forEdit()`, the same as an empty list.

**Out-of-range JSON numbers.** A stored number outside the finite float range now reads as the declared default and reports `SettingTypeMismatchException`. Run `php artisan settings:verify` to identify affected rows and correct their values in the application.

**Archive integers.** Export and import keep JSON integers beyond `PHP_INT_MAX` as the stored digits. Upcasters still receive the model-decoded value, which can round those integers to floats.

**Custom scope column from rc.1.** `1.0.0-rc.1` allowed a custom `settings.columns.scope_id` while package migrations were enabled. From `1.0.0-rc.2` onward, boot rejects that combination. A product that still uses a custom column must set `settings.migrations.load` to `false` and manage the settings tables. See [Adopting settings in externa 1.x](#adopting-settings-in-externa-1x).

## 1.0.0-rc.2 to 1.0.0-rc.3

Run `composer update qiick/laravel-settings`. There is no config, schema or migration change.

**Export row shape.** `SettingsExporter::export()` rows now hold only scalar or null cells (the fleet export contract, which freezes at 1.0):

- `value` and `metadata` are JSON text, not decoded objects and lists. Pass them to `json_decode()` where the product needs the structure. Text that is not valid JSON is exported as `null`.
- An own secret is `"value": null` with `"is_secret": true`, not the nested `{"value": null, "secret": true}`. Own-scope rows always carry `is_secret`.

Update the product's export orchestrator, its tests and any consumer of the export file. The store names and the `basis` value are unchanged.

## Upgrading from a beta

Published betas used disposable databases. Laravel records migration file
names, so `php artisan migrate` will not replay a create migration that ran
on a beta.

1. Select the disposable beta database in the application's configuration.
   `php artisan migrate:fresh --seed` drops **every** table on that connection.
   To keep settings values, first use the beta version to run
   `php artisan settings:export > settings.json`. Protect the archive and
   preserve the keys used to encrypt its secret values. If the archive has
   user-scope rows, record the mapping from the old scope IDs to the intended
   owners before resetting the database.
2. Run `php artisan migrate:fresh --seed` with the new package installed. If
   you saved an archive, replace each beta user-scope `scope_id` with the
   intended owner's verified lowercase `public_id` in the destination
   database. Stop on any missing or ambiguous match. Validate the archive with
   `php artisan settings:import settings.json --dry-run` and restore it with
   `php artisan settings:import settings.json`.
3. Before serving traffic, run `php artisan settings:check` to check the live
   schema and cipher configuration. Follow [Legacy secrets](#legacy-secrets) to
   upgrade any restored legacy secrets, then `php artisan settings:verify` to
   verify the stored values.

New writes require AES-256-CBC or AES-256-GCM. If the beta used AES-128, the
disposable reset can reseed those secrets under AES-256. To retain them, use
a trusted product migration to read with the original cipher and key and
rewrite through the new settings API under AES-256 without persisting
plaintext. Laravel may reject an AES-128 key in `APP_PREVIOUS_KEYS` under
an AES-256 cipher because the key lengths differ.

If the product owns populated tables, keep the data and follow the
[product-owned migration steps](#adopting-settings-in-externa-1x).

## Legacy secrets

Secrets in the `v2` and `laravel-v1` formats are refused from `1.0.0-rc.6` on. They are encrypted with the plain `APP_KEY`, like every other value the application encrypts, so the package cannot tell a stored settings secret from a value that was copied into the row. Only betas and stores that a product adopted hold these formats: every release candidate writes `v3`.

Before the upgrade, run `php artisan settings:verify`. If it reports secrets without row binding, you can run `php artisan settings:reencrypt` on the old version and skip the steps below. After the upgrade, `settings:verify` reports such rows as refused. To upgrade them:

1. Check that you expect each row. Compare `SELECT scope, scope_id, "group", "key", updated_at FROM settings WHERE encryption = 'laravel-v1' OR encryption LIKE 'v2:%'` (use backticks on MySQL and MariaDB) with the secrets you stored before the upgrade. Treat an unexpected row as tampering and enter that secret again.
2. Set `SETTINGS_ACCEPT_LEGACY_SECRETS=true` and rebuild the configuration cache.
3. Run `php artisan settings:reencrypt --dry-run`, then `php artisan settings:reencrypt`.
4. Remove the variable, rebuild the configuration cache and run `php artisan settings:verify`.

The same steps apply before importing an archive that holds legacy secrets.

## Write lock table

Laravel's `schema:dump` may restore `settings_write_locks` empty, and the `DatabaseTruncation` testing trait may empty it between tests. Keep the table in the schema dump. The package creates the buckets it needs on the first write, so either workflow can start with an empty lock table. If a lock row cannot be acquired, ensure the runtime connection can insert and update the table and that `id` is its primary key. Use `php artisan settings:check` to inspect the live schema and flag out-of-range bucket IDs.

## Code-quality renames for 1.0

These class and namespace changes are already on `develop`. They preserve behaviour, configuration keys and Artisan command signatures. No deprecated aliases ship, so beta adopters must update imports, type hints and container bindings:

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

## 0.1.0-beta.2 to the 1.0 release candidate

- **Scope ID writes (pre-RC).** Remove `settings.columns.legacy_scope_id` from published config. Writes and archive restores use the canonical string identifier in `settings.columns.scope_id`. The column now holds up to 64 characters. Use the user's `public_id` UUID for `ScopeRef::of('user', $id)`. The user factories read `public_id` on the supplied user. If you enabled the bridge on a product-owned table, back up the table, backfill user scopes from a verified user mapping, and switch readers and writers to the canonical column. Make sure inserts can omit the old numeric column.

- **Organisations, value versions and history (pre-RC).** `create_settings_table` gains `organisation_id`, `value_version` and the generated `organisation_key`, and the unique key becomes `(scope, scope_id, organisation_key, group, key)`: recreate the database. A product that owns an adopted table adds the three columns and replaces the unique index the same way before deploying; `settings:check` fails until it has. `OrganisationScopeUnsupportedException` is gone: `SettingsEraser` and `SettingsExporter` now honour an organisation ID, so an orchestrator that relied on the exception for organisation-scoped requests must expect the narrowed run instead. A product that wants settings history binds `SettingsChangeRecorderContract` or installs `qiick/laravel-audit`.

- **Versioned secret encryption.** New or updated secrets carry `encryption = v3:<cipher>:<key id>` and authenticate their row identity. On an existing schema with `string(255)` for `encryption`, deploy the v3-capable package to all readers and writers before resuming writes with it. While the legacy key and cipher are available, turn on `settings.encryption.accept_legacy` as described in [Legacy secrets](#legacy-secrets) and run `php artisan settings:reencrypt --dry-run`, `php artisan settings:reencrypt`, and `php artisan settings:verify`. These commands upgrade v2 and `laravel-v1` rows in place. A previous package version cannot read v3 payloads. Keep a backup made before deploying v3 if rollback to that version is required. See the [key and cipher rotation steps](README.md#encryption-format-and-key-rotation).

- **Edit payloads.** Rename any non-secret `has_<secret key>` setting that shares a group and scope with that secret. The deploy check rejects the collision.

The `create_settings_table` migration gains a nullable `updated_by` column (string(36)) and its `settings_updated_by_index`. The migration file name is unchanged, so `migrate` does not apply it to an existing database. Follow [Upgrading from a beta](#upgrading-from-a-beta) to rebuild the disposable database. Export settings first if they must survive. Archives omit `updated_by`.

The same create migration now uses NO PAD binary collations on MySQL (`utf8mb4_0900_bin`) and MariaDB (`utf8mb4_nopad_bin`), and stores `created_at` and `updated_at` as non-null `dateTime` with no database default. Package writers always set both; a product that inserts into `settings` directly must set them in UTC. An archive taken from a beta database can carry null stamps: `settings:import` restores those rows with the restore time. A beta database created with `utf8mb4_bin` or `TIMESTAMP` columns must be recreated; an in-place collation change would silently change uniqueness behaviour and a `TIMESTAMP` conversion would carry the server's time zone. Product-owned tables follow the migration steps below.

`settings.migrations.load` now reads `SETTINGS_MIGRATIONS_LOAD` (default `true`). A config published from a beta keeps its literal; replace it with `env('SETTINGS_MIGRATIONS_LOAD', true)` to switch it per environment. A published config whose `migrations` section is empty or lacks `load` takes the shipped, env-resolved value.

Run `php artisan settings:check` after upgrading. The live schema check requires `updated_by`, its index, and the wider `scope_id` and `encryption` columns.

Writes record the actor's public UUID, never the internal user key. By default that is the `public_id` of the user on the default guard; console, queue and system writes, and users without a UUID `public_id`, store NULL. A product with API-key, MCP or other non-guard writers binds its own `Qiick\Settings\Contracts\SettingsActorResolverContract`. The eraser clears the erased user's public ID from rows they last wrote in other scopes and counts them as `anonymised`. Products with their own erasure report checks should expect a non-zero `anonymised` count.

Wire `Qiick\Settings\Export\SettingsExporter` into the product's GDPR export orchestrator next to the eraser. Its `export($userId, $userPublicId, $publicIds = [], $organisationId = null)` return shape is documented in [public-api.md](docs/public-api.md#erasure-and-gdpr-export); store names match `ErasureReport` and the method is read-only. Own-scope rows carry the person's public UUID as `scope_id` and hold only scalar or null cells: `value` and `metadata` are JSON text to pass to `json_decode()`, and an own secret is `"value": null` with `"is_secret": true` (an orchestrator that read the earlier nested `value.secret` or decoded objects reads these cells instead), also for a declared secret whose row lacks the `encryption` marker, and with `metadata` null on every secret row; `cache:settings` is always listed with no rows, because the export reads durable data from the table only; rows the person only authored elsewhere are reduced to their natural key and `updated_at`. With an organisation ID, the export and the eraser narrow to that organisation's rows (see the organisations bullet above).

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

Use an additive product migration for the new settings columns (including the nullable `updated_by` string(36) and its index) and the internal `settings_group_revisions` and `settings_write_locks` tables. Use `string(64)` for the canonical scope ID column and `string(255)` for `encryption`. The package creates missing lock rows as it writes. Preserve the existing scope reference uniqueness and follow the product's encrypted-value backfill and verification plan. See the [reference schema](docs/reference-schema.md).
