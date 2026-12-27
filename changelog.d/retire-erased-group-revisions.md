### Fixed

- **Settings revisions.** Old edits stay stale after user erasure or organisation deletion, including when settings are recreated for the same scope. Erasure still removes the owner's revision rows.

### Upgrade notes

- Run `php artisan migrate` before deploying the updated code. Applications that manage their own settings tables apply the [generation migration](database/migrations/2026_12_27_000000_add_generation_to_settings_group_revisions.php) in their own migration.
