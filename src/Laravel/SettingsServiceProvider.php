<?php

declare(strict_types=1);

namespace Qiick\Settings\Laravel;

use Illuminate\Support\ServiceProvider;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Console\Commands\CheckSettingsCommand;
use Qiick\Settings\Console\Commands\ExportSettingsCommand;
use Qiick\Settings\Console\Commands\ImportSettingsCommand;
use Qiick\Settings\Console\Commands\ReencryptSettingsCommand;
use Qiick\Settings\Console\Commands\VerifySettingsCommand;
use Qiick\Settings\Contracts\SettingsActorResolverContract;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\DatabaseSettings;
use Qiick\Settings\ScopeRegistry;
use Qiick\Settings\Support\DefaultGuardActorResolver;
use Qiick\Settings\Support\DefinitionRegistry;

/** @internal Wires the package into the Laravel application. */
final class SettingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerConfiguration();
        $this->registerRegistries();
        $this->registerSettings();
        $this->registerActorResolver();
    }

    public function boot(SettingsConfig $config): void
    {
        $config->validateStorageOptions();

        $this->registerMigrations($config);
        $this->publishConfiguration();
        $this->registerCommands();
    }

    private function registerConfiguration(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__, 2).'/config/settings.php', 'settings');
    }

    private function registerRegistries(): void
    {
        $this->app->singleton(ScopeRegistry::class);
        $this->app->scoped(DefinitionRegistry::class);
    }

    private function registerSettings(): void
    {
        $this->app->scoped(SettingsContract::class, DatabaseSettings::class);
        $this->app->scoped(SettingsGroupMemo::class);
    }

    private function registerActorResolver(): void
    {
        // A product binds its own resolver to attribute API-key, MCP and other non-guard writes.
        $this->app->bindIf(SettingsActorResolverContract::class, DefaultGuardActorResolver::class);
    }

    private function registerMigrations(SettingsConfig $config): void
    {
        if ($config->shouldLoadMigrations()) {
            $this->loadMigrationsFrom(dirname(__DIR__, 2).'/database/migrations');
        }
    }

    private function publishConfiguration(): void
    {
        $this->publishes([
            dirname(__DIR__, 2).'/config/settings.php' => config_path('settings.php'),
        ], 'settings-config');
    }

    private function registerCommands(): void
    {
        $this->commands([
            CheckSettingsCommand::class,
            VerifySettingsCommand::class,
            ReencryptSettingsCommand::class,
            ExportSettingsCommand::class,
            ImportSettingsCommand::class,
        ]);
    }
}
