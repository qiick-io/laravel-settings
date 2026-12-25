<?php

declare(strict_types=1);

namespace Qiick\Settings\Console\Commands;

use Illuminate\Console\Command;
use Qiick\Settings\Database\SettingsKeyRotation;
use Throwable;

/** @internal Moves ciphertext from previous Laravel keys to the current key. */
final class ReencryptSettingsCommand extends Command
{
    protected $signature = 'settings:reencrypt {--dry-run : Count rows without updating them}';

    protected $description = 'Re-encrypt settings stored with a previous Laravel key';

    public function handle(SettingsKeyRotation $rotation): int
    {
        $isDryRun = $this->option('dry-run') === true;

        try {
            $result = $rotation->run($isDryRun);
        } catch (Throwable) {
            $this->error('Could not finish settings re-encryption.');

            return self::FAILURE;
        }

        $eligible = $result['eligible'];

        if ($isDryRun) {
            $this->info("{$eligible} settings rows need re-encryption.");
        } else {
            $this->info("Re-encrypted {$eligible} settings rows.");
        }

        if ($result['unreadable'] > 0) {
            $this->error("{$result['unreadable']} encrypted settings rows could not be read.");

            if ($result['refused'] > 0) {
                $this->line("{$result['refused']} of them use a legacy encryption format, refused while settings.encryption.accept_legacy is off. If they come from an upgrade, see https://github.com/qiick-io/laravel-settings/blob/develop/UPGRADING.md#legacy-secrets. If not, treat them as tampered with.");
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
