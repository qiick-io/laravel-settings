# Security checklist

| # | Property | Covering test | Status |
| --- | --- | --- | --- |
| S1 | Instance settings have a non-null scope ID and a unique natural key. | `SettingsTableTest` | Covered |
| S2 | Secrets are redacted in public payloads, logs and exceptions. The request memo holds only ciphertext for secrets. | `SecretTest`, `SettingsRuntimeTest`, `SettingsRequestMemoTest` | Covered |
| S3 | Declared secrets are encrypted at rest and verification rejects plaintext rows. | `SettingsRuntimeTest`, `SettingsVerifyTest`, `SettingsArchiveTest` | Covered |
| S4 | Writes reject undeclared keys and keys outside the target scope. | `SettingsRuntimeTest` | Covered |
| S5 | Scope references reject unknown scopes and non-empty IDs for instance-like scopes. | `ScopeRefTest` | Covered |
| S6 | A new request or job sees changes committed by another process, and a longer-lived instance sees them within five seconds. | `SettingsMemoProcessTest`, `SettingsRequestMemoTest` | Covered |
| S7 | Rollback preserves the last committed memoized value. | `SettingsRequestMemoTest` | Covered |
| S8 | An outdated revision prevents a lost update. | `SettingsRuntimeTest`, `SettingsWriteRaceTest`, `SettingsGroupRevisionTest` | Covered |
| S9 | Previous keys keep secrets readable during rotation until re-encryption completes. | `SettingsRuntimeTest`, `SettingsReencryptTest`, `SettingsArchiveTest`, `SecretEnvelopeTest` | Covered |
| S10 | Undecryptable secrets fail closed. | `SecretTest`, `SettingsRuntimeTest` | Covered |
| S11 | Settings with the same scope and key in different organisations have separate values, revisions and memo entries. | `OrganisationSettingsTest` | Covered |
| S12 | Person export omits the value, metadata and private identity of other owners and never returns settings ciphertext. | `ExporterConformanceTest` | Covered |
| S13 | The recorder masks both plaintext and ciphertext and records the committed pre-write value inside the transaction. | `SettingsChangeRecorderTest` | Covered |
| S14 | Import validates the complete archive before writing anything. | `SettingsArchiveTest` | Covered |
| S15 | Settings update events and history identify a user scope by its lowercase public UUID. | `ScopeRefTest`, `SettingsChangeRecorderTest` | Covered |
| S16 | New secret writes and deployment checks require an AES-256 cipher. | `SecretEnvelopeTest` | Covered |
| S17 | V3 secrets authenticate the row identity. Copying ciphertext or relabelling it as v2 fails verification, and accepted legacy envelopes can be upgraded in place. | `SecretEnvelopeTest`, `SettingsArchiveTest` | Covered |
| S18 | Organisation deletion is limited to the named organisation and respects the product's transaction boundary. | `DeleteOrganisationSettingsTest` | Covered |
| S19 | Ciphertext the application produced for another purpose is refused as a settings secret and is not upgraded, unless the operator accepts legacy formats. | `LegacySecretRefusalTest` | Covered |
| F1 | Older published config receives defaults and invalid options fail at boot with the key name. | `SettingsCheckTest`, `SettingsStorageConfigTest` | Covered |
