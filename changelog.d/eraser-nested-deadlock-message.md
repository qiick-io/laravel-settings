### Fixed

- **Erasure errors.** `SettingsEraser::erase()` now also replaces the deadlock error that Laravel raises inside the caller's transaction with `Could not erase user settings.`. That error repeated the SQL and the person's public UUID in its message.
