### Security

- **Legacy secret formats are refused by default.** The `v2` and `laravel-v1` formats carry nothing that ties a ciphertext to settings, so a person who can write to the database could store any value the application had encrypted elsewhere, and `settings:reencrypt` then made it a normal `v3` secret. Both formats now need `settings.encryption.accept_legacy`.

### Added

- `settings.encryption.accept_legacy` (`SETTINGS_ACCEPT_LEGACY_SECRETS`, default `false`) accepts `v2` and `laravel-v1` secrets during an upgrade. `settings:check` prints a warning while it is on.

### Upgrade notes

- **From `1.0.0-rc.5`:** run `php artisan settings:verify` before the upgrade. If it reports secrets without row binding, run `php artisan settings:reencrypt` on the old version, or follow [UPGRADING.md](UPGRADING.md#legacy-secrets). Otherwise those secrets stop reading.
