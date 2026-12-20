<?php

declare(strict_types=1);

namespace Qiick\Settings\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;

/**
 * Stores JSON values or ciphertext without interpreting the declared setting type.
 *
 * @property int $id
 * @property string $key
 * @property string $scope
 * @property string $group
 * @property mixed $value
 * @property string|null $encryption
 * @property int $revision
 * @property string|null $updated_by
 *
 * @internal
 */
final class Setting extends Model
{
    public const string TABLE = 'settings';

    protected $table = self::TABLE;

    /** @return non-empty-array<array-key, string> */
    public function getHidden(): array
    {
        return [...parent::getHidden(), 'id', 'value', 'metadata', 'updated_by'];
    }

    /** The shape version of `value`; drivers may return the smallint as a numeric string. */
    public function storedValueVersion(): int
    {
        $version = $this->getRawOriginal('value_version');

        return is_numeric($version) ? (int) $version : 1;
    }

    /** Database timestamps are stored without a timezone and always represent UTC. */
    protected function asDateTime($value): DateTimeInterface
    {
        if (is_string($value) && ! is_numeric($value)) {
            $value = Date::parse($value, 'UTC');
        }

        return parent::asDateTime($value)->utc();
    }

    /** Keep whole floats distinct from integers on a JSON round trip. */
    protected function asJson($value, $flags = JSON_PRESERVE_ZERO_FRACTION): string|false
    {
        return json_encode($value, $flags | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Decode stored JSON the way rc.1 and rc.2 did.
     *
     * Associative `json_decode()` without throwing reads a map whose key starts
     * with NUL, and it turns malformed SQLite JSON into null instead of a read
     * exception. Object decoding rejects the NUL key, and `JSON_THROW_ON_ERROR`
     * rejects the malformed text. An empty object and an empty list both become
     * `[]`. Integers beyond `PHP_INT_MAX` still round to floats on this read;
     * archive export and `SettingsVerification::json()` keep the stored digits.
     *
     * @return Attribute<mixed, mixed>
     */
    protected function value(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value): mixed {
                if ($value === null || $value === '') {
                    return null;
                }

                if (! is_string($value)) {
                    return $value;
                }

                return json_decode($value, true);
            },
            set: function (mixed $value): ?string {
                if ($value === null) {
                    return null;
                }

                $encoded = $this->asJson($value);

                return $encoded === false ? null : $encoded;
            },
        );
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'metadata' => 'array',
        ];
    }
}
