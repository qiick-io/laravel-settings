<?php

declare(strict_types=1);

namespace Qiick\Settings\Support;

use JsonException;
use stdClass;

/**
 * @internal Decodes stored JSON into the PHP shapes settings reads already use,
 * while keeping an empty JSON object distinct from an empty list.
 *
 * Associative `json_decode()` turns both `{}` and `[]` into `[]`. Hosts already
 * receive non-empty JSON objects as arrays, so only the empty object stays a
 * `stdClass`. Nested empty objects keep that distinction too.
 */
final class JsonValue
{
    /**
     * @throws JsonException when the stored text is not valid JSON
     */
    public static function decode(string $json): mixed
    {
        return self::forPhp(json_decode($json, flags: JSON_THROW_ON_ERROR));
    }

    public static function forPhp(mixed $decoded): mixed
    {
        if (is_array($decoded)) {
            $converted = [];

            foreach ($decoded as $key => $item) {
                $converted[$key] = self::forPhp($item);
            }

            return $converted;
        }

        if (! $decoded instanceof stdClass) {
            return $decoded;
        }

        $properties = get_object_vars($decoded);

        if ($properties === []) {
            return $decoded;
        }

        $map = [];

        foreach ($properties as $key => $item) {
            $map[$key] = self::forPhp($item);
        }

        return $map;
    }

    public static function isEmptyObject(mixed $value): bool
    {
        return $value instanceof stdClass && get_object_vars($value) === [];
    }
}
