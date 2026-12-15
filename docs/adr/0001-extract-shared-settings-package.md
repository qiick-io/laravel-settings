# 0001 Extract shared settings package

## Status

Accepted

## Date

2026-11-23

## Context

Products stored operator and user preferences in ad-hoc tables and config caches. Encryption, scoping and cache invalidation were drifting before 1.0.

## Decision

`qiick/laravel-settings` centralises scoped, typed settings and encrypted secrets with a per-request or per-job memo and `settings:check`. Products declare keys, defaults and authorization; the package owns storage and encryption behaviour. It is not Laravel's config cache and not an admin UI.

## Alternatives considered

- Keep per-product settings tables: rejected; encryption and scoping bugs would repeat.
- Use only `config()` and env for operator preferences: rejected; runtime admin changes need durable scoped storage.

## Consequences

Products tag `SettingsSchemaContract` implementations and migrate before deploy checks. Pre-1.0 schema edits fold into create migrations.

## Links

- Fleet: [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
