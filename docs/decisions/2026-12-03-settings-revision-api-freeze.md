# 2026-12-03: Freeze the settings revision API for 1.0

The package maintainer owns this decision. The pre-RC review keeps settings archives and the optional recorder public because they already serve product integrations. The review of `develop` in externa-core, excubia-app, instituta-core and signaculum-core found no callers of `Definition::inherits()` or `Definition::version()` and no access to the `settings.value_version` column. The definition methods, their accessors and the database version field are internal. The `value_version` field in a backup remains part of archive version 2.

## Settings archives

Excubia documents `settings:export` and `settings:import` for backups after adopting the package. Its settings dependency already exports version 2. Operators need to be able to restore those backups across upgrades. [Excubia adoption plan](https://github.com/qiick-io/excubia-app/blob/15f5c1f5dc620b7ddba5ad3366d4f66d22584629/docs/adoption-plan.md#settings-across-a-reset), [adopted archive implementation](https://github.com/qiick-io/laravel-settings/blob/ff28cb5af933a1063e092b3798ffeb6927e203fe/src/Database/SettingsArchive.php#L26-L75).

The 1.0 format freezes the [version-2 envelope and row fields](../public-api.md#commands), including the organisation identity and integer value version. The importer accepts both version 1 and version 2. Version-1 rows restore with `organisation_id` set to null and `value_version` set to 1. Import validates the whole archive before writing and restores into an empty settings table in one transaction. Restoring secrets requires the exporting application's `APP_KEY`.

Archive evolution in 1.x is additive. A format with new row fields needs a new version because the version-2 importer validates the exact row shape. A new format may be offered alongside the version-2 export, with readers for versions 1 and 2 kept available.

`settings:export` produces a private storage archive for `settings:import`. The frozen version-2 fields keep their UTC database timestamp representation. F53 applies to the subject-facing `SettingsExporter` GDPR export, which emits RFC 3339 UTC timestamps.

## Optional change recorder

Excubia installs `qiick/laravel-audit` alongside settings. Audit implements `SettingsChangeRecorderContract` and consumes `SettingChangeData` to build activity log entries. [Excubia dependencies](https://github.com/qiick-io/excubia-app/blob/15f5c1f5dc620b7ddba5ad3366d4f66d22584629/composer.json#L24-L31), [Audit recorder](https://github.com/qiick-io/laravel-audit/blob/5ff8bdab2c1c397ae70716a2d06cd0f25b403add/src/Services/SettingsChangeLogService.php#L36-L74).

The 1.0 contract freezes the single `record(SettingChangeData $change): void` method and the payload's existing fields, types and meanings. The recorder sees `created`, `updated` or `cleared` once per written key within the `set()` or `forget()` transaction. Secret values are represented by `[redacted]` when present and null when absent. An exception rolls back the setting write, and a transaction retry invokes the recorder again. Imports, key rotation and erasure use their own paths.

The package uses `bindIf` to provide an internal no-op, so settings writes work without Audit or a product binding. Audit can bind its recorder with `bind` in either package registration order. A product binding registered after the packages can replace either recorder.

Recorder evolution in 1.x is additive. New payload fields must be optional and preserve the existing constructor and field semantics. Any new capability that needs another method should use a separate opt-in interface so existing recorder implementations remain valid.
