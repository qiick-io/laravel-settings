<?php

declare(strict_types=1);

use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Laravel\SettingsServiceProvider;

it('loads the storage options from the configuration file at boot', function (): void {
    expect(config('settings.columns'))->toBe(['scope_id' => 'scope_id'])
        ->and(config('settings.encryption'))->toBe(['strict' => true, 'accept_legacy' => false]);
});

it('supplies nested defaults for an older published configuration', function (): void {
    config(['settings.columns' => [], 'settings.encryption' => []]);
    $settingsConfig = $this->app->make(SettingsConfig::class);

    expect($settingsConfig->scopeIdColumn())->toBe('scope_id')
        ->and($settingsConfig->shouldUseStrictEncryption())->toBeTrue()
        ->and($settingsConfig->shouldAcceptLegacySecrets())->toBeFalse();
});

it('supports an alternative scope column and explicitly disabled strict encryption', function (): void {
    config([
        'settings.migrations.load' => false,
        'settings.columns.scope_id' => 'scope_ref',
        'settings.encryption.strict' => false,
    ]);
    $settingsConfig = $this->app->make(SettingsConfig::class);

    $settingsConfig->validateStorageOptions();

    expect($settingsConfig->scopeIdColumn())->toBe('scope_ref')
        ->and($settingsConfig->shouldUseStrictEncryption())->toBeFalse();
});

it('rejects a custom scope column at boot while package migrations are enabled', function (): void {
    config(['settings.columns.scope_id' => 'scope_ref']);
    $diagnostic = 'settings.columns.scope_id must be scope_id when settings.migrations.load is true. Set settings.migrations.load to false for a product-managed settings table with a custom column.';

    expect(fn () => $this->app->call([new SettingsServiceProvider($this->app), 'boot']))
        ->toThrow(InvalidArgumentException::class, $diagnostic);
    $this->artisan('settings:check')->expectsOutput($diagnostic)->assertFailed();
});

it('fails boot when a present storage option is invalid', function (string $option, mixed $value): void {
    config(['settings.migrations.load' => false, $option => $value]);

    expect(fn () => $this->app->call([new SettingsServiceProvider($this->app), 'boot']))
        ->toThrow(InvalidArgumentException::class, $option);
})->with([
    'nonboolean strict' => ['settings.encryption.strict', 'false'],
    'legacy switch that is not a boolean' => ['settings.encryption.accept_legacy', 'yes'],
    'null strict' => ['settings.encryption.strict', null],
    'null scope column' => ['settings.columns.scope_id', null],
    'empty scope column' => ['settings.columns.scope_id', ''],
    'overlong scope column' => ['settings.columns.scope_id', str_repeat('a', 64)],
    'scope column beyond the index limit' => ['settings.columns.scope_id', str_repeat('a', 65)],
    'column expression' => ['settings.columns.scope_id', 'scope_id->name'],
    'organisation ID column' => ['settings.columns.scope_id', 'organisation_id'],
    'organisation key column' => ['settings.columns.scope_id', 'organisation_key'],
    'value version column' => ['settings.columns.scope_id', 'value_version'],
]);

it('reads the legacy switch from an environment value of 0 or 1', function (string $value, bool $isAccepted): void {
    config(['settings.encryption.accept_legacy' => $value]);

    expect($this->app->make(SettingsConfig::class)->shouldAcceptLegacySecrets())->toBe($isAccepted);
})->with([['0', false], ['1', true]]);

it('accepts a scope column at the longest indexable name length', function (): void {
    $column = str_repeat('a', 63);
    config(['settings.columns.scope_id' => $column]);

    expect($this->app->make(SettingsConfig::class)->scopeIdColumn())->toBe($column);
});

it('keeps scope column aliases separate from the other settings columns', function (string $column): void {
    config(['settings.migrations.load' => false, 'settings.columns.scope_id' => strtoupper($column)]);

    expect(fn () => $this->app->make(SettingsConfig::class)->validateStorageOptions())
        ->toThrow(InvalidArgumentException::class, 'settings.columns.scope_id must differ from the other settings columns.');
})->with([
    'id', 'scope', 'organisation_id', 'organisation_key', 'group', 'key', 'value', 'encryption',
    'value_version', 'revision', 'metadata', 'updated_by', 'created_at', 'updated_at',
]);

it('reports the configured key if storage validation fails during the deploy check', function (): void {
    config(['settings.encryption.strict' => 'synthetic-invalid-option']);

    $this->artisan('settings:check')
        ->expectsOutput('settings.encryption.strict must be a boolean.')
        ->doesntExpectOutput('synthetic-invalid-option')
        ->assertExitCode(1);
});
