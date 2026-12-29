# Security policy

## Supported versions

| Version                                     | Security fixes                                       | Supported until                             |
| ------------------------------------------- | ---------------------------------------------------- | ------------------------------------------- |
| `1.x` (first stable line, not yet released) | Yes, as a patch release                              | 6 months after the next major version ships |
| Latest pre-release                          | Fixed in the next pre-release (not a supported line) | none                                        |
| Older versions, `develop`                   | No: upgrade to the latest release                    | ended                                       |

<!-- When a new major ships, add a row for the previous one with "Yes, security fixes only" and its end date (YYYY-MM-DD). -->

One major line supports several Laravel versions for as long as that is easy: today Laravel 12 and 13. Laravel 14 is added in a minor release when it ships. When keeping the oldest Laravel version becomes a burden, a new major version requires a newer one. There are never two full lines.

The current major version gets every fix. When the next one ships, the previous major version gets security fixes only, for 6 months and never past the end of [security support](https://laravel.com/docs/releases#support-policy) of the newest Laravel version it supports. The table then gives that end as a calendar date, which is never moved to an earlier day.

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
