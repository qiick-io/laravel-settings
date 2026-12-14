<?php

declare(strict_types=1);

namespace Qiick\Settings\Laravel;

use Illuminate\Support\Arr;
use Illuminate\Support\ServiceProvider;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Console\Commands\CheckSettingsCommand;
use Qiick\Settings\Console\Commands\ExportSettingsCommand;
use Qiick\Settings\Console\Commands\ImportSettingsCommand;
use Qiick\Settings\Console\Commands\ReencryptSettingsCommand;
use Qiick\Settings\Console\Commands\VerifySettingsCommand;
use Qiick\Settings\Contracts\SettingsActorResolverContract;
use Qiick\Settings\Contracts\SettingsChangeRecorderContract;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\DatabaseSettings;
use Qiick\Settings\ScopeRegistry;
use Qiick\Settings\Support\DefaultGuardActorResolver;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Support\NullSettingsChangeRecorder;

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

    /**
     * Merge the shipped config key by key (F1). Laravel's merge is shallow, so an older
     * published copy with `'migrations' => []` would hide the shipped, env-resolved
     * `load` default; every missing nested key takes the shipped value instead. A
     * published section that is not an array is left alone for validation to report.
     */
    private function registerConfiguration(): void
    {
        if ($this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make('config');
        /** @var array<string, array<string, mixed>> $shippedOptions the package's own config file */
        $shippedOptions = require dirname(__DIR__, 2).'/config/settings.php';

        foreach (Arr::dot($shippedOptions) as $key => $shippedValue) {
            $section = strtok($key, '.');

            if ($config->has("settings.{$key}")
                || ($config->has("settings.{$section}") && ! is_array($config->get("settings.{$section}")))) {
                continue;
            }

            $config->set("settings.{$key}", $shippedValue);
        }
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
        // laravel-audit or a product binds a recorder that keeps the history of settings writes.
        $this->app->bindIf(SettingsChangeRecorderContract::class, NullSettingsChangeRecorder::class);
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
