<?php

declare(strict_types=1);

namespace Qiick\Settings\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PDOException;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Database\SettingsSchemaService;
use Qiick\Settings\Database\SettingsWriteLock;
use Qiick\Settings\Definition;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Support\SecretEnvelope;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;

/** @internal Checks package configuration and the live schema before deployment. */
final class CheckSettingsCommand extends Command
{
    protected $signature = 'settings:check';

    protected $description = 'Check the settings package for deployment';

    public function handle(SettingsConfig $config, DefinitionRegistry $definitions, SettingsSchemaService $schemaChecks): int
    {
        try {
            $config->shouldLoadMigrations();
            $config->validateStorageOptions();
            SecretEnvelope::cipherForWrites();
            $hasSecrets = array_any($definitions->definitions(), static fn (Definition $definition): bool => $definition->isSecret());
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($hasSecrets) {
            try {
                SecretEnvelope::currentMarker();
            } catch (RuntimeException) {
                $this->error('APP_KEY is missing or does not fit app.cipher, but the settings schema declares secrets.');

                return self::FAILURE;
            }
        }

        try {
            $connection = Schema::getConnection();
            $problems = $schemaChecks->problems($connection->getSchemaBuilder(), $config->scopeIdColumn());

            if ($problems !== []) {
                foreach ($problems as $problem) {
                    $this->error(OutputFormatter::escape($problem));
                }

                $this->error('The live settings schema needs attention. Run the pending migrations, then see the section for the version you upgraded from in https://github.com/qiick-io/laravel-settings/blob/develop/UPGRADING.md.');

                return self::FAILURE;
            }

            $hasInvalidLockId = $connection->table(SettingsWriteLock::TABLE)->useWritePdo()
                ->whereNotBetween('id', [0, SettingsWriteLock::MAX_BUCKET_ID])->exists();
        } catch (PDOException) {
            $this->error('Could not inspect the settings table.');

            return self::FAILURE;
        }

        if ($hasInvalidLockId) {
            $this->error('The settings write locks table has an ID outside 0 through '.SettingsWriteLock::MAX_BUCKET_ID.'. See https://github.com/qiick-io/laravel-settings/blob/develop/UPGRADING.md#write-lock-table.');

            return self::FAILURE;
        }

        if ($config->shouldAcceptLegacySecrets()) {
            $this->warn('settings.encryption.accept_legacy is on. Turn it off once settings:reencrypt --dry-run reports 0 rows.');
        }

        $this->info('Settings configuration and table are ready.');

        return self::SUCCESS;
    }
}
