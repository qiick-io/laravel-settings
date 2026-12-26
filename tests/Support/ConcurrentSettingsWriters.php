<?php

declare(strict_types=1);

namespace Qiick\Settings\Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Runs the same write in several PHP processes, each on its own database connection. */
final class ConcurrentSettingsWriters
{
    /**
     * @param  Closure(): void  $write
     * @return list<string> one "class: message" line per failed write
     */
    public function failures(int $writerCount, int $writesPerWriter, Closure $write): array
    {
        // A child must never inherit the parent's open database connection.
        DB::disconnect();
        $output = tempnam(sys_get_temp_dir(), 'settings-writers-');

        if ($output === false) {
            throw new RuntimeException('Could not create the writers output file.');
        }

        $startAt = microtime(true) + 0.5;
        $processIds = [];

        for ($writer = 0; $writer < $writerCount; $writer++) {
            $processId = pcntl_fork();

            if ($processId === -1) {
                throw new RuntimeException('Could not fork a settings writer.');
            }

            if ($processId === 0) {
                $this->run($writesPerWriter, $write, $output, $startAt);
            }

            $processIds[] = $processId;
        }

        $failures = [];

        foreach ($processIds as $processId) {
            pcntl_waitpid($processId, $status);

            if (! pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0) {
                $failures[] = 'A settings writer process crashed.';
            }
        }

        $lines = file($output, FILE_IGNORE_NEW_LINES) ?: [];
        unlink($output);

        return [...$failures, ...$lines];
    }

    /** @param Closure(): void $write */
    private function run(int $writesPerWriter, Closure $write, string $output, float $startAt): never
    {
        DB::purge();
        DB::connection()->getPdo();
        // Every writer connects first, then all of them start together.
        time_sleep_until($startAt);

        for ($attempt = 0; $attempt < $writesPerWriter; $attempt++) {
            app()->forgetScopedInstances();

            try {
                $write();
            } catch (Throwable $exception) {
                $line = $exception::class.': '.strtok($exception->getMessage(), "\n")."\n";
                file_put_contents($output, $line, FILE_APPEND | LOCK_EX);
            }
        }

        DB::disconnect();
        exit(0);
    }
}
