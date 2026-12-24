### Fixed

- **Large backups.** `settings:export`, `settings:import` and `settings:verify` read the store and the archive in pieces. With 100,000 settings each command peaks below 40 MB, where export needed 158 MB and import 430 MB. The archive format is unchanged.
- **Consistent export.** An export reads one committed state of the store while other processes write, and verifies every row before it prints anything.

### Changed

- `settings:import` refuses an archive that repeats a top-level member such as `settings`.
- When `settings:export` fails, it names `settings:verify` and `settings:reencrypt` as the next steps.
