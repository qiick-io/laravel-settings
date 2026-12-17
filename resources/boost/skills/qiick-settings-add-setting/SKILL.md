---
name: qiick-settings-add-setting
description: Declare a typed qiick/laravel-settings key, wire it into a Laravel application's schema, and test its scoped reads and edits.
---

# Add a typed setting

1. Find the application's tagged `Qiick\Settings\Contracts\SettingsSchemaContract` implementations. Check that the key is unique across them. Add the definition to `definitions(): array`. If adding a schema class, tag it in an application service provider with `$this->app->tag([ProductSettingsSchema::class], \Qiick\Settings\Contracts\SettingsSchemaContract::class)`.
2. Choose the type, default, group and allowed scopes. For an organisation-level preference, add a definition such as `Definition::bool('weekly_digest_enabled')->default(false)->in('notifications')->scopes('organisation')`. Import `Qiick\Settings\Definition`.
3. Inject `Qiick\Settings\Contracts\SettingsContract` and use `Qiick\Settings\ScopeRef::organisation($organisationUuid)` with the authorised organisation's public UUID. Read the preference with `$settings->bool('weekly_digest_enabled', $scope)`.
4. For an edit screen, read `$settings->revision('notifications', $scope)` before `$settings->forEdit('notifications', $scope)`. On save, authorize the same scope and pass the revision from the form as `expectedRevision` to `$settings->set(['weekly_digest_enabled' => $isEnabled], $scope, expectedRevision: $revision)`. Submit only validated values from that group and handle `Qiick\Settings\StaleSettingException` by reloading the edit values.
5. Test the default and saving a new value. For this example, verify that a second organisation still reads the default, that an instance-scope write is rejected, and that saving with a stale revision leaves the newer value intact. Run `php artisan settings:check` after migrating the application's test or development database.
