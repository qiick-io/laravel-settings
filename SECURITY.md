# Security policy

## Supported versions

| Version                                           | Security fixes                                       | Supported until          |
| ------------------------------------------------- | ---------------------------------------------------- | ------------------------ |
| `1.x` (first stable line, not yet released)       | Yes, as a patch release                              | set at the 1.0.0 release |
| Latest pre-release (`0.1.0-beta.*`, `1.0.0-rc.*`) | Fixed in the next pre-release (not a supported line) | none                     |
| Older versions, `develop`                         | No: upgrade to the latest release                    | ended                    |

The end date of a major line is set when it ships and never shortened (Cyber Resilience Act Art. 13(8)). The `1.x` date replaces the placeholder above in the `1.0.0` release.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub private vulnerability reporting on the repository's Security tab. Include the affected version or commit, the impact and a minimal reproduction with synthetic data. We acknowledge a report within 72 hours and agree a disclosure date with you. [Report a vulnerability privately](https://github.com/qiick-io/laravel-settings/security/advisories/new)

## Security updates

A fix ships free of charge as a separate security release: a patch on every supported line, never bundled with new features, with a `Security` entry in the CHANGELOG. Every fix is published in a GitHub security advisory with a CVE ID, requested from GitHub before the advisory is published, so the GitHub Advisory Database, Dependabot and `composer audit` tell operators. Watch this repository's releases and security advisories to hear of a fix the day it ships. A finding that spans several qiick repositories is coordinated in each one's advisory; the CVE counting rules decide the IDs (one per vulnerability, so a flaw in a shared package keeps one CVE that lists every affected package).

Every release attaches a CycloneDX SBOM and a source archive with build provenance, verifiable with:

```bash
gh attestation verify laravel-settings-vX.Y.Z.tar.gz --repo qiick-io/laravel-settings \
    --signer-workflow qiick-io/app-ui/.github/workflows/release-sbom.yml --source-ref refs/tags/vX.Y.Z
```

## Critical issues

Plaintext disclosure of a setting declared secret, unauthorized access across scopes and bypasses of secret encryption are critical.

## Release integrity

Release tags are signed by the maintainer and show as **Verified** on GitHub; a release whose tag is not Verified is not ours.
