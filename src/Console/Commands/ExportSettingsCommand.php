<?php

declare(strict_types=1);

namespace Qiick\Settings\Console\Commands;

use Illuminate\Console\Command;
use Qiick\Settings\Database\OrphanedSettingException;
use Qiick\Settings\Database\SettingsArchive;
use SensitiveParameter;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** @internal Writes a verified settings backup as JSON. */
final class ExportSettingsCommand extends Command
{
    protected $signature = 'settings:export';

    protected $description = 'Export settings and their ciphertext as JSON';

    public function handle(SettingsArchive $archive): int
    {
        try {
            $archive->export(function (#[SensitiveParameter] string $json): void {
                $this->output->write($json, options: OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);
            });
        } catch (OrphanedSettingException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable) {
            $this->error('Could not export the settings store.');
            $this->line('Run php artisan settings:verify. After a key rotation, run php artisan settings:reencrypt before the export.');

            return self::FAILURE;
        }

        $this->output->writeln('', OutputInterface::OUTPUT_RAW | OutputInterface::VERBOSITY_QUIET);

        return self::SUCCESS;
    }
}
