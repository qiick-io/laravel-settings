<?php

declare(strict_types=1);

use Illuminate\Database\MySqlConnection;
use Qiick\Settings\Support\StorageIdentifier;

// Current live contract, including the configurable key of an adopted table.
$driver = $connection->getDriverName();
$dateTimeType = $driver === 'pgsql' ? 'timestamp' : 'datetime';
$caseExactCollation = $connection instanceof MySqlConnection
    ? ($connection->isMaria() ? 'utf8mb4_nopad_bin' : 'utf8mb4_0900_bin')
    : null;
$settingsKey = ['scope', $scopeIdColumn, 'organisation_key', 'group', 'key'];
$groupKey = ['scope', 'scope_id', 'organisation_key', 'group'];
$caseExactColumns = $caseExactCollation === null
    ? []
    : array_fill_keys($settingsKey, ['collation' => $caseExactCollation]);

return [
    'settings' => [
        'missing' => 'The settings table is missing.',
        'nullability' => [
            ...array_fill_keys(['id', 'scope', $scopeIdColumn, 'group', 'key', 'value_version', 'revision', 'created_at', 'updated_at'], false),
            ...array_fill_keys(['organisation_id', 'value', 'encryption', 'metadata', 'updated_by'], true),
            // SQLite and MySQL do not emit NOT NULL by default on generated columns.
            'organisation_key' => $driver !== 'pgsql',
        ],
        'attributes' => array_replace_recursive($caseExactColumns, [
            $scopeIdColumn => ['type_name' => 'varchar'],
            'encryption' => ['type_name' => 'varchar'],
            'organisation_key' => ['generation' => 'stored'],
            'created_at' => ['type_name' => $dateTimeType, 'default' => null],
            'updated_at' => ['type_name' => $dateTimeType, 'default' => null],
        ]),
        'minimumWidths' => [
            $scopeIdColumn => StorageIdentifier::MAX_SCOPE_ID_LENGTH,
            'encryption' => StorageIdentifier::MAX_ENCRYPTION_DRIVER_LENGTH,
        ],
        'indexes' => [
            'primary' => [['id']],
            'unique' => [$settingsKey],
            'index' => [['organisation_id'], ['updated_by']],
        ],
    ],
    'settings_group_revisions' => [
        'missing' => 'The settings group revisions table is missing. Run php artisan migrate.',
        'nullability' => array_fill_keys(['scope', 'scope_id', 'organisation_key', 'group', 'revision', 'generation'], false),
        'attributes' => $caseExactCollation === null
            ? []
            : array_fill_keys($groupKey, ['collation' => $caseExactCollation]),
        'minimumWidths' => [
            'scope_id' => StorageIdentifier::MAX_SCOPE_ID_LENGTH,
            'group' => StorageIdentifier::MAX_GROUP_LENGTH,
        ],
        'indexes' => [
            'primary' => [$groupKey],
            'index' => [['organisation_key']],
        ],
    ],
    'settings_write_locks' => [
        'missing' => 'The settings write locks table is missing.',
        'nullability' => ['id' => false],
        'attributes' => [],
        'minimumWidths' => [],
        'indexes' => ['primary' => [['id']]],
    ],
    'settings_revision_generations' => [
        'missing' => 'The settings revision generations table is missing. Run php artisan migrate.',
        'nullability' => ['id' => false],
        'attributes' => [],
        'minimumWidths' => [],
        'indexes' => ['primary' => [['id']]],
    ],
];
