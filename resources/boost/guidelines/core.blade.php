## Qiick Laravel Settings

`qiick/laravel-settings` stores typed settings and encrypted secrets at instance, organisation and user scope. Install it with `composer require qiick/laravel-settings:^1.0@rc`, run `php artisan migrate`, then run `php artisan settings:check`. Publish `settings-config` with `php artisan vendor:publish --tag=settings-config` only when overriding a default.

- Declare each key once in a tagged `Qiick\Settings\Contracts\SettingsSchemaContract` implementation. Definitions default to the `app` group and `instance` scope. Opt in to other groups and scopes with `Definition::in()` and `Definition::scopes()`.
- Use `Qiick\Settings\Contracts\SettingsContract` for reads and writes to preserve validation, encryption and revisions. Authorize the exact scope in the application's policy. Use public UUIDs for owners and distinguish `ScopeRef::user()` from `ScopeRef::userInOrganisation()`.
- Read `revision($group, $scope)` before `forEdit($group, $scope)`. Pass that revision as `expectedRevision` to `set()` when saving that one group. Handle `Qiick\Settings\StaleSettingException` by reloading the values before retrying an edit.
- Declare secrets with `Definition::string($key)->secret()` and leave their default null. Use the `has_<key>` flag from `forEdit()` for forms. Call `secret($key, $scope)?->reveal()` only at the point of use and keep plaintext out of responses and logs.
- Keep `settings.encryption.strict` enabled so unreadable secrets throw instead of being treated as absent.
