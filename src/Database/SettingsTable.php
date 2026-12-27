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
use stdClass;

/** @internal Uses the same primary connection and canonical scope column for every lookup. */
final readonly class SettingsTable
{
    // The largest revision PostgreSQL's signed integer column can store, so every engine shares one limit.
    // Line coverage never records a constant declaration, so Pest reports its mutants as uncovered; the
    // archive and runtime tests pin the boundary.
    public const int MAX_REVISION = 2147483647; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    // Keep the generation above the group counter's 31 bits, preserving the original integers in generation zero.
    private const int GENERATION_SIZE = self::MAX_REVISION + 1; // @pest-mutate-ignore: PlusToMinus,IncrementInteger,DecrementInteger

    public const string REVISIONS_TABLE = 'settings_group_revisions';

    private const string GENERATIONS_TABLE = 'settings_revision_generations';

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
        $row = $this->groupRevision($scope, $group)->first(['revision', 'generation']);
        $revision = $this->groupSequence($scope, $group, $row);

        return self::revisionToken($this->integerRevision($row->generation ?? null), $revision);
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

        $revision = $row->lockForUpdate()->first(['revision', 'generation']);

        if ($revision === null) {
            // An erasure committed after the snapshot of this transaction, which still shows the deleted row.
            $row->insertOrIgnore($this->groupIdentity($scope, $group));
            $revision = $row->lockForUpdate()->first(['revision', 'generation']);
        }

        if ($revision === null) {
            throw new RuntimeException('A settings group revision row is unavailable. Ensure the settings group revisions table is writable.');
        }

        return self::revisionToken($this->integerRevision($revision->generation), $this->groupSequence($scope, $group, $revision));
    }

    /** Stores the revision after {@see lockedRevision()} created and locked the group's row. */
    public function storeRevision(ScopeRef $scope, string $group, int $revision): void
    {
        $this->groupRevision($scope, $group)->update([
            'revision' => self::sequence($revision),
            'generation' => intdiv($revision, self::GENERATION_SIZE),
        ]);
    }

    private function groupSequence(ScopeRef $scope, string $group, ?stdClass $row): int
    {
        return max($this->integerRevision($row->revision ?? null), $this->storedRevision($scope, $group));
    }

    /** Allocates a fresh generation for an erasable group on its first tracked write. */
    public function nextWriteRevision(ScopeRef $scope, int $current): int
    {
        if (self::sequence($current) === self::MAX_REVISION) {
            throw new OverflowException('The settings group revision reached its storage limit.');
        }

        $next = $current + 1;
        $canBeErased = $scope->scope === 'user' || ($scope->organisationId !== null && $scope->scope !== 'organisation');

        if ($current > self::MAX_REVISION || ! $canBeErased) {
            return $next;
        }

        // The database sequence survives erasure without keeping an allocation row or any owner identifier.
        $table = $this->connection()->table(self::GENERATIONS_TABLE);
        $generation = $table->insertGetId([]);
        $table->where('id', $generation)->delete();

        return self::revisionToken($generation, $next);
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

    private static function revisionToken(int $generation, int $revision): int
    {
        return $generation * self::GENERATION_SIZE + $revision;
    }

    /** The per-group counter kept in setting rows and archives. */
    public static function sequence(int $revision): int
    {
        return $revision % self::GENERATION_SIZE;
    }

    private function integerRevision(mixed $maximum): int
    {
        return is_numeric($maximum) ? (int) $maximum : 0;
    }
}
