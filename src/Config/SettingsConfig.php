<?php

declare(strict_types=1);

namespace Qiick\Settings\Config;

use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;

/** @internal Reads and validates package options from Laravel configuration. */
final readonly class SettingsConfig
{
    // Line coverage never records a constant declaration, so Pest reports mutants of these values as
    // uncovered; the config tests pin each default by reading a published config that lacks the key.
    public const string DEFAULT_SCOPE_ID_COLUMN = 'scope_id';

    public const bool DEFAULT_MIGRATION_LOADING = true; // @pest-mutate-ignore: TrueToFalse

    public const bool DEFAULT_STRICT_ENCRYPTION = true; // @pest-mutate-ignore: TrueToFalse

    public const bool DEFAULT_LEGACY_ACCEPTANCE = false; // @pest-mutate-ignore: FalseToTrue

    // PostgreSQL truncates identifiers longer than 63 bytes, the shortest limit of the supported engines.
    private const int MAX_COLUMN_NAME_LENGTH = 63; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function __construct(private Repository $config) {}

    public function shouldLoadMigrations(): bool
    {
        return $this->environmentBool('settings.migrations.load', self::DEFAULT_MIGRATION_LOADING);
    }

    public function shouldAcceptLegacySecrets(): bool
    {
        return $this->environmentBool('settings.encryption.accept_legacy', self::DEFAULT_LEGACY_ACCEPTANCE);
    }

    public function shouldUseStrictEncryption(): bool
    {
        return $this->bool('settings.encryption.strict', self::DEFAULT_STRICT_ENCRYPTION);
    }

    /** @return non-empty-string */
    public function scopeIdColumn(): string
    {
        $key = 'settings.columns.scope_id';
        $column = $this->config->get($key, self::DEFAULT_SCOPE_ID_COLUMN);
        $maximumRemainingLength = self::MAX_COLUMN_NAME_LENGTH - 1;

        if (! is_string($column)
            || preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]{0,'.$maximumRemainingLength.'}\z/', $column) !== 1) {
            throw new InvalidArgumentException("{$key} must name a database column.");
        }

        if (in_array(strtolower($column), [
            'id', 'scope', 'organisation_id', 'organisation_key', 'group', 'key', 'value', 'encryption',
            'value_version', 'revision', 'metadata', 'updated_by', 'created_at', 'updated_at',
        ], true)) {
            throw new InvalidArgumentException("{$key} must differ from the other settings columns.");
        }

        return $column;
    }

    public function validateStorageOptions(): void
    {
        foreach (['migrations', 'columns', 'encryption'] as $section) {
            if (! is_array($this->config->get("settings.{$section}", []))) {
                throw new InvalidArgumentException("settings.{$section} must be an array.");
            }
        }

        if ($this->scopeIdColumn() !== self::DEFAULT_SCOPE_ID_COLUMN && $this->shouldLoadMigrations()) {
            throw new InvalidArgumentException('settings.columns.scope_id must be scope_id when settings.migrations.load is true. Set settings.migrations.load to false for a product-managed settings table with a custom column.');
        }

        $this->shouldUseStrictEncryption();
        $this->shouldAcceptLegacySecrets();
    }

    private function environmentBool(string $key, bool $default): bool
    {
        // Laravel's env() casts true/false, but leaves 0 and 1 as strings. Operators
        // commonly write those in .env, and a published copy still calls env() itself.
        // A variable left blank (`NAME=`) arrives as an empty string and means "not set".
        return match ($this->config->get($key, $default)) {
            '0' => false,
            '1' => true,
            '' => $default,
            default => $this->bool($key, $default),
        };
    }

    private function bool(string $key, bool $default): bool
    {
        $value = $this->config->get($key, $default);

        if (! is_bool($value)) {
            throw new InvalidArgumentException("{$key} must be a boolean.");
        }

        return $value;
    }
}
