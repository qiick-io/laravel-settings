# 0005 Settings archive version 2 freeze

## Status

Accepted

## Date

2026-12-03

## Context

Operators already export and import settings backups through package commands. Those archives must restore across upgrades without silent field drift.

## Decision

1.0 freezes the version-2 archive envelope and row fields, including organisation identity and integer value version. Importers accept versions 1 and 2; version-1 rows restore with null organisation and value version 1. Import validates the whole archive before writing and restores into an empty settings table in one transaction. Restoring secrets requires the exporting application's application key. Definition helpers that no product called (`inherits`, `version`) stay internal; archive `value_version` remains part of the frozen envelope.

## Alternatives considered

- Treat export files as best-effort debug dumps: rejected; products already depend on them for backups.
- Keep definition versioning public without callers: rejected; unused public API freezes the wrong surface.

## Consequences

New archive shapes need a new version. Subject-facing GDPR export timestamps follow the fleet UTC rules separately from the private backup archive format.

## Links

- [Public API commands](https://github.com/qiick-io/laravel-settings/blob/develop/docs/public-api.md)
