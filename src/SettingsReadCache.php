<?php

declare(strict_types=1);

namespace Qiick\Settings;

use Qiick\Settings\Cache\SettingsGroupMemo;

/** @api Lets applications refresh settings reads in the current request or job. */
final class SettingsReadCache
{
    private function __construct() {}

    /**
     * @api Drops the group's cached rows for this scope so the next read fetches them again.
     * A null scope selects instance settings. Only the current request or job is affected.
     */
    public static function invalidateGroup(string $group, ?ScopeRef $scope = null): void
    {
        app(SettingsGroupMemo::class)->forget($scope ?? ScopeRef::instance(), $group);
    }
}
