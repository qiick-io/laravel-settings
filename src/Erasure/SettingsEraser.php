<?php

declare(strict_types=1);

namespace Qiick\Settings\Erasure;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PDOException;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Database\SettingsTable;
use Qiick\Settings\Database\SettingsWriteLock;
use Qiick\Settings\Events\SubjectErasedEvent;
use Qiick\Settings\Models\Setting;
use RuntimeException;
use SensitiveParameter;

/**
 * @api Erases the settings stored for one person using the fleet erasure contract.
 *
 * With an organisation, only rows of that organisation (`organisation_id`) are touched:
 * the person's own per-organisation settings are deleted and their authorship of that
 * organisation's rows is cleared; their global settings and other organisations stay.
 */
final readonly class SettingsEraser
{
    public const string DELETE = 'delete';

    public const string ANONYMISE = 'anonymise';

    public function __construct(
        private SettingsConfig $config,
        private SettingsTable $table,
        private SettingsWriteLock $locks,
        private SettingsGroupMemo $memo,
        private Dispatcher $events,
    ) {}

    /**
     * The fleet signature includes the internal user key, but ownership uses the public UUID.
     *
     * @param  'delete'|'anonymise'  $mode
     * @param  list<string>  $publicIds
     * @param  list<string>  $identifiers
     */
    public function erase(
        #[SensitiveParameter] string $userId,
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] string $mode,
        #[SensitiveParameter] array $publicIds = [],
        #[SensitiveParameter] array $identifiers = [],
        #[SensitiveParameter] ?string $organisationId = null,
        bool $dryRun = false,
    ): ErasureReport {
        $this->validate($userPublicId, $mode, $publicIds, $identifiers);

        if ($organisationId !== null && ! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('The organisation ID must be a UUID.');
        }

        try {
            $connection = $this->table->connection();
            $scopeColumn = $this->config->scopeIdColumn();
            $publicId = strtolower($userPublicId);
            $rows = $connection->table(Setting::TABLE)->useWritePdo()
                ->where('scope', 'user')->where($scopeColumn, $publicId);
            // Rows the person last wrote in other scopes stay; only the reference to them goes.
            $authoredRows = $connection->table(Setting::TABLE)->useWritePdo()->where('updated_by', $publicId)
                ->whereNot(fn (Builder $query): Builder => $query->where('scope', 'user')->where($scopeColumn, $publicId));

            $revisions = $connection->table(SettingsTable::REVISIONS_TABLE)->useWritePdo()
                ->where('scope', 'user')->where('scope_id', $publicId);

            if ($organisationId !== null) {
                $revisions->where('organisation_key', strtolower($organisationId));
                $rows->where('organisation_id', strtolower($organisationId));
                $authoredRows->where('organisation_id', strtolower($organisationId));
            }

            return $connection->transaction(function () use ($connection, $rows, $authoredRows, $revisions, $publicId, $mode, $dryRun): ErasureReport {
                if ($dryRun) {
                    $rowCount = $rows->count();
                    $authoredCount = $authoredRows->count();
                    $revisionCount = $revisions->count();
                } else {
                    // A new group may be created after any enumeration of this user's groups.
                    $this->locks->acquireAll($connection);
                    $rowCount = $rows->delete();
                    $revisionCount = $revisions->delete();
                    $authoredCount = $authoredRows->update(['updated_by' => null]);
                }

                $memoCount = $this->memo->countScope('user', $publicId);
                $report = new ErasureReport('qiick/laravel-settings', $mode, $dryRun, [
                    'settings' => $this->counts($rowCount, $authoredCount),
                    SettingsTable::REVISIONS_TABLE => $this->counts($revisionCount),
                    'cache:settings' => $this->counts($memoCount),
                ]);

                if (! $dryRun) {
                    $connection->afterCommit(function () use ($publicId, $report): void {
                        $this->memo->forgetScope('user', $publicId);
                        $this->events->dispatch(new SubjectErasedEvent($report));
                    });
                }

                return $report;
            });
        } catch (PDOException) {
            // A database exception can include the subject's identifier in its query bindings. Inside the caller's
            // transaction Laravel reports a deadlock as a DeadlockException, a PDOException that repeats them.
            throw new RuntimeException('Could not erase user settings.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $publicIds
     * @param  array<array-key, mixed>  $identifiers
     */
    private function validate(
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] string $mode,
        #[SensitiveParameter] array $publicIds,
        #[SensitiveParameter] array $identifiers,
    ): void {
        if (! in_array($mode, [self::DELETE, self::ANONYMISE], true)) {
            throw new InvalidArgumentException('The erasure mode must be delete or anonymise.');
        }

        foreach ([$userPublicId, ...$publicIds] as $publicId) {
            if (! is_string($publicId) || ! Str::isUuid($publicId)) {
                throw new InvalidArgumentException('Every public ID must be a UUID.');
            }
        }

        foreach ($identifiers as $identifier) {
            if (! is_string($identifier) || trim($identifier) === '') {
                throw new InvalidArgumentException('Every identifier must be a non-empty string.');
            }
        }
    }

    /** @return array{deleted: int, anonymised: int, kept: 0, reason: null} */
    private function counts(int $deletedCount, int $anonymisedCount = 0): array
    {
        return [
            'deleted' => $deletedCount,
            'anonymised' => $anonymisedCount,
            'kept' => 0,
            'reason' => null,
        ];
    }
}
