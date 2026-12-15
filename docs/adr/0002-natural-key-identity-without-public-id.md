# 0002 Natural key identity without public_id

## Status

Accepted

## Date

2026-11-23

## Context

Most fleet tables expose a UUID `public_id`. Settings rows are addressed by scope already, and inventing a second public identifier would expand the wire surface for no caller.

## Decision

Settings have no `public_id`. The natural key `(scope, scope_id, group, key)` is the public identity. The bigint primary key never leaves the database. A nullable `public_id` may be added later additively if a real caller appears.

## Alternatives considered

- Add `public_id` before 1.0 for consistency: rejected; no caller needed it and the bigint must stay internal.
- Expose the bigint on APIs: rejected; internal keys must not become wire ids.

## Consequences

APIs and audit metadata refer to scope and key names, not row ids. Archive formats carry scope identity, not a surrogate UUID.

## Links

- Fleet: [Fleet core schema](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0005-fleet-core-schema.md)
