<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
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

    // Rows held in memory at once by a command that walks the whole table.
    public const int READ_CHUNK_SIZE = 200; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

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
        return $this->integerRevision($this->group($scope, $group)->max('revision'));
    }

    public function lockedRevision(ScopeRef $scope, string $group): int
    {
        return $this->integerRevision($this->group($scope, $group)->lockForUpdate()->pluck('revision')->max());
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
