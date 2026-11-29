<?php

declare(strict_types=1);

namespace Qiick\Settings\Support;

/** @internal Validates identifiers that must have the same identity on every database engine. */
final class StorageIdentifier
{
    // PEST cannot cover constant declarations, so their limits are proved through validation boundaries.
    public const int MAX_SCOPE_NAME_LENGTH = 32; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_SCOPE_ID_LENGTH = 36; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_GROUP_LENGTH = 64; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_KEY_LENGTH = 191; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_ENCRYPTION_DRIVER_LENGTH = 16; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public const int MAX_PUBLIC_ID_LENGTH = 36; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public static function isValid(string $identifier, int $maximumLength): bool
    {
        // MySQL and MariaDB's binary collation can ignore trailing spaces.
        return preg_match('/\A[^\x00]{1,'.$maximumLength.'}\z/u', $identifier) === 1
            && ! str_ends_with($identifier, ' ');
    }
}
