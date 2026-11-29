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

    // PostgreSQL truncates identifiers longer than 63 bytes, the shortest limit of the supported engines.
    private const int MAX_COLUMN_NAME_LENGTH = 63; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function __construct(private Repository $config) {}

    /**
     * @deprecated Published config files should use the literal default. Kept for beta configs that still call it.
     */
    public static function defaultMigrationLoading(): bool
    {
        return self::DEFAULT_MIGRATION_LOADING;
    }

    public function shouldLoadMigrations(): bool
    {
        return $this->bool('settings.migrations.load', self::DEFAULT_MIGRATION_LOADING);
    }

    /**
     * @deprecated Published config files should use the literal default. Kept for beta configs that still call it.
     */
    public static function defaultStrictEncryption(): bool
    {
        return self::DEFAULT_STRICT_ENCRYPTION;
    }

    public function shouldUseStrictEncryption(): bool
    {
        return $this->bool('settings.encryption.strict', self::DEFAULT_STRICT_ENCRYPTION);
    }

    /** @return non-empty-string */
    public function scopeIdColumn(): string
    {
        return $this->column('settings.columns.scope_id', self::DEFAULT_SCOPE_ID_COLUMN);
    }

    public function legacyScopeIdColumn(): ?string
    {
        if ($this->config->get('settings.columns.legacy_scope_id') === null) {
            return null;
        }

        $legacy = $this->column('settings.columns.legacy_scope_id');

        if (strcasecmp($legacy, $this->scopeIdColumn()) === 0) {
            throw new InvalidArgumentException('settings.columns.legacy_scope_id must differ from settings.columns.scope_id.');
        }

        return $legacy;
    }

    public function validateStorageOptions(): void
    {
        $this->scopeIdColumn();
        $this->legacyScopeIdColumn();
        $this->shouldUseStrictEncryption();
    }

    private function bool(string $key, bool $default): bool
    {
        $value = $this->config->get($key, $default);

        if (! is_bool($value)) {
            throw new InvalidArgumentException("{$key} must be a boolean.");
        }

        return $value;
    }

    /** @return non-empty-string */
    private function column(string $key, ?string $default = null): string
    {
        $column = $this->config->get($key, $default);
        $maximumRemainingLength = self::MAX_COLUMN_NAME_LENGTH - 1;

        if (! is_string($column)
            || preg_match('/\A[a-zA-Z_][a-zA-Z0-9_]{0,'.$maximumRemainingLength.'}\z/', $column) !== 1) {
            throw new InvalidArgumentException("{$key} must name a database column.");
        }

        if (in_array(strtolower($column), [
            'id', 'scope', 'group', 'key', 'value', 'encryption', 'revision', 'metadata', 'updated_by', 'created_at', 'updated_at',
        ], true)) {
            throw new InvalidArgumentException("{$key} must differ from the other settings columns.");
        }

        return $column;
    }
}
