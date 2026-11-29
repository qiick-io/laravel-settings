<?php

declare(strict_types=1);

namespace Qiick\Settings\Laravel;

use Illuminate\Support\ServiceProvider;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Console\CheckSettingsCommand;
use Qiick\Settings\Console\SettingsExportCommand;
use Qiick\Settings\Console\SettingsImportCommand;
use Qiick\Settings\Console\SettingsReencryptCommand;
use Qiick\Settings\Console\SettingsVerifyCommand;
use Qiick\Settings\DatabaseSettings;
use Qiick\Settings\ScopeRegistry;
use Qiick\Settings\Settings;
use Qiick\Settings\SettingsActorResolver;
use Qiick\Settings\Support\DefaultGuardActorResolver;
use Qiick\Settings\Support\DefinitionRegistry;

/** @internal Wires the package into the Laravel application. */
final class SettingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 2).'/config/settings.php', 'settings');
        $this->app->singleton(ScopeRegistry::class);
        $this->app->scoped(DefinitionRegistry::class);
        $this->app->scoped(Settings::class, DatabaseSettings::class);
        $this->app->scoped(SettingsGroupMemo::class);
        // A product binds its own resolver to attribute API-key, MCP and other non-guard writes.
        $this->app->bindIf(SettingsActorResolver::class, DefaultGuardActorResolver::class);
    }

    public function boot(SettingsConfig $config): void
    {
        $config->validateStorageOptions();

        if ($config->shouldLoadMigrations()) {
            $this->loadMigrationsFrom(dirname(__DIR__, 2).'/database/migrations');
        }

        $this->publishes([
            dirname(__DIR__, 2).'/config/settings.php' => config_path('settings.php'),
        ], 'settings-config');

        $this->commands([
            CheckSettingsCommand::class,
            SettingsVerifyCommand::class,
            SettingsReencryptCommand::class,
            SettingsExportCommand::class,
            SettingsImportCommand::class,
        ]);
    }
}
