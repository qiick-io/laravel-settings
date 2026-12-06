<?php

declare(strict_types=1);

namespace Qiick\Settings\Support;

/** @internal Validates identifiers that must have the same identity on every database engine. */
final class StorageIdentifier
{
    // Column widths of the settings table. Line coverage never records a constant declaration, so Pest
    // reports mutants of these values as uncovered; the scope, group and key limits are pinned by boundary tests.
    public const int MAX_SCOPE_NAME_LENGTH = 32; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_SCOPE_ID_LENGTH = 64; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_GROUP_LENGTH = 64; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_KEY_LENGTH = 191; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    // value_version is a smallint, which PostgreSQL only has signed.
    public const int MAX_VALUE_VERSION = 32767; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_ENCRYPTION_DRIVER_LENGTH = 255; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_PUBLIC_ID_LENGTH = 36; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public static function isValid(string $identifier, int $maximumLength): bool
    {
        // MySQL and MariaDB's binary collation can ignore trailing spaces.
        return preg_match('/\A[^\x00]{1,'.$maximumLength.'}\z/u', $identifier) === 1
            && ! str_ends_with($identifier, ' ');
    }
}
