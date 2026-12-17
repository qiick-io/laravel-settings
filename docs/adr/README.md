# Architecture Decision Records

Package-specific architecture decisions for `qiick/laravel-settings`. Fleet-wide decisions (shared packages, migrations freeze, conventions, security defaults) live once in [`qiick-io/app-ui` `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr) and are linked from here when useful, not copied.

Format: [MADR-light](https://github.com/adr/madr/blob/main/docs/madr-light/template.md).

## Index

| # | Title | Date | Status |
|---|-------|------|--------|
| 0001 | Extract shared settings package | 2026-11-23 | Accepted |
| 0002 | Natural key identity without public_id | 2026-11-23 | Accepted |
| 0003 | Typed definitions and encrypted secrets | 2026-11-23 | Accepted |
| 0004 | Optional change recorder contract | 2026-12-03 | Accepted |
| 0005 | Settings archive version 2 freeze | 2026-12-03 | Accepted |
| 0006 | Standard personal-data eraser shape | 2026-11-24 | Accepted |
| 0007 | Ship Laravel Boost guidance in the package | 2026-12-16 | Accepted |
| 0008 | Public names kept for 1.0 | 2026-12-17 | Accepted |

## Fleet decisions this package implements

- [Shared packages for cross-cutting concerns](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
- [Core hardening and migrations freeze](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0006-core-hardening-and-migrations-freeze.md)
- [Fleet conventions](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0008-fleet-conventions.md)

## How to add a new ADR

1. Add `NNNN-kebab-title.md` with the next number.
2. Use Status, Date, Context, Decision, Alternatives considered, Consequences, Links.
3. Keep the record to one screen; link fleet ADRs in app-ui instead of restating them.
4. Update this index.
