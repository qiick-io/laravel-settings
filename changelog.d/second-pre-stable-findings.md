### Fixed

- **Writes that race an erasure.** On MySQL and MariaDB, `set()` and `forget()` no longer fail with "A settings group revision row is unavailable" when the user is erased or the organisation is deleted at the same moment.
- **Memo growth.** A process that reads the settings of many owners no longer keeps every expired entry in memory.
- **Deeply nested archives.** `settings:import` accepts a value nested 511 levels, which `settings:export` already wrote.
- **Erasure during re-encryption.** `settings:reencrypt` no longer leaves a revision row for a user who is erased while the command runs.
- **Blank environment values.** `SETTINGS_MIGRATIONS_LOAD=` and `SETTINGS_ACCEPT_LEGACY_SECRETS=` mean the default instead of stopping the boot.
- **Operator messages.** `settings:reencrypt` names `settings.encryption.accept_legacy` when it refuses legacy secrets, and `settings:check` no longer sends every schema problem to the beta upgrade notes.

### Changed

- **Isolation levels.** The documentation names the default isolation levels as the supported ones and says when the caller must retry.

### Upgrade notes

- If `1.0.0-rc.5` or older erased users after the `settings_group_revisions` table existed, remove the rows it left. See [UPGRADING.md](UPGRADING.md#100-rc6-to-the-next-release).
