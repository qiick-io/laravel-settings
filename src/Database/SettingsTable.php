<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use OverflowException;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use RuntimeException;

/** @internal Uses the same primary connection and canonical scope column for every lookup. */
final readonly class SettingsTable
{
    // The largest revision PostgreSQL's signed integer column can store, so every engine shares one limit.
    // Line coverage never records a constant declaration, so Pest reports its mutants as uncovered; the
    // archive and runtime tests pin the boundary.
    public const int MAX_REVISION = 2147483647; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const string REVISIONS_TABLE = 'settings_group_revisions';

    public function __construct(private SettingsConfig $config) {}

    public function connection(): Connection
    {
        return (new Setting)->getConnection();
    }

    /** @return Builder<Setting> */
    public function group(ScopeRef $scope, string $group): Builder
    {
        return Setting::query()
            ->useWritePdo()
            ->where('scope', $scope->scope)
            ->where($this->config->scopeIdColumn(), $scope->id)
            ->where('organisation_key', $scope->organisationKey())
            ->where('group', $group);
    }

    public function revision(ScopeRef $scope, string $group): int
    {
        return max(
            $this->integerRevision($this->groupRevision($scope, $group)->value('revision')),
            $this->storedRevision($scope, $group),
        );
    }

    /**
     * Reads the revision a writer builds on. The caller holds the group's write lock.
     *
     * The locking read targets an existing primary key, so InnoDB takes no gap lock and returns the
     * committed revision even when the caller's transaction already has an older snapshot.
     */
    public function lockedRevision(ScopeRef $scope, string $group): int
    {
        $row = $this->groupRevision($scope, $group);

        if (! $row->exists()) {
            $row->insertOrIgnore($this->groupIdentity($scope, $group));
        }

        $revision = $row->lockForUpdate()->value('revision');

        if ($revision === null) {
            // An erasure committed after the snapshot of this transaction, which still shows the deleted row.
            $row->insertOrIgnore($this->groupIdentity($scope, $group));
            $revision = $row->lockForUpdate()->value('revision');
        }

        if ($revision === null) {
            throw new RuntimeException('A settings group revision row is unavailable. Ensure the settings group revisions table is writable.');
        }

        return max($this->integerRevision($revision), $this->storedRevision($scope, $group));
    }

    /** Stores the revision after {@see lockedRevision()} created and locked the group's row. */
    public function storeRevision(ScopeRef $scope, string $group, int $revision): void
    {
        $this->groupRevision($scope, $group)->update(['revision' => $revision]);
    }

    /**
     * The largest revision on the group's settings. It covers a group written before the revisions table
     * existed, by an older release during a deploy, or restored from an archive.
     */
    private function storedRevision(ScopeRef $scope, string $group): int
    {
        return $this->integerRevision($this->group($scope, $group)->max('revision'));
    }

    private function groupRevision(ScopeRef $scope, string $group): QueryBuilder
    {
        return $this->connection()->table(self::REVISIONS_TABLE)->useWritePdo()->where($this->groupIdentity($scope, $group));
    }

    /** @return array{scope: string, scope_id: string, organisation_key: string, group: string} */
    private function groupIdentity(ScopeRef $scope, string $group): array
    {
        return [
            'scope' => $scope->scope,
            'scope_id' => $scope->id,
            'organisation_key' => $scope->organisationKey(),
            'group' => $group,
        ];
    }

    public function identityOf(Setting $row): string
    {
        $identity = $row->getRawOriginal('id');

        if (! is_int($identity) && ! is_string($identity)) {
            throw new RuntimeException('A settings row has an invalid identity.');
        }

        return (string) $identity;
    }

    public static function nextRevision(int $revision): int
    {
        if ($revision >= self::MAX_REVISION) {
            throw new OverflowException('The settings group revision reached its storage limit.');
        }

        return $revision + 1;
    }

    private function integerRevision(mixed $maximum): int
    {
        return is_numeric($maximum) ? (int) $maximum : 0;
    }
}
