<?php

declare(strict_types=1);

use Qiick\Settings\Database\SettingsWriteLock;
use Qiick\Settings\Support\StorageIdentifier;

/*
 * The migrations keep literal widths because they freeze at 1.0, while the
 * code validates against named constants. These tests tie the two together,
 * so changing a constant fails here instead of drifting from the stored schema.
 */

function settingsMigrationSource(string $file): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/database/migrations/'.$file);
}

it('validates identifiers against the column widths the migration creates', function (string $column, int $maximumLength): void {
    expect(settingsMigrationSource('2026_11_25_000000_create_settings_table.php'))
        ->toContain("\$table->string('{$column}', {$maximumLength})");
})->with([
    'scope' => ['scope', StorageIdentifier::MAX_SCOPE_NAME_LENGTH],
    'scope ID' => ['scope_id', StorageIdentifier::MAX_SCOPE_ID_LENGTH],
    'group' => ['group', StorageIdentifier::MAX_GROUP_LENGTH],
    'key' => ['key', StorageIdentifier::MAX_KEY_LENGTH],
    'encryption driver' => ['encryption', StorageIdentifier::MAX_ENCRYPTION_DRIVER_LENGTH],
    'actor public ID' => ['updated_by', StorageIdentifier::MAX_PUBLIC_ID_LENGTH],
]);

it('gives the group revisions table the identity widths of the settings table', function (string $column, int $maximumLength): void {
    expect(settingsMigrationSource('2026_12_24_000000_create_settings_group_revisions_table.php'))
        ->toContain("\$table->string('{$column}', {$maximumLength})");
})->with([
    'scope' => ['scope', StorageIdentifier::MAX_SCOPE_NAME_LENGTH],
    'scope ID' => ['scope_id', StorageIdentifier::MAX_SCOPE_ID_LENGTH],
    'organisation key' => ['organisation_key', StorageIdentifier::MAX_PUBLIC_ID_LENGTH],
    'group' => ['group', StorageIdentifier::MAX_GROUP_LENGTH],
]);

it('pins every storage limit to its migration literal', function (): void {
    expect([
        StorageIdentifier::MAX_SCOPE_NAME_LENGTH,
        StorageIdentifier::MAX_SCOPE_ID_LENGTH,
        StorageIdentifier::MAX_GROUP_LENGTH,
        StorageIdentifier::MAX_KEY_LENGTH,
        StorageIdentifier::MAX_ENCRYPTION_DRIVER_LENGTH,
        StorageIdentifier::MAX_PUBLIC_ID_LENGTH,
        SettingsWriteLock::BUCKET_COUNT,
        SettingsWriteLock::MAX_BUCKET_ID,
    ])->toBe([32, 64, 64, 191, 255, 36, 64, 63]);
});

it('seeds one write lock row for every bucket the code can choose', function (): void {
    expect(settingsMigrationSource('2026_11_25_000001_create_settings_write_locks_table.php'))
        ->toContain('range(0, '.SettingsWriteLock::MAX_BUCKET_ID.')');
});
