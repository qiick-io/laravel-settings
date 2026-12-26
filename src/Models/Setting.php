<?php

declare(strict_types=1);

namespace Qiick\Settings\Models;

use DateTimeInterface;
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

    /**
     * Decode stored JSON with the package decoder.
     *
     * The Eloquent `json` cast follows a host `Json::decodeUsing()` callback.
     * Typed reads, secrets, verification and re-encryption must keep reading
     * the stored document even when that callback rewrites other models.
     */
    public function decodedValue(): mixed
    {
        $raw = $this->getRawOriginal('value');

        // Null still returns from the non-string branch, and json_decode('', true)
        // is null, so these mutants leave the decoded result unchanged.
        if ($raw === null || $raw === '') { // @pest-mutate-ignore: BooleanOrToBooleanAnd,EmptyStringToNotEmpty
            return null; // @pest-mutate-ignore: RemoveEarlyReturn
        }

        if (! is_string($raw)) {
            return $raw;
        }

        return json_decode($raw, true);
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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'value' => 'json',
            'revision' => 'integer',
            'metadata' => 'array',
        ];
    }
}
