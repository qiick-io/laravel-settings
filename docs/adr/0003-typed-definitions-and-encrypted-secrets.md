# 0003 Typed definitions and encrypted secrets

## Status

Accepted

## Date

2026-11-23

## Context

Untyped key-value settings force every reader to re-validate and make secret handling easy to get wrong.

## Decision

Products declare settings through typed `Definition` helpers (bool, string, json, enum and similar) with allowed scopes. Secret definitions use `string()->secret()`, default to null and read from encrypted database values. Ordinary group reads omit secrets; `forEdit()` exposes presence flags; plaintext requires an explicit reveal. Invalid stored non-secret values fall back to the declared default and raise a type-mismatch signal.

## Alternatives considered

- Free-form string bag with no schema: rejected; readers cannot share validation.
- Environment fallback inside the package for every secret: rejected; products that need env fallback handle it in application code.

## Consequences

Undeclared keys throw. Closures may supply defaults on demand. Organisation and user scopes use UUID scope ids from product models.

## Links

- [Public API](https://github.com/qiick-io/laravel-settings/blob/develop/docs/public-api.md)
