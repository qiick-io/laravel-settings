<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset=".github/assets/header-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset=".github/assets/header-light.svg">
    <img alt="laravel-settings: Settings core for Laravel products" src=".github/assets/header-light.svg" width="100%">
  </picture>
</p>

# qiick/laravel-settings

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/qiick-io/laravel-settings/badge)](https://scorecard.dev/viewer/?uri=github.com/qiick-io/laravel-settings)
[![Packagist](https://img.shields.io/packagist/v/qiick/laravel-settings?include_prereleases)](https://packagist.org/packages/qiick/laravel-settings)

PHPStan at `max` and the existing CI checks cover PHP. CodeQL covers GitHub Actions and JavaScript/TypeScript.

Scoped, typed settings and encrypted secrets for qiick Laravel products.

> **Pre-release.** Public APIs can still change before 1.0.0. The storage schema is frozen since the first release candidate: later versions only add migrations. See [CHANGELOG.md](./CHANGELOG.md) and [UPGRADING.md](UPGRADING.md).

## What it is / who it is for / not for

**What it is.** Typed settings at instance, organisation and user scope, with encrypted secrets, a per-request or per-job memo, and `settings:check`.

**Who it is for.** qiick Laravel products that need one settings store instead of ad-hoc tables or `config()` for operator and user preferences.

**Who it is not for.** Not Laravel's config cache, not a generic key-value store for arbitrary application data, and not an admin UI (the product owns the screens).

## Requirements

PHP 8.4 or later in the 8.x series, and Laravel 12 or 13.

## Installation

Install the release candidate from Packagist in your Laravel application.

```bash
composer require qiick/laravel-settings:^1.0@rc
```

In an application with Laravel Boost, run `php artisan boost:install` and select the package when prompted to install its [guidelines](resources/boost/guidelines/core.blade.php) and [setting declaration skill](resources/boost/skills/qiick-settings-add-setting/SKILL.md).

## Configuration

Publish the configuration if the application needs to override a default. Run the migrations before the deploy check.

```bash
php artisan vendor:publish --tag=settings-config
php artisan migrate
php artisan settings:check
```

## Declaring settings

Implement `Qiick\Settings\Contracts\SettingsSchemaContract` and tag the implementation in your Laravel service provider with `SettingsSchemaContract::class`. Declare each setting key once across all tagged schemas.

```php
return [
    Definition::bool('two_factor_required')->default(false),
    Definition::json('sidebar_modules')->default(fn () => ['overview' => true]),
    Definition::enum('password_policy', PasswordPolicy::class)->default(PasswordPolicy::Required),
    Definition::string('oidc_client_secret')->secret(),
];
```

Definitions use the `app` group and allow only the `instance` scope by default. Use `in()` and `scopes()` to opt into other groups and scopes. Closures supply defaults on demand.

`json()` accepts PHP lists and associative arrays. A stored empty JSON object reads as `[]`, the same as an empty list. MySQL may reorder keys in an associative array stored as a JSON object. Use a list when order matters. A `json()` value can be nested up to 31 levels. Pass only arrays, scalars and null inside it: an object such as a `DateTime`, an enum case or a collection is stored as its JSON form and reads back as that form. An enum definition accepts instances of the declared backed enum and stores their backing values. A stored backing value that fails validation falls back to the default and reports `SettingTypeMismatchException`.

Secret definitions use `string()->secret()` and have a null default. The package reads secrets from encrypted database values. Products that provide their own environment fallback handle it in application code.

### Organisation scopes

`ScopeRef::userInOrganisation($user, $organisationUuid)` addresses a user's settings inside one organisation. `ScopeRef::user($user)` addresses their global settings. Both use the user's `public_id` UUID. `ScopeRef::organisation($uuid)` addresses the organisation's own settings. The organisation is part of the natural key, so each group has its own revision.

### History

Every write passes each key to `SettingsChangeRecorderContract` inside its transaction, with old and new values (secrets as `[redacted]`), the revision and the actor. The package binds a no-op; `qiick/laravel-audit` records the changes in the activity log when it is installed, and a product can bind its own recorder. A recorder that throws rolls the write back.

## Reading and editing settings

Resolve `Qiick\Settings\Contracts\SettingsContract` from the Laravel container. Typed reads use the stored value or the declared default. `bool()` returns `bool`: a null boolean default reads as `false`, while `all()` still returns `null` for that missing value. `all()`, `forEdit()` and `revision()` do not check the group name: a group that no definition uses returns `[]` and `0`. Ordinary group reads omit secrets, and `forEdit()` exposes a `has_<key>` flag. Call `secret($key)?->reveal()` when the caller needs plaintext.

Typed reads throw `InvalidArgumentException` for an undeclared key, a type or enum mismatch, or a scope the definition does not allow. When a stored non-secret value fails validation, the reader reports `SettingTypeMismatchException` and returns the declared default.

After a `set()` or `forget()` commits, `SettingsUpdatedEvent` carries the scope, group and changed key names.

Read the group's `revision($group, $scope)` before reading its edit values. Pass that revision as `expectedRevision` to `set()` when saving. A conditional write targets one group and throws `StaleSettingException` when the expected revision differs from the current revision. Writes and clears advance the revision, and a group with no stored revision starts at zero. Erasure can reset a group's revision, so invalidate open forms for affected groups before allowing writes again. See [Revision checks after erasure](docs/public-api.md#revision-checks-after-erasure).

`forget()` clears the stored value and advances the revision, so subsequent reads use the default. An unconditional `set()` can update several groups in one transaction. Setting a key to the value it already has is still a write: it advances the revision and records an `updated` change.

Pass `expectedRevision` from every settings screen. Without it, two administrators who save the same group overwrite each other without a warning.

## Request and job memoization

Each request or job reads committed settings from the database and reuses the result for that group within the same scope. Reads inside a transaction go directly to the database. Writes invalidate the memo after the outer transaction commits. The memo holds only ciphertext for secret settings. A fresh request or job sees changes committed by other processes.

An entry expires after five seconds. Code that keeps one `SettingsContract` instance for longer, such as a singleton in a queue worker or a daemon command, therefore sees changes from other processes within that time. A request that runs longer can see a new value part way through. To refresh a group at once, call `revision($group, $scope)`: it drops the memo of that group in that scope. A scope the value inherits from is refreshed on its own.

Do not copy settings into your own properties or statics in a singleton: the package cannot refresh those copies. Register such a service with `scoped()`.

## User erasure

Resolve `Qiick\Settings\Erasure\SettingsEraser` from Laravel in the product's erasure orchestrator. A full erasure deletes the user's settings (global and per organisation), clears the user as `updated_by` on rows they last wrote in other scopes, and clears their request or job memo after commit. With an organisation ID it does the same only for rows of that organisation, which serves removing a person from one organisation. Stop the user's writes first: a write that races the erasure succeeds after it and stores new data. See the [public API](docs/public-api.md#classes) for arguments and reporting.

## Maintenance commands

`settings:verify` checks declared keys, scopes and stored encryption and flags secrets that still need row binding. It prints each failing row as one JSON line with its ID, group, key, scope and reason, never its value.

### Encryption format and key rotation

New and updated secrets use `v3:<cipher>:<key id>`. The cipher is AES-256-CBC or AES-256-GCM and the key ID is a 16-hex fingerprint of the writing `APP_KEY`. The scope, scope ID, organisation ID, group and key are authenticated as associated data through HKDF key derivation. Reads use the cipher in the marker and select the corresponding key from `APP_KEY` and `APP_PREVIOUS_KEYS`. The older `v2` and `laravel-v1` formats are refused unless `settings.encryption.accept_legacy` is on, because nothing in them proves that a value was stored as a settings secret. With the switch on, `laravel-v1` payloads use Laravel's current `app.cipher`. See [Legacy secrets](UPGRADING.md#legacy-secrets). Unknown formats, unmatched keys and invalid ciphertext fail closed with `UndecryptableSettingException`.

To rotate `APP_KEY`:

1. Move the old key into `APP_PREVIOUS_KEYS`, set the new `APP_KEY` and deploy. New writes use the new key; old rows still read.
2. `php artisan settings:reencrypt --dry-run` counts rows under a previous key or an old cipher, and `v2` or `laravel-v1` rows while `settings.encryption.accept_legacy` is on. `php artisan settings:reencrypt` upgrades them to `v3` under the group write lock. It exits non-zero when a row cannot be read and reports counts without values.
3. Run `settings:verify`, and once a dry run reports `0` rows, remove the old key from `APP_PREVIOUS_KEYS`. Keep that key with any export or database backup taken before step 2: restoring it needs the key it was encrypted with.

To change between supported write ciphers, run `settings:reencrypt` first so no `laravel-v1` row is left (it names no cipher and is read with the current one), then change the cipher (keep the old key in `APP_PREVIOUS_KEYS` if it changes) and run `settings:reencrypt` again. For AES-128 beta rows, follow the [beta upgrade steps](UPGRADING.md#upgrading-from-a-beta). A later format version ships as a reader first and becomes the writer one release later, so a rollback still reads every row.

```bash
php artisan settings:export > settings.json
php artisan settings:import settings.json --dry-run
php artisan settings:import settings.json
```

The JSON export contains ciphertext bound to the current `APP_KEY`; export refuses a secret that only a previous key reads, so run `settings:reencrypt` first. Treat it as a database backup and protect it accordingly. Use the same key and declared schema when restoring. The import validates the entire file before writing and restores revision, metadata and timestamps in one transaction on an empty `settings` table. Dry run validates the file without changing storage.

Export, import and verification work in pieces, so their memory use does not grow with the size of the values. An export reads one snapshot of the store. An import reads the file twice, first to validate it and then to insert its rows, and holds the write locks during the second read.

## Threat model

**Assets.** Product configuration that changes security behaviour (two-factor requirements, password policy, alert routing) and the secrets stored next to it (OIDC client secrets, webhook and API credentials).

**Trust boundaries.** Values written through `SettingsContract::set()` come from product code, often from an admin form: the package treats the key, scope and value as untrusted and validates them against the declared schema. The product decides who may edit which scope (its Policies). The application's `APP_KEY` and database credentials are trusted.

While `settings.encryption.accept_legacy` is on, a person who can write to the database can store any value the application encrypted as a settings secret, and `settings:reencrypt` then turns it into a `v3` secret. Keep the switch on only for the upgrade.

| Threat | Control | Checklist |
| --- | --- | --- |
| Duplicate instance rows through a `NULL` scope ID | `scope_id` is never null; unique natural key (scope, scope ID, organisation key, group, key) with case-sensitive identity on every engine | S1 |
| A secret leaks into a page, log, exception or memo | `forEdit()` exposes `has_<key>` only; `Secret` holds only ciphertext and redacts its string, JSON, dump and serialized forms. An `(array)` cast or `var_export()` shows that ciphertext and the row it belongs to, never the plaintext. The memo holds ciphertext | S2 |
| A declared secret is stored in plaintext | writes encrypt (`encryption = v3:<cipher>:<key id>`). `settings:verify` fails on a plaintext row | S3 |
| Ciphertext is copied into another settings row | v3 authenticates the row identity | S17 |
| Another value the application encrypted is planted as a settings secret | the unbound `v2` and `laravel-v1` formats are refused unless the operator turns on `settings.encryption.accept_legacy`. `settings:verify` reports such rows | S19 |
| Mass assignment of arbitrary keys | writes refuse undeclared keys and keys outside the definition's scopes. `set()` accepts every declared key of that scope, in any group: pass only the keys the form may change, never the whole request | S4 |
| Scope confusion | unregistered scopes and non-empty IDs for instance-like scopes are refused; authorization stays in the product Policy | S5 |
| Stale security settings in workers | per-request or per-job memo, refreshed from committed data and at most five seconds old in a longer-lived instance | S6 |
| A rolled-back write poisons the memo | the memo is invalidated after the outer commit only | S7 |
| Lost update between two admins | group revision with `expectedRevision`, and 64 ordered write-lock buckets (`crc32` of scope, scope ID, organisation ID when present, and group) that serialise writers even before a group's first row exists | S8, `SettingsWriteRaceTest`, `SettingsGroupRevisionTest` |
| Key rotation breaks secrets | `APP_PREVIOUS_KEYS` keeps them readable; `settings:reencrypt` moves rows under the group lock | S9 |
| An undecryptable secret enables a default (fail open) | strict mode throws `UndecryptableSettingException`; non-strict reads it as absent. Keep strict mode on wherever a missing secret turns a check off: a secret that was tampered with would then disable that check | S10 |
| A partial write or restore | multi-group writes, archive imports and the eraser each run in one transaction; an import validates the whole file before writing | `SettingsRuntimeTest`, `SettingsArchiveTest`, `SettingsArchiveReaderTest` |

**Out of scope, owned by the product.** Authorization of who edits which scope, environment-variable fallbacks for secrets, protection of `settings:export` files (they hold ciphertext bound to `APP_KEY`), database backups, and the `APP_KEY` itself: anyone holding it and the database can read every secret.

How each design standard is met: [docs/standards-traceability.md](docs/standards-traceability.md).

- [Public API and deprecation policy](docs/public-api.md)
- [Security policy](SECURITY.md)
- [Security checklist](docs/security-checklist.md)
- [Dependency register](docs/dependencies.md)
- [Reference schema](docs/reference-schema.md)
- [Upgrade guide](UPGRADING.md)

## License

[MIT](LICENSE)
