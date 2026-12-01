# Public API

## Classes

Laravel discovers the package's provider through Composer.

- `Qiick\Settings\Definition` (class)
- `Qiick\Settings\Erasure\ErasureReport` (class)
- `Qiick\Settings\Erasure\OrganisationScopeUnsupportedException` (class)
- `Qiick\Settings\Erasure\SettingsEraser` (class)
- `Qiick\Settings\Export\SettingsExporter` (class)
- `Qiick\Settings\Events\SettingsUpdatedEvent` (class)
- `Qiick\Settings\Events\SubjectErasedEvent` (class)
- `Qiick\Settings\ScopeRef` (class)
- `Qiick\Settings\ScopeRegistry` (class)
- `Qiick\Settings\Secret` (class)
- `Qiick\Settings\Contracts\SettingsActorResolverContract` (interface)
- `Qiick\Settings\Contracts\SettingsContract` (interface)
- `Qiick\Settings\Contracts\SettingsSchemaContract` (interface)
- `Qiick\Settings\SettingTypeMismatchException` (class)
- `Qiick\Settings\StaleSettingException` (class)
- `Qiick\Settings\UndecryptableSettingException` (class)
- `Qiick\Settings\Testing\ArraySettingsSchema` (class)

`ScopeRef` exposes its scope name and identifier as readonly strings. Use `instance()` for instance settings, `organisation($uuid)` for an organisation, and `user($user)` for a user. An organisation UUID is normalized to lowercase.

Register a custom scope on the application's `ScopeRegistry` before passing its name to `ScopeRef::of()`. An instance-like scope uses the empty identifier. Other identifiers must fit in the 36-character scope ID column. Scope names and identifiers exclude trailing spaces to preserve identity across database engines.

Declare types with `Definition::bool()`, `int()`, `float()`, `string()`, `json()` or `enum()`. The fluent methods `in()`, `scopes()`, `default()` and `secret()` return a new definition. Defaults are described in the [README](../README.md#declaring-settings).

Tag `SettingsSchemaContract` implementations with `SettingsSchemaContract::class` in the Laravel container. The combined schemas can declare a key once and must use registered scopes.

`Secret::reveal()` returns plaintext to the caller. Normal string, JSON, debugger and PHP serialization representations redact the value.

`SettingsContract` typed reads throw `InvalidArgumentException` for an undeclared key, a getter or enum class that differs from the definition, or a scope the definition does not allow. For a valid read, a missing value uses the declared default. An invalid stored non-secret value also uses the declared default and reports `SettingTypeMismatchException`.

`SettingsContract::revision($group, $scope)` returns the maximum revision stored for the group in that scope. An empty group starts at zero. Writes and clears advance the revision monotonically. Pass the last revision read to `set()` when saving a group edit. A conditional write accepts one group. A stale revision raises `StaleSettingException`.

`set()` and `forget()` dispatch one `SettingsUpdatedEvent` per changed group after the outer transaction commits. The event carries the scope, group and written key names. Listeners read settings through the typed API if they need the new values.

`SettingsActorResolverContract::actorPublicId()` names who is writing: a public UUID, or null for console, queue and system writes. `set()` and `forget()` store it lowercased in `settings.updated_by` and reject any other value with `InvalidArgumentException`. The default reads the UUID `public_id` of the user on the default guard and records null without one. A product whose writes also come from API keys, MCP clients or other guards binds its own implementation in the container.

### Erasure and GDPR export

`SettingsEraser::erase($userId, $userPublicId, $mode, $publicIds = [], $identifiers = [], $organisationId = null, $dryRun = false)` accepts the fleet erasure arguments. Both `delete` and `anonymise` delete user settings matched by their canonical string scope ID and clear `updated_by` on other rows the user last wrote, matched by `$userPublicId`, reported as `anonymised` in the `settings` store. Passing an organisation ID raises `OrganisationScopeUnsupportedException`, including in dry runs. A dry run returns the counts without modifying either store. A real run forgets the user's `cache:settings` memo after the outer commit and dispatches one `SubjectErasedEvent` containing only the counts and reason codes in `ErasureReport`.

`SettingsExporter::export($userId, $userPublicId, $publicIds = [], $organisationId = null)` is the GDPR Art. 15 / 20 counterpart. It takes the same subject identifiers and trust boundary as the eraser (no mode or dry run is needed for a read), and returns the same two store names the eraser reports:

```json
{
  "settings": {
    "basis": "observed",
    "rows": [
      {
        "scope": "user",
        "scope_id": "e8c6c069-4527-41da-9483-c65bbdad5d6b",
        "group": "app",
        "key": "profile",
        "value": "{\"theme\":\"dark\"}",
        "metadata": "{\"source\":\"settings-ui\"}",
        "revision": 3,
        "created_at": "2026-11-30 09:00:00",
        "updated_at": "2026-11-30 09:00:00",
        "updated_by": "e8c6c069-4527-41da-9483-c65bbdad5d6b"
      },
      {
        "scope": "user",
        "scope_id": "e8c6c069-4527-41da-9483-c65bbdad5d6b",
        "group": "credentials",
        "key": "token",
        "value": {"value": null, "secret": true},
        "metadata": null,
        "revision": 2,
        "created_at": "2026-11-30 09:00:00",
        "updated_at": "2026-11-30 09:00:00",
        "updated_by": "e8c6c069-4527-41da-9483-c65bbdad5d6b"
      },
      {
        "scope": "instance",
        "scope_id": "",
        "group": "app",
        "key": "maintenance_message",
        "updated_at": "2026-11-30 09:00:00"
      }
    ]
  },
  "cache:settings": {
    "basis": "observed",
    "rows": []
  }
}
```

Both stores are `observed`: the package cannot tell whether an application or the person supplied a value, so the export serves an access request in full and leaves the portability decision to the operator. Rows in the person's own `user` scope are exported in full with `scope_id` set to the person's public UUID. Rows the person only authored in another scope carry only `scope`, `scope_id`, `group`, `key` and `updated_at`: their value and metadata can belong to the other owner, so they are omitted just as erasure leaves the row and only clears the authorship reference. `scope_id` is the empty string for instance-like scopes and a lowercased UUID for organisation scopes; user keys and custom scope identifiers can be internal and are emitted as null. A secret in the person's own scope is disclosed as `"value": {"value": null, "secret": true}` with no ciphertext, so Art. 15 can see that it exists. A row is a secret when its `encryption` marker is set or its key is declared `->secret()`, so a legacy row of a declared secret stored without the marker is never exported in plaintext. A secret row's `metadata` is null: product metadata can hold a digest of the secret. An `updated_by` reference to another person on an own-scope row is emitted as null. `value` and `metadata` are otherwise JSON-encoded strings; timestamps are the UTC values stored by the writer. Internal row IDs are never exported. The exporter takes no lock, writes nothing and dispatches no event. An organisation ID raises `OrganisationScopeUnsupportedException`, and an invalid public UUID raises `InvalidArgumentException`. Durable data comes from the `settings` table only: the `cache:settings` store is always listed with no rows, because the memo is a per-process copy of committed rows and the export never reads it. The store stays in the result so its names match the eraser's, which still forgets the memo. There are no persistent cache keys: memo identities are process-local, so no version segment is needed.

`SettingsUpdatedEvent` carries only the scope, group and key names of a write, never an internal row ID. Together with the export and erasure payloads, every identifier crossing a product boundary is a public UUID.

## Configuration

Publish `config/settings.php` with the `settings-config` tag.

- `settings.migrations.load` controls whether Laravel discovers the package migrations. Reads `SETTINGS_MIGRATIONS_LOAD` and defaults to `true`.

Every nested key missing from a published copy takes the shipped value, including the env-resolved `migrations.load`, so an older `'migrations' => []` still honours `SETTINGS_MIGRATIONS_LOAD`.
- `settings.columns.scope_id` names the canonical string scope identifier column. Defaults to `scope_id`.
- `settings.columns.legacy_scope_id` names an optional numeric identifier column to keep in sync. Defaults to `null`.
- `settings.encryption.strict` controls whether `secret()` throws `UndecryptableSettingException` on invalid ciphertext. Defaults to `true`. When false, an undecryptable secret is treated as absent.

## Commands

- `settings:check` validates configuration and tagged schemas, the storage tables, and the complete set of lock IDs from 0 through 63. It exits nonzero on failure.
- `settings:verify` checks stored keys, scopes, types and secret encryption against the declared settings. Its output contains row counts.
- `settings:reencrypt [--dry-run]` moves rows under a previous Laravel key, an old cipher or the legacy `laravel-v1` marker to the current `v2:<cipher>:<key id>` marker. Dry run counts eligible rows.
- `settings:export` writes a JSON backup to stdout, including in quiet mode. Every secret must be readable with the current Laravel key. An undeclared key prevents export and the command identifies its storage row by ID.
- `settings:import <file> [--dry-run]` validates a JSON backup and restores it in a single transaction on an empty `settings` table. Dry run validates the file.

The backup has a top-level integer `version` of `1` and a `settings` list. Rows contain the canonical scope reference, group, key, JSON value, encryption marker, revision, metadata and UTC timestamps. Protect the file as a database backup. It contains secrets encrypted under the exporting application's `APP_KEY`.

## Storage

When `settings.migrations.load` is enabled, the package creates the `settings` and `settings_write_locks` tables. See the [reference schema](reference-schema.md).

## Deprecation policy

Starting with 1.0.0, public APIs are versioned using Semantic Versioning. A deprecation in a minor release includes a migration path in the upgrade guide and changelog. The deprecated API remains available until the next major release. Classes marked `@internal` may change as the implementation evolves.

Adding a method to `SettingsContract`, `SettingsSchemaContract` or `SettingsActorResolverContract` is a breaking change: applications implement these interfaces, so the change requires a major release even when the new method has a default implementation in the package. The same rule applies to any other contract an application may implement.
