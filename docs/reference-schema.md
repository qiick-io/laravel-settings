# Reference schema

## `settings`

The package identifies a setting by `(scope, scope_id, organisation_key, group, key)`. The bigint row ID is internal.

| Column | Type | Default and nullability |
| --- | --- | --- |
| `id` | bigint primary key | Auto-increment |
| `scope` | string(32) | Required |
| `scope_id` | string(64) | Required, defaults to the empty string. Lowercase public UUID for `user` and `organisation` scopes |
| `organisation_id` | uuid | Nullable, indexed. The organisation the row belongs to: the scope's own id for `organisation`, the organisation of a per-organisation scope (`ScopeRef::userInOrganisation()`), NULL otherwise. Lowercase |
| `group` | string(64) | Required |
| `key` | string(191) | Required |
| `value` | JSON | Nullable. Secrets store ciphertext as a JSON string |
| `encryption` | string(255) | Nullable. `v3:<cipher>:<key id>` names the cipher and key fingerprint for a row-bound secret. `v2` and `laravel-v1` are legacy formats, refused unless `settings.encryption.accept_legacy` is on |
| `value_version` | smallint | Required, defaults to 1. Internal shape version used when reading stored values |
| `revision` | unsigned integer | Required, defaults to 1 |
| `metadata` | JSON | Nullable |
| `updated_by` | string(36) | Nullable. Lowercase public UUID of the actor of the last write (from `SettingsActorResolverContract`); NULL for console, queue and system writes. Never an internal user key |
| `created_at`, `updated_at` | dateTime | Required, UTC. No database default: the writer supplies `Date::now('UTC')`; an archive row without stamps is restored with the restore time |
| `organisation_key` | string(36), stored generated | `COALESCE(organisation_id, '')`: the unique key never relies on NULL, which every engine treats as distinct |

`settings_scope_unique` covers the natural key and its `(scope, scope_id, organisation_key, group)` prefix supports group lookups; `settings_organisation_id_index` serves erasure and export by organisation. On MySQL the table uses `utf8mb4_0900_bin` and on MariaDB `utf8mb4_nopad_bin`; both are NO PAD binary collations, so trailing spaces are part of the identity just as they are on PostgreSQL and SQLite. `utf8mb4_bin` is PAD SPACE and must not be used here. Scope IDs identify different owner types and have no foreign key. `settings_updated_by_index` serves `updated_by`, which has no foreign key either: the package does not own the users table.

All date columns are `dateTime`, never MySQL `TIMESTAMP`: a `TIMESTAMP` column would carry a session time-zone default and stop working after 2038. Writers supply UTC explicitly, and the package tests the column types on every supported engine.

`SettingsContract::set()` and `forget()` record `updated_by`; key rotation and erasure do not, because they change no value. Archives do not carry it, so a restored row starts with NULL. Archives leave it out because the field is provenance rather than a setting value a person provided. Version 2 of the archive adds `organisation_id` and `value_version`. A version-1 archive restores rows outside any organisation at value version 1. Both versions use public UUIDs in user-scope rows. The eraser matches the person's public ID and sets it to NULL on every row they last wrote outside their own user scope. `settings:check` fails when the column is missing.

No generic `schema_version` column is added. Every row's format is versioned by `encryption` for ciphertext, `value_version` for the value's shape, `revision` for the group's write sequence, and the archive's top-level `version` (2 since organisations and value versions).

Every write assigns the next group revision to each changed key. Clearing a setting stores SQL NULL and retains its row and revision. Reads then use the declared default. The group's revision advances monotonically across ordinary writes and clears, and each row keeps the revision of its last write.

## `settings_group_revisions`

One row per settings group holds its current revision. The primary key `(scope, scope_id, organisation_key, group)` is the group's identity, with the same NO PAD binary collations as `settings` on MySQL and MariaDB.

| Column | Type | Default and nullability |
| --- | --- | --- |
| `scope` | string(32) | Required |
| `scope_id` | string(64) | Required, defaults to the empty string. Always this name, also when `settings.columns.scope_id` renames the column in `settings` |
| `organisation_key` | string(36), indexed | Required, defaults to the empty string. The organisation UUID, or the empty string outside an organisation |
| `group` | string(64) | Required |
| `revision` | unsigned integer | Required, defaults to 0 |
| `generation` | unsigned integer | Required, defaults to 0. Combined with the group counter to produce the revision accepted by `set()` |

A writer creates the row with an insert that ignores duplicates, then locks it by primary key. A locking read of an existing primary key takes no gap lock on InnoDB, so first writes for different owners do not deadlock at `REPEATABLE READ`. For the same reason the writer locks each `settings` row by its full natural key, and only after the row exists.

The group's counter is the larger of this row's `revision` and the maximum `revision` in its `settings` rows. Existing groups start in generation zero and keep their revisions until written. Settings archives store the row counters. Refresh open editors after restoring an archive.

Erasing a user deletes the rows of that user's groups. Deleting an organisation deletes the rows of its user and custom scopes and keeps the organisation's own rows, whose identity is only the organisation UUID. A later write to a recreated group gets a fresh generation.

## `settings_revision_generations`

This internal table has a single auto-incrementing `id`. It allocates a generation on the first tracked write to a user or organisation-bound custom group. Each allocation row is deleted in the same transaction. Keep the sequence with the revisions table in database backups.

## `settings_write_locks`

The internal table has one small unsigned integer primary key, `id`. The create migration seeds the 64 IDs from 0 through 63. These are shared lock buckets and contain no group or user data. Laravel's `schema:dump` can restore the table without its rows, and `DatabaseTruncation` empties it between tests. A writer inserts any missing buckets it needs before locking them. `settings:check` accepts an empty or partially populated lock table and rejects IDs outside the bucket range.

The writer hashes the scope, scope ID, organisation ID (when present) and group to a bucket, takes all relevant locks in ascending ID order, and reads the current revision in the same transaction. PostgreSQL, MySQL and MariaDB lock bucket rows with `SELECT … FOR UPDATE`. SQLite obtains the write reservation before reading group revisions, including when the writer joins an enclosing transaction.

Applications that disable package migrations supply all three tables. See the [externa adoption notes](../UPGRADING.md#adopting-settings-in-externa-1x).
