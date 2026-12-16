# 0007 Ship Laravel Boost guidance in the package

## Status

Accepted

## Date

2026-12-16

## Context

Applications use their chosen coding agent. An agent working on settings needs the package's rules for scope, revisions and secret handling.

## Decision

Include a concise guideline and a skill for adding a typed setting in the package's Composer distribution. Laravel Boost discovers both when an adopter runs `php artisan boost:install`. The adopter selects the package and the corresponding features in the installer.

## Alternatives considered

- Copy instructions into each application. Copies would drift between products and package versions.
- Require Boost from the package. Applications already choose whether to use it as a development tool.

## Consequences

Maintain the guidance alongside the README and public API docs. Application setup continues to use the standard Boost command and the adopter's agent selection.

## Links

- [Laravel Settings pilot pull request](https://github.com/qiick-io/laravel-settings/pull/78)
- [Laravel Boost package guidelines and skills](https://laravel.com/docs/13.x/boost#third-party-package-ai-guidelines)
