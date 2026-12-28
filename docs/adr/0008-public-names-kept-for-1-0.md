# 0008 Public names kept for 1.0

## Status

Accepted

## Date

2026-12-17

## Context

The fleet naming rules ask every class other than an Eloquent model to end with its role, forbid abbreviations and prefix booleans with `is`, `has`, `can` or `should`. The public API freezes at 1.0, so every public name that departs from those rules is either renamed now or kept on purpose. Interfaces, exceptions, events, commands and the action were already renamed before the release candidate (see UPGRADING.md). The fleet audit of 2026-12-17 flagged the remaining root-namespace names.

## Decision

These public names stay as they are in 1.x. They are exceptions to the role-suffix rule, not names to copy:

| Name | Why it stays |
| --- | --- |
| `Definition` | The fluent builder every product schema calls once per setting (`Definition::string(...)`). It is not a DTO, so `Data` would be wrong, and any rename rewrites every schema in every product. |
| `ScopeRef` | Passed to every read and write. `ScopeReference` or `ScopeRefData` changes every call site for a name nobody misreads. |
| `Secret` | The wrapper that keeps a decrypted value out of logs and JSON. The bare noun is the point at the call site (`->secret(...)` returns a `Secret`). |
| `ScopeRegistry` | `Registry` is a role this package adds, as the code rules allow. |
| `SettingsEraser`, `SettingsExporter`, `ErasureReport` | Names fixed by the fleet erasure and export contracts. |
| `SettingsReadCache` | Name of the fleet entry point for invalidating a group of cached settings reads. |
| `Testing\ArraySettingsSchema` | The array-backed schema products construct in their own tests, named after the contract it implements. |
| Config keys `settings.migrations.load` and `settings.encryption.strict` | Booleans without a prefix. `migrations.load` is the key shared by the fleet packages, and both keys are already in published product configs. |

The export row cell added in the same change is named `is_secret`, following the rule.

Classes marked `@internal` (`SettingsReader`, `SettingsWriter`, `DatabaseSettings`, and those under `Cache`, `Database` and `Support`) are outside the frozen API. Their names can follow the role table in any 1.x release without a deprecation.

## Alternatives considered

- Rename `Definition`, `ScopeRef` and `Secret` to suffixed names before 1.0: rejected; it churns every adopter's schema and call sites and makes the fluent API read worse, with no behaviour or safety gain.
- Ship aliases for both names: rejected; two names for one class is what the naming rules try to prevent, and the alias would be frozen too.

## Consequences

The architecture test keeps checking the suffixed sub-namespaces. `tests/Arch/UnsuffixedPublicClassesTest.php` fails on any public (`@api`) class without a role suffix that this table does not list, and on any listed class that is gone. A new public class follows the role table or is added here and in that test with its reason.

## Links

- [Public API](../public-api.md)
- Fleet: [Fleet conventions](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0008-fleet-conventions.md)
