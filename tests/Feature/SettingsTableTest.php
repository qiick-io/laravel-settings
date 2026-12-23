<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Standards\Conformance\Support\SchemaInspector;

require_once __DIR__.'/../Conformance/Support/SchemaInspector.php';

uses(DatabaseMigrations::class);

it('creates the settings columns and named natural-key indexes', function (): void {
    $columns = array_column(Schema::getColumns('settings'), null, 'name');
    $indexes = array_column(Schema::getIndexes('settings'), null, 'name');

    expect(array_keys($columns))->toBe([
        'id', 'scope', 'scope_id', 'organisation_id', 'group', 'key', 'value', 'encryption', 'value_version', 'revision', 'metadata', 'updated_by', 'created_at', 'updated_at', 'organisation_key',
    ])
        ->and($indexes['settings_scope_unique']['unique'])->toBeTrue()
        ->and($indexes['settings_scope_unique']['columns'])->toBe(['scope', 'scope_id', 'organisation_key', 'group', 'key'])
        ->and($indexes['settings_organisation_id_index']['columns'])->toBe(['organisation_id'])
        ->and($indexes['settings_updated_by_index']['columns'])->toBe(['updated_by'])
        ->and($indexes)->not->toHaveKey('settings_scope_group_index');

    foreach (['id', 'scope', 'scope_id', 'group', 'key', 'value_version', 'revision', 'created_at', 'updated_at'] as $column) {
        expect($columns[$column]['nullable'])->toBeFalse();
    }

    foreach (['organisation_id', 'value', 'encryption', 'metadata', 'updated_by'] as $column) {
        expect($columns[$column]['nullable'])->toBeTrue();
    }
});

it('supplies the instance scope and initial revision defaults', function (): void {
    $timestamp = '2026-12-01 00:00:00';
    $id = DB::table('settings')->insertGetId([
        'scope' => 'instance', 'group' => 'app', 'key' => 'enabled', 'created_at' => $timestamp, 'updated_at' => $timestamp,
    ]);
    $row = DB::table('settings')->find($id);

    expect($id)->toBeGreaterThan(0)
        ->and($row->scope_id)->toBe('')
        ->and($row->revision)->toEqual(1)
        ->and($row->value)->toBeNull()
        ->and($row->encryption)->toBeNull()
        ->and($row->metadata)->toBeNull();
});

it('rejects a row without the writer-supplied timestamps', function (): void {
    try {
        DB::table('settings')->insert(['scope' => 'instance', 'group' => 'app', 'key' => 'enabled']);
        test()->fail('A row without created_at and updated_at must fail.');
    } catch (QueryException $exception) {
        expect((string) $exception->getCode())->toBeIn(['23000', '23502', 'HY000']);
    }
});

it('rejects a null scope ID', function (): void {
    try {
        DB::table('settings')->insert(['scope' => 'instance', 'scope_id' => null, 'group' => 'app', 'key' => 'enabled', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
        test()->fail('An explicit NULL scope ID must fail.');
    } catch (QueryException $exception) {
        expect((string) $exception->getCode())->toBeIn(['23000', '23502']);
    }
});

it('rejects a duplicate instance setting through the unique constraint', function (): void {
    $setting = ['scope' => 'instance', 'scope_id' => '', 'group' => 'app', 'key' => 'enabled', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'];
    DB::table('settings')->insert($setting);

    expect(fn () => DB::table('settings')->insert($setting))->toThrow(UniqueConstraintViolationException::class);
});

it('distinguishes every case-sensitive part of the natural key', function (): void {
    $setting = ['scope' => 'user', 'scope_id' => 'example', 'group' => 'app', 'key' => 'enabled', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'];

    DB::table('settings')->insert([
        $setting,
        array_replace($setting, ['scope' => 'User']),
        array_replace($setting, ['scope_id' => 'Example']),
        array_replace($setting, ['group' => 'App']),
        array_replace($setting, ['key' => 'Enabled']),
    ]);

    expect(DB::table('settings')->count())->toBe(5);
});

it('treats trailing spaces as part of every natural-key column on every engine', function (): void {
    $setting = ['scope' => 'user', 'scope_id' => 'example', 'group' => 'app', 'key' => 'enabled', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'];

    DB::table('settings')->insert([
        $setting,
        array_replace($setting, ['scope' => 'user ']),
        array_replace($setting, ['scope_id' => 'example ']),
        array_replace($setting, ['group' => 'app ']),
        array_replace($setting, ['key' => 'enabled ']),
    ]);

    expect(DB::table('settings')->count())->toBe(5)
        ->and(DB::table('settings')->where('key', 'enabled')->count())->toBe(4)
        ->and(DB::table('settings')->where('key', 'enabled ')->count())->toBe(1);
})->group('engines');

it('uses dateTime with no database default for every date column on every engine', function (): void {
    $schema = new SchemaInspector;
    $dateColumns = [];
    // MariaDB reports an absent default as the literal string 'NULL'; both mean PHP writes the value.
    $hasNoDatabaseDefault = static function (array $column): bool {
        $default = $column['default'] ?? null;

        return $default === null || (is_string($default) && strcasecmp($default, 'NULL') === 0);
    };

    // A null schema makes Laravel list every MySQL database the user can see.
    foreach (Schema::getTableListing(schema: Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
        foreach (Schema::getColumns($table) as $column) {
            $name = (string) ($column['name'] ?? '');

            if (! str_ends_with($name, '_at')) {
                continue;
            }

            $dateColumns[] = "{$table}.{$name}";

            expect($schema->isDateTimeNotTimestamp($table, $name))->toBeTrue("{$table}.{$name} must be a dateTime, not MySQL TIMESTAMP.")
                ->and($hasNoDatabaseDefault($column))->toBeTrue("{$table}.{$name} must be written from PHP in UTC, not by a database default.");
        }
    }

    expect($dateColumns)->not->toBeEmpty();
})->group('engines');

it('rolls back and recreates the package table through Artisan', function (): void {
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('settings'))->toBeFalse();

    $this->artisan('migrate')->assertSuccessful();
    expect(Schema::hasTable('settings'))->toBeTrue();
});
