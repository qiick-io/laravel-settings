### Fixed

- **Stale settings in long-running processes.** The settings memo now expires after five seconds. A singleton or a daemon command that keeps one `SettingsContract` instance sees changes from other processes. Before, it kept the first values it read until the process restarted.
