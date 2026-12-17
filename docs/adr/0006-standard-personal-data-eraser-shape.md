# 0006 Standard personal-data eraser shape

## Status

Accepted

## Date

2026-11-24

## Context

User-scoped settings can hold personal preferences and secrets that must disappear when a person is erased.

## Decision

`SettingsEraser` follows the fleet eraser shape. It deletes settings whose scope is the user and whose scope id is the user id, then forgets the group cache after commit. Organisation-scoped erasure leaves global user settings out of scope by design. Both delete and anonymise modes delete those user-scoped rows.

## Alternatives considered

- Anonymise user settings in place: rejected; a preference row exists only for that person.
- Cascade from the user row only: rejected; orchestrators need explicit package counts and cache clearing.

## Consequences

Products include the eraser in the http-basics/settings step of erasure. Instance and organisation settings remain.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
