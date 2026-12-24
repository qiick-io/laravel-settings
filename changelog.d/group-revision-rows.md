### Changed

- **Group revision store.** The new `settings_group_revisions` table holds one row per settings group. `settings:check` requires it. `ErasureReport` and `SettingsExporter::export()` list it as the store `settings_group_revisions`.
- **Organisation deletion.** `DeleteOrganisationSettingsAction` keeps the revision of the organisation's own groups and advances it, so a form opened before the deletion is stale if the organisation's UUID is written again.

### Fixed

- **Deadlocks on MySQL and MariaDB.** Concurrent first writes for different users no longer deadlock at `REPEATABLE READ`. Writers lock existing rows by primary key instead of a range of `settings`.

### Upgrade notes

- **From `1.0.0-rc.5`:** run `php artisan migrate` before the new code serves requests. The migration only creates `settings_group_revisions` and changes no existing row. A product with `settings.migrations.load` set to `false` creates the table itself. Orchestrators that match the erasure or export store names exactly need the new name. See [UPGRADING.md](UPGRADING.md#100-rc5-to-100).
