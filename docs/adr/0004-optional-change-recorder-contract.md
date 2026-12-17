# 0004 Optional change recorder contract

## Status

Accepted

## Date

2026-12-03

## Context

Products that install audit want settings writes mirrored into the activity log without making audit a hard dependency of settings.

## Decision

Every write notifies `SettingsChangeRecorderContract` inside the settings transaction with old and new values (secrets as `[redacted]`), revision and actor. The package `bindIf`s a no-op recorder. `qiick/laravel-audit` may bind a real recorder. The 1.0 contract freezes the single `record(SettingChangeData $change)` method and the existing payload fields. A recorder exception rolls the settings write back.

## Alternatives considered

- Hard-depend on laravel-audit: rejected; settings must work alone.
- Fire only eloquent events: rejected; secret redaction and revision fields need a typed payload.

## Consequences

Imports, key rotation and erasure use their own paths and do not pretend to be ordinary edits. 1.x may add optional payload fields or a separate opt-in interface, not breaking methods on this contract.

## Links

- Related: [0005 Settings archive version 2 freeze](0005-settings-archive-version-2-freeze.md)
