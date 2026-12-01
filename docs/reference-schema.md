# Reference schema

## `settings`

The package identifies a setting by `(scope, scope_id, group, key)`. The bigint row ID is internal.

| Column | Type | Default and nullability |
| --- | --- | --- |
| `id` | bigint primary key | Auto-increment |
| `scope` | string(32) | Required |
| `scope_id` | string(36) | Required, defaults to the empty string |
| `group` | string(64) | Required |
| `key` | string(191) | Required |
| `value` | JSON | Nullable. Secrets store ciphertext as a JSON string |
| `encryption` | string(64) | Nullable. `v2:<cipher>:<key id>` names the cipher and key fingerprint; `laravel-v1` is a legacy bare Laravel payload |
| `revision` | unsigned integer | Required, defaults to 1 |
| `metadata` | JSON | Nullable |
| `updated_by` | string(36) | Nullable. Lowercase public UUID of the actor of the last write (from `SettingsActorResolverContract`); NULL for console, queue and system writes. Never an internal user key |
| `created_at`, `updated_at` | dateTime | Required, UTC. No database default: the writer supplies `Date::now('UTC')`; an archive row without stamps is restored with the restore time |

`settings_scope_unique` covers the natural key and its `(scope, scope_id, group)` prefix supports group lookups. On MySQL the table uses `utf8mb4_0900_bin` and on MariaDB `utf8mb4_nopad_bin`; both are NO PAD binary collations, so trailing spaces are part of the identity just as they are on PostgreSQL and SQLite. `utf8mb4_bin` is PAD SPACE and must not be used here. Scope IDs identify different owner types and have no foreign key. `settings_updated_by_index` serves `updated_by`, which has no foreign key either: the package does not own the users table.

All date columns are `dateTime`, never MySQL `TIMESTAMP`: a `TIMESTAMP` column would carry a session time-zone default and stop working after 2038. Writers supply UTC explicitly, and the package tests the column types on every supported engine.

`SettingsContract::set()` and `forget()` record `updated_by`; key rotation and erasure do not, because they change no value. Archives do not carry it, so a restored row starts with NULL. The archive's version-1 shape predates `updated_by` and stays fixed: adding the column to a backup would break restoring older backups, while the field is provenance rather than a setting value a person provided. The eraser matches the person's public ID and sets it to NULL on every row they last wrote outside their own user scope. `settings:check` fails when the column is missing.

No `schema_version` column is added. Every row's format is already versioned by `encryption` for ciphertext, `revision` for the group's write sequence, and the archive's top-level `version`; there is no planned consumer for another version field, and adding one before 1.0 would be an unused column in a frozen schema. A new format can extend `encryption` or the archive version without a migration.

Every write assigns the next group revision to each changed key. Clearing a setting stores SQL NULL and retains its row and revision. Reads then use the declared default. The group's maximum revision advances monotonically across ordinary writes and clears.

## `settings_write_locks`

The internal table has one small unsigned integer primary key, `id`. The create migration seeds the 64 IDs from 0 through 63. These are shared lock buckets and contain no group or user data.

The writer hashes each `(scope, scope_id, group)` to a bucket, takes all relevant locks in ascending ID order, and reads the current revision in the same transaction. PostgreSQL, MySQL and MariaDB lock bucket rows with `SELECT … FOR UPDATE`. SQLite obtains the write reservation before reading group revisions, including when the writer joins an enclosing transaction.

Applications that disable package migrations supply both tables. See the [externa adoption notes](../UPGRADING.md#adopting-settings-in-externa-1x).
