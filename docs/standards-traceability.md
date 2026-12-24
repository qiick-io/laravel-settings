# Standards traceability

1.0 checklist item 7a: every MUST of the external standards below is implemented,
every SHOULD is implemented or moved to a dated decision, and every LATER item is
additive after `1.0.0`.
The security properties S1–S10 are in [security-checklist.md](security-checklist.md).

## MUST: implemented

| Source | Requirement | Where | Test |
| --- | --- | --- | --- |
| OWASP Secrets Management CS, Cryptographic Storage CS; ASVS 5.0 V11, V13 | secrets are encrypted at rest and authenticated against their row identity | `SettingsWriter`, `SecretEnvelope` (`encryption = v3:<cipher>:<key id>`) | S3, S17: `SettingsRuntimeTest`, `SettingsVerifyTest`, `SettingsArchiveTest`, `SecretEnvelopeTest` |
| OWASP Secrets Management CS; ASVS V16 | no plaintext secret in pages, logs, exceptions, caches or memos | `Secret` redaction, ciphertext-only memo, `forEdit()` flags | S2: `SecretTest`, `SettingsRuntimeTest`, `SettingsRequestMemoTest` |
| OWASP Cryptographic Storage CS, key rotation | old keys stay readable during rotation; rows move to the new key under the group write lock, without changing setting or scope | `SettingsKeyRotation`, `settings:reencrypt` | S9: `SettingsReencryptTest` (dry run, invalid ciphertext untouched, unavailable lock fails without writing, memo refreshed), `SecretEnvelopeTest` (legacy and current markers side by side, key and cipher change, unknown formats fail closed) |
| OWASP Secrets Management CS, fail closed | an undecryptable secret never enables a default | strict mode, `UndecryptableSettingException` | S10: `SecretTest`, `SettingsRuntimeTest` |
| ASVS V13, mass assignment | only declared keys in their declared scopes can be written | `DefinitionRegistry` | S4: `SettingsRuntimeTest` |
| Fleet core schema | non-null natural key `(scope, scope_id, organisation_key, group, key)`, case-sensitive on every engine | `settings` create migration, `StorageIdentifier` | S1: `SettingsTableTest` (`distinguishes every case-sensitive part of the natural key`) |
| Fleet core schema, string scope IDs | `scope_id` holds up to 64 characters. User and organisation public UUIDs are lowercase and instance-like scopes use an empty ID. Custom IDs exclude trailing spaces | `ScopeRef`, `ScopeRegistry` | S5: `ScopeRefTest` |
| RFC 9110 §13.1.1 | optimistic concurrency on a monotonic group revision | `revision()`, `expectedRevision`, `StaleSettingException` | S8: `SettingsRuntimeTest` |
| Lost-update safety under real concurrency | writers serialise on 64 lock buckets (`crc32` of the serialized scope, scope ID, organisation ID when present, and group, masked with 63), taken in ascending order, so a group is locked even before its first row; a missing bucket fails closed | `SettingsWriteLock` | `SettingsWriteRaceTest` (two connections), `SettingsGroupRevisionTest` (eight writers), `SettingsWriteLockTest`, `settings:check` (`SettingsCheckTest`) |
| Failure atomicity | multi-group `set()`, archive import and erasure commit or roll back as one transaction; import validates the whole file before writing; memo and events follow the outer commit | `DatabaseSettings`, `SettingsArchive`, `SettingsEraser` | S7: `SettingsRequestMemoTest`; `SettingsRuntimeTest` (`rolls back values and revisions with an enclosing transaction`), `SettingsArchiveTest` (`rolls back all inserted rows if a later chunk fails`) |
| Cross-process freshness | a new request or job sees committed changes, a longer-lived instance within five seconds | request / job memo with a five-second lifetime | S6: `SettingsMemoProcessTest` (separate processes) |
| GDPR Art. 17 | the fleet eraser deletes a user's settings and memo after commit and clears their `updated_by` on other rows | `SettingsEraser` | `SettingsEraserTest`, `tests/Erasure` (E1–E14) |
| GDPR Art. 15 / 20 (F37) | the exporter returns the same stores as the eraser, read-only, without internal IDs or ciphertext, and with rows authored in another scope reduced to the natural key | `SettingsExporter` | `tests/Feature/ExporterConformanceTest.php` (X1–X12) |
| Fleet conventions F1, F2, F5, F12 | nested config defaults, deploy check, `*Event` names, the standard package files | `SettingsConfig`, `settings:check`, `Events\*Event`, `docs/` | `SettingsCheckTest`, `SettingsStorageConfigTest`, architecture tests |

## SHOULD: implemented or decided

| Item | Status |
| --- | --- |
| `public_id` on every row | not added: the natural key (scope, scope_id, organisation_key, group, key) identifies a setting and the bigint never leaves the database; a nullable `public_id` can be added later as an additive change |
| Organisation-scoped settings | `organisation_id` and the generated `organisation_key` in the unique key; `ScopeRef::organisation()` and `userInOrganisation()`; opt-in inheritance (`OrganisationSettingsTest`) |
| Erasure and export by organisation | `SettingsEraser` and `SettingsExporter` narrow to `organisation_id` (fleet erasure E10/E12, `SettingsEraserTest`, `ExporterConformanceTest` X6); organisation removal itself is the product's |
| Settings history | `SettingsChangeRecorderContract` inside the write transaction, secrets masked (`SettingsChangeRecorderTest`); the activity-log adapter lives in `qiick/laravel-audit` |
| Externa `scope_ref`, dedupe archive and additive lock-table release | Externa owns the migration of its released table and the dedupe archive. The package uses the canonical string identifier mapped by `settings.columns.scope_id`. |
| `metadata` json, `encryption` and `revision` version columns | implemented in the schema; no separate `schema_version` yet because no consumer needs one |
| NO PAD natural keys and far-future dates | MySQL `utf8mb4_0900_bin`, MariaDB `utf8mb4_nopad_bin`; every date column is `dateTime` with no database default | `SettingsTableTest` (engine group) |

## LATER: additive after 1.0.0

- A nullable `public_id`.
- Organisation-scoped package keys.
