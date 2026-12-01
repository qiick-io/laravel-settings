<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use Illuminate\Database\Connection;
use Qiick\Settings\ScopeRef;
use RuntimeException;

/** @internal Serializes mutations of each group even before its first setting exists. */
final class SettingsWriteLock
{
    public const string TABLE = 'settings_write_locks';

    // Must stay a power of two: a bucket is the group hash masked with MAX_BUCKET_ID, and the migration seeds
    // one lock row per bucket. Line coverage never records a constant declaration, so Pest reports these
    // mutants as uncovered.
    public const int BUCKET_COUNT = 64; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_BUCKET_ID = self::BUCKET_COUNT - 1; // @pest-mutate-ignore: MinusToPlus,IncrementInteger,DecrementInteger

    /** @param list<string> $groups */
    public function acquire(Connection $connection, ScopeRef $scope, array $groups): void
    {
        $buckets = [];

        foreach ($groups as $group) {
            // The full natural key, so the lock follows the unique key; a group outside any
            // organisation keeps the three-part identity it always hashed to.
            $identity = $scope->organisationId === null
                ? [$scope->scope, $scope->id, $group]
                : [$scope->scope, $scope->id, $scope->organisationId, $group];
            $bucket = crc32(serialize($identity)) & self::MAX_BUCKET_ID;
            $buckets[$bucket] = $bucket;
        }

        sort($buckets, SORT_NUMERIC);

        $this->lockBuckets($connection, $buckets);
    }

    public function acquireAll(Connection $connection): void
    {
        $this->lockBuckets($connection, range(0, self::MAX_BUCKET_ID));
    }

    /** @param list<int> $buckets */
    private function lockBuckets(Connection $connection, array $buckets): void
    {
        if ($connection->getDriverName() === 'sqlite') {
            // A first write reserves the SQLite database as BEGIN IMMEDIATE
            // would, including when Laravel joins a caller's transaction.
            $locked = $connection->table(self::TABLE)
                ->whereIn('id', $buckets)
                ->update(['id' => $connection->raw('id')]);

            if ($locked !== count($buckets)) {
                throw new RuntimeException('The settings write lock rows are missing.');
            }

            return;
        }

        foreach ($buckets as $bucket) {
            $row = $connection->table(self::TABLE)->where('id', $bucket);

            if ($row->lockForUpdate()->value('id') === null) {
                throw new RuntimeException('A settings write lock row is missing.');
            }

            // Under snapshot isolation, PostgreSQL must detect transactions
            // whose snapshots predate the preceding writer's lock.
            $row->update(['id' => $bucket]);
        }
    }
}
