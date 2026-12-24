### Changed

- `set()` refuses a `json` value nested deeper than 31 levels on every engine. MariaDB cannot store more, and MySQL and MariaDB failed with a raw `QueryException`. Stored values that are deeper still read.
- `set()` waits for a held write lock once on MySQL and MariaDB, then throws a `RuntimeException` that says the write can be retried. Before, it waited three full lock timeouts.
- A `settings.migrations`, `settings.columns` or `settings.encryption` section that is not an array stops the boot. Before, it was ignored.
- `settings:check` fails without a usable `APP_KEY` when a schema declares a secret.

### Fixed

- An upcaster that throws no longer breaks its whole group or `settings:verify`. The setting reads as its default and reports `SettingTypeMismatchException`, and the row counts as invalid.
- Erasure, organisation deletion and import wait for running writers on PostgreSQL at `REPEATABLE READ` and `SERIALIZABLE`. Before, they failed under write load.
