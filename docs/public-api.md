# Public API

## Classes

Laravel discovers the package's provider through Composer.

- `Qiick\Settings\Actions\DeleteOrganisationSettingsAction` (class)
- `Qiick\Settings\Definition` (class)
- `Qiick\Settings\Erasure\ErasureReport` (class)
- `Qiick\Settings\Erasure\SettingsEraser` (class)
- `Qiick\Settings\Export\SettingsExporter` (class)
- `Qiick\Settings\Events\OrganisationSettingsDeletedEvent` (class)
- `Qiick\Settings\Events\SettingsUpdatedEvent` (class)
- `Qiick\Settings\Events\SubjectErasedEvent` (class)
- `Qiick\Settings\ScopeRef` (class)
- `Qiick\Settings\ScopeRegistry` (class)
- `Qiick\Settings\Secret` (class)
- `Qiick\Settings\Contracts\SettingsActorResolverContract` (interface)
- `Qiick\Settings\Contracts\SettingsChangeRecorderContract` (interface)
- `Qiick\Settings\Contracts\SettingsContract` (interface)
- `Qiick\Settings\Contracts\SettingsSchemaContract` (interface)
- `Qiick\Settings\SettingTypeMismatchException` (class)
- `Qiick\Settings\StaleSettingException` (class)
- `Qiick\Settings\UndecryptableSettingException` (class)
- `Qiick\Settings\Testing\ArraySettingsSchema` (class)
- `Qiick\Settings\Data\SettingChangeData` (class)

`ScopeRef` exposes its scope name and identifier as readonly strings and its organisation as a readonly nullable `organisationId`. Use `instance()` for instance settings, `organisation($uuid)` for an organisation, `user($user)` for a user's global settings and `userInOrganisation($user, $uuid)` (or `->inOrganisation($uuid)` on any identified scope other than `organisation`) for settings that apply inside one organisation. An organisation scope's `organisationId` is its own id. `ScopeRef::of($scope, $id, $organisationId = null)` builds any of them. User scopes take the user’s `public_id` UUID. With `ScopeRef::of('user', $id)`, pass that UUID directly. User and organisation UUIDs are normalized to lowercase. An organisation is identified by its immutable UUID. The scope, scope ID and organisation identify the owner: a user's global settings and their settings in each organisation are separate groups with separate revisions. `ScopeRef::organisationKey()` is internal: it returns the organisation as the storage key holds it.

Register a custom scope on the application's `ScopeRegistry` before passing its name to `ScopeRef::of()`. An instance-like scope uses the empty identifier. Other identifiers must fit in the 64-character scope ID column. Scope names and identifiers exclude trailing spaces to preserve identity across database engines.

Before constructing an organisation-bound scope with `userInOrganisation()`, `inOrganisation()` or `of()`, authorise the caller's access to both the owner and the organisation, for example through a verified membership. An inheriting read, including `secret()`, can return a value stored in the organisation named by that scope.

Declare types with `Definition::bool()`, `int()`, `float()`, `string()`, `json()` or `enum()`. The fluent methods `in()`, `scopes()`, `default()` and `secret()` return a new definition. MySQL may reorder keys in associative arrays stored as JSON objects. Use a list when order matters. A stored empty JSON object reads as `[]`. Defaults are described in the [README](../README.md#declaring-settings).

A definition exposes its `key`, `type` and `enumClass` as readonly properties, and `group()`, `scopeNames()` and `isSecret()` as methods. Its other accessors are internal.

`Definition::inherits()` and `Definition::version()` are internal. See the [1.0 settings revision API decision](decisions/2026-12-03-settings-revision-api-freeze.md).

Tag `SettingsSchemaContract` implementations with `SettingsSchemaContract::class` in the Laravel container. The combined schemas can declare a key once and must use registered scopes. A non-secret key named `has_<secret key>` is reserved if it shares a group and any scope with that secret, because `forEdit()` uses it as a presence flag.

Moving a definition to another group does not move its stored rows. Reads then return the default, `settings:verify` counts the old rows as invalid and `settings:export` refuses them. Read the values before the change and write them again after it. Do not update the `group` column in SQL: a secret is encrypted for its group.

`Secret::reveal()` returns plaintext to the caller. Normal string, JSON, debugger and PHP serialization representations redact the value. An `(array)` cast or `var_export()` cannot be intercepted and shows the ciphertext, the encryption marker and the row identity, never the plaintext.

`SettingsContract` typed reads throw `InvalidArgumentException` for an undeclared key, a getter or enum class that differs from the definition, or a scope the definition does not allow. The message repeats an undeclared key only when the key is printable and at most 191 characters, so request text passed as a key cannot add lines to a log. For a valid read, a missing value uses the declared default. `bool()` returns `bool`: a null boolean default reads as `false`, while `all()` returns `null`. `array()` returns `array|null`. An invalid stored non-secret value also uses the declared default and reports `SettingTypeMismatchException`.

The package checks the type of a value, not its size, and it does not check that the owner a `ScopeRef` names exists: the first write for a new owner adds rows. Validate the length of request input, and take the owner from the signed-in user or from a record the request is authorised for, before you call `set()`. A read or write without a scope uses the instance scope, so pass the scope for every setting that is not instance-wide.

`SettingsContract::revision($group, $scope)` returns the revision of the group in that scope. A group with no stored revision starts at zero. Writes and clears advance the revision. A group holds at most 2,147,483,647 revisions. After that, `set()` and `forget()` throw `OverflowException`. Pass the last revision read to `set()` when saving a group edit. A conditional write accepts one group and raises `StaleSettingException` when the expected revision differs from the current revision. See [Revision checks after erasure](#revision-checks-after-erasure).

A first `forget()` on a key that has never been written creates a row with a null value. If the group had no rows, that write sets its revision to 1.

Call `SettingsContract::revision($group, $scope)` before reading a group when the application needs to invalidate its cached values in the current request or job. Omit the scope for instance settings. If you only need a fresh read, you can discard the returned revision.

Inside the write transaction, `set()` and `forget()` call `SettingsChangeRecorderContract::record(SettingChangeData $change): void` once per written key. The payload includes the scope, scope ID (the owner’s public UUID for user and organisation scopes), organisation, group, key, operation (`created`, `updated` or `cleared`, the constants `SettingChangeData::CREATED`, `UPDATED` and `CLEARED`), old and new stored values, whether it is a secret, the new revision and the actor's public UUID. A secret's non-null values are the string `[redacted]` (`SettingChangeData::REDACTED`). A recorder that throws rolls the write back. A retried transaction calls the recorder again.

Recording is optional. The package registers an internal no-op through `bindIf`. When installed, `qiick/laravel-audit` binds its recorder with `bind` in either package registration order. A product can register its own `SettingsChangeRecorderContract` implementation after both packages. To opt out of recording, bind a product-owned implementation with an empty `record()` method. See the [1.0 settings revision API decision](decisions/2026-12-03-settings-revision-api-freeze.md) for the guarantees for recorder implementations.

If another transaction holds the write lock past InnoDB's lock wait timeout, `set()` and `forget()` throw a `RuntimeException` and the call can be retried.

`set()` and `forget()` dispatch one `SettingsUpdatedEvent` per changed group after the outer transaction commits. The event carries the scope reference, group and written key names. User scope IDs and organisation IDs are lowercase public UUIDs. An instance-like scope carries an empty ID, and custom scope IDs come from the product. Use non-sensitive public identifiers for custom scopes. Listeners read settings through the typed API if they need the new values.

A synchronous listener exception propagates from `set()`, `forget()` or the outer commit after the settings and their revisions are committed. The memo is invalidated for every changed group before dispatch, and a listener exception stops dispatch of any remaining group events in that write.

`SettingsActorResolverContract::actorPublicId()` names who is writing: a public UUID, or null for console, queue and system writes. `set()` and `forget()` store it lowercased in `settings.updated_by` and reject any other value with `InvalidArgumentException`. The default reads the UUID `public_id` of the user on the default guard and records null without one. A product whose writes also come from API keys, MCP clients or other guards binds its own implementation in the container. `updated_by` holds only the actor UUID. The product’s audit integration records the actor type when it needs to distinguish users, API keys and MCP clients.

### Erasure and GDPR export

`SettingsEraser::erase($userId, $userPublicId, $mode, $publicIds = [], $identifiers = [], $organisationId = null, $dryRun = false)` accepts the fleet erasure arguments. Both `delete` and `anonymise` delete user settings matched by their lowercase `$userPublicId` and clear `updated_by` on other rows the user last wrote, matched by `$userPublicId`, reported as `anonymised` in the `settings` store. With an organisation ID (a UUID, else `InvalidArgumentException`), both steps apply only to rows whose `organisation_id` is that organisation: the person's settings in it are deleted and their authorship of its rows cleared, while their global settings and other organisations stay. Revisions of the deleted groups are deleted too and reported as `deleted` in the `settings_group_revisions` store. A dry run returns the counts without modifying any store. A real run forgets the user's `cache:settings` memo after the outer commit and dispatches one `SubjectErasedEvent` containing only the counts and reason codes in `ErasureReport`.

Pass `SettingsEraser::DELETE` or `SettingsEraser::ANONYMISE` as the mode. `ErasureReport` has the readonly properties `package`, `mode`, `dryRun` and `stores`. Each store holds the integers `deleted`, `anonymised` and `kept` and a nullable `reason`. `changed()` returns the sum of the deleted and anonymised counts, and `toArray()` returns the same report with the key `dry_run`.

**Stop the user's writes before you erase them.** The eraser holds the write locks only until its transaction ends. A `set()` or `forget()` that waits for them, or starts later, succeeds on every engine. It stores new settings for the erased user, or their UUID in `updated_by` when they change another scope. Before you call the eraser, block the user's sign-in, end their sessions, revoke their API keys and tokens, and stop their queued jobs. Afterwards, refuse writes for that UUID. If a write may still have run, erase the user again: a second erasure is safe. The same applies to a user's settings in one organisation when you remove them from it.

Call the eraser and organisation deletion action near the end of short transactions, since both hold every settings write lock until the outer commit. Other long-lived processes can serve memoised settings for up to five seconds after either operation commits.

`SettingsExporter::export($userId, $userPublicId, $publicIds = [], $organisationId = null)` is the GDPR Art. 15 / 20 counterpart. Both keep `$userId` and `$publicIds` for fleet signature compatibility and match user scope ownership by `$userPublicId`. Additional IDs and identifiers do not match setting rows. Store person-owned settings in the built-in `user` scope. A product that puts personal data in custom scopes owns erasure and export for those scopes. The export returns the same store names the eraser reports:

```json
{
  "settings": {
    "basis": "observed",
    "rows": [
      {
        "scope": "user",
        "scope_id": "e8c6c069-4527-41da-9483-c65bbdad5d6b",
        "organisation_id": null,
        "group": "app",
        "key": "profile",
        "value": "{\"theme\":\"dark\"}",
        "is_secret": false,
        "metadata": "{\"source\":\"settings-ui\"}",
        "revision": 3,
        "created_at": "2026-11-30T09:00:00Z",
        "updated_at": "2026-11-30T09:00:00Z",
        "updated_by": "e8c6c069-4527-41da-9483-c65bbdad5d6b"
      },
      {
        "scope": "user",
        "scope_id": "e8c6c069-4527-41da-9483-c65bbdad5d6b",
        "organisation_id": null,
        "group": "credentials",
        "key": "token",
        "value": null,
        "is_secret": true,
        "metadata": null,
        "revision": 2,
        "created_at": "2026-11-30T09:00:00Z",
        "updated_at": "2026-11-30T09:00:00Z",
        "updated_by": "e8c6c069-4527-41da-9483-c65bbdad5d6b"
      },
      {
        "scope": "instance",
        "scope_id": "",
        "organisation_id": null,
        "group": "app",
        "key": "maintenance_message",
        "updated_at": "2026-11-30T09:00:00Z"
      }
    ]
  },
  "settings_group_revisions": {
    "basis": "observed",
    "rows": [
      {
        "scope": "user",
        "scope_id": "e8c6c069-4527-41da-9483-c65bbdad5d6b",
        "organisation_id": null,
        "group": "app",
        "revision": 3
      }
    ]
  },
  "cache:settings": {
    "basis": "observed",
    "rows": []
  }
}
```

All stores are `observed`: the package cannot tell whether an application or the person supplied a value, so the export serves an access request in full and leaves the portability decision to the operator. Rows in the person's own `user` scope are exported in full with `scope_id` set to the person's public UUID. Every row carries `organisation_id` (null outside an organisation). Rows the person only authored in another scope carry only `scope`, `scope_id`, `organisation_id`, `group`, `key` and `updated_at`: their value and metadata can belong to the other owner, so they are omitted just as erasure leaves the row and only clears the authorship reference. `scope_id` is the empty string for instance-like scopes and a lowercased UUID for organisation scopes; another user’s UUID and custom scope identifiers are emitted as null to protect the other owner’s identity. Every cell is a scalar or null, the fleet export row contract. A secret in the person's own scope is disclosed as `"value": null` with `"is_secret": true` and no ciphertext, so Art. 15 can see that it exists; `is_secret` is on every own-scope row and tells a withheld secret from a setting whose value is null. A row is a secret when its `encryption` marker is set or its key is declared `->secret()`, so a legacy row of a declared secret stored without the marker is never exported in plaintext. A secret row's `metadata` is null: product metadata can hold a digest of the secret. An `updated_by` reference to another person on an own-scope row is emitted as null. For non-secret rows, `value` and `metadata` are JSON text (a string holding the stored document, so the string setting `dark` is `"\"dark\""` and an object keeps its shape), or null when nothing is stored or the stored text is not valid JSON. The text is the stored document as the database returns it, never decoded and re-encoded, so numbers beyond PHP's integer or float range are not rounded. Spacing and key order can differ between database engines (MySQL reformats JSON columns), so compare decoded values, not the text. Decode it with `json_decode()` to get the value back; pass `JSON_BIGINT_AS_STRING` where large integers matter. Timestamps use RFC 3339 UTC at whole-second precision, including the `updated_at` of authored references. Internal row IDs are never exported. The exporter takes no lock, writes nothing and dispatches no event. An organisation ID narrows the export to rows of that organisation; an invalid public or organisation UUID raises `InvalidArgumentException`. Durable data comes from the `settings` table only: the `cache:settings` store is always listed with no rows, because the memo is a per-process copy of committed rows and the export never reads it. The store stays in the result so its names match the eraser's, which still forgets the memo. There are no persistent cache keys: memo identities are process-local, so no version segment is needed.

### Organisation deletion

When permanently deleting an organisation, resolve `DeleteOrganisationSettingsAction` from Laravel's container and call it in the product's deletion transaction on the settings connection.

```php
$deletedRows = app(\Qiick\Settings\Actions\DeleteOrganisationSettingsAction::class)->execute($organisationPublicId);
```

The action accepts an organisation UUID in either case and returns the number of deleted rows. It takes all settings write locks and deletes settings in the organisation scope and its user and custom scopes. The revision of each of the organisation's own groups stays, advanced by one, so a form opened before the deletion is stale if the UUID is written again. After the outer commit it clears the request or job memo and dispatches one `OrganisationSettingsDeletedEvent`, including when the count is zero. Its payload contains only the lowercase public UUID `organisationId` and the integer `deletedRows`. Products can listen to it to record the deletion. A rollback discards the event. The product authorises the deletion, keeps settings writes for the organisation quiescent during it, and prevents later writes for that UUID.

### Revision checks after erasure

User erasure removes the affected groups' revision rows. Organisation deletion also removes revision rows for its user and custom scopes. If the same scope and group are written again, the revision starts over. For example, someone can open a form at revision 1, leave an organisation and have their settings there erased, then rejoin and save new settings at revision 1. Submitting the old form at that point can overwrite the newer values because its expected revision matches the current one.

Invalidate forms opened before erasure for the affected scopes and require a fresh read of both the edit values and their revision before accepting another save. Enforce this on the server if the same scope can be written again, for example by binding forms to the membership or session under which they were opened and rejecting forms from an earlier membership or session.

### Isolation levels and retries

The supported isolation levels are the engines' defaults: `REPEATABLE READ` on MySQL and MariaDB, `READ COMMITTED` on PostgreSQL. At a higher level (PostgreSQL `REPEATABLE READ` or `SERIALIZABLE`, MySQL and MariaDB `SERIALIZABLE`), concurrent writes, erasures and organisation deletions can fail with a serialization error or a deadlock, and the caller must retry.

`set()` and `forget()` retry a deadlock up to three times when they open the transaction themselves. Inside your own transaction the package cannot retry: pass `attempts` to `DB::transaction()` so that Laravel runs the whole transaction again. Erasure and organisation deletion do not retry. They wrap database errors in a `RuntimeException`, which `attempts` does not recognise, so catch it and run your transaction again.

Laravel database exceptions from failed writes can include non-secret setting values, encrypted secret payloads and user UUIDs in their messages. Sanitise these exceptions before logging or returning them to a caller.

## Configuration

Publish `config/settings.php` with the `settings-config` tag.

- `settings.migrations.load` controls whether Laravel discovers the package migrations. Reads `SETTINGS_MIGRATIONS_LOAD` and defaults to `true`. The environment strings `0` and `1` are accepted as `false` and `true`, and a blank value means the default.

Every nested key missing from a published copy takes the shipped value, including the env-resolved `migrations.load`, so an older `'migrations' => []` still honours `SETTINGS_MIGRATIONS_LOAD`.
- `settings.columns.scope_id` names the canonical string scope identifier column. It defaults to `scope_id`. A custom name requires `settings.migrations.load` to be `false` and the product to manage all three settings tables.
- `settings.encryption.strict` controls whether `secret()` throws `UndecryptableSettingException` on invalid ciphertext. Defaults to `true`. When false, an undecryptable secret is treated as absent.
- `settings.encryption.accept_legacy` accepts secrets in the unbound `v2` and `laravel-v1` formats. Reads `SETTINGS_ACCEPT_LEGACY_SECRETS` and defaults to `false`. The environment strings `0` and `1` are accepted, and a blank value means the default. Turn it on only to upgrade such secrets with `settings:reencrypt`.

## Commands

When a schema declares a secret, `settings:check` also requires a usable `APP_KEY`.

- `settings:check` validates configuration, including the AES-256 write cipher, tagged schemas, the storage tables, and the range of any existing lock IDs (0 through 63). Writes fill missing buckets. It exits nonzero on failure.
- `settings:verify` checks stored keys, scopes, types and secret encryption against the declared settings. It exits nonzero and reports counts when rows are invalid or secrets use an unbound legacy format, whether it is accepted or refused. Each failing row is printed as one JSON line with `id`, `group`, `key`, `scope`, `scope_id`, `organisation_id` and `reason`. Values, ciphertext and encryption markers are never printed. For a user scope, `scope_id` is the user's `public_id`.
- `settings:reencrypt [--dry-run]` moves rows under a previous Laravel key, an old cipher, or an accepted `v2` or `laravel-v1` marker to the current `v3:<cipher>:<key id>` marker. V3 authenticates the scope, scope ID, organisation ID, group and key. Dry run counts eligible rows.
- `settings:export` writes a JSON backup to stdout, including in quiet mode. Every secret must be readable with the current Laravel key. An undeclared key prevents export and the command identifies its storage row by ID.
- `settings:import <file> [--dry-run]` validates a JSON backup and restores it in a single transaction on an empty `settings` table. Dry run validates the file.

An export reads one committed state of the store and verifies every row before the first byte. If it exits nonzero, discard the output.

The private storage archive has a top-level integer `version` of `2` and a `settings` list. Each row has `scope`, `scope_id`, `organisation_id`, `group`, `key`, `value`, `encryption`, `value_version`, `revision`, `metadata`, `created_at` and `updated_at`. Export and import copy `value` and `metadata` as stored JSON text, so integers beyond `PHP_INT_MAX` keep their digits. The archive preserves UTC storage timestamps in `Y-m-d H:i:s` format. It stores `value_version` as an integer from 1 to 32767. Import also accepts version 1, restoring its rows outside any organisation at value version 1. User-scope rows in either version require lowercase public UUIDs. Convert older user-scope archive IDs using the product’s verified user mapping before import. Protect the file as a database backup. It contains secrets encrypted under the exporting application's `APP_KEY`.

New archive formats can be added under a new version while retaining version-2 export compatibility and support for importing versions 1 and 2 throughout 1.x. See the [1.0 settings revision API decision](decisions/2026-12-03-settings-revision-api-freeze.md).

## Storage

When `settings.migrations.load` is enabled, the package creates the `settings`, `settings_group_revisions` and `settings_write_locks` tables. See the [reference schema](reference-schema.md).

## Deprecation policy

Starting with 1.0.0, public APIs are versioned using Semantic Versioning. A deprecation in a minor release includes a migration path in the upgrade guide and changelog. The deprecated API remains available until the next major release. Classes marked `@internal` may change as the implementation evolves.

Applications can implement `SettingsContract`, `SettingsSchemaContract`, `SettingsActorResolverContract` and `SettingsChangeRecorderContract`. Adding a method to one of these interfaces requires a major release even when the package ships a default implementation. The same rule applies to any other contract an application may implement.
