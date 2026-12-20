<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\Testing\ArraySettingsSchema;

uses(DatabaseMigrations::class);

/**
 * @return array{nul_key_map: string, malformed_sqlite_json: string, empty_object: string, bigint_map: string}
 */
function rcJsonReadFixtures(): array
{
    $decoded = json_decode((string) file_get_contents(dirname(__DIR__).'/Fixtures/rc-json-reads.json'), true, flags: JSON_THROW_ON_ERROR);

    if (! is_array($decoded)
        || ! is_string($decoded['nul_key_map'] ?? null)
        || ! is_string($decoded['malformed_sqlite_json'] ?? null)
        || ! is_string($decoded['empty_object'] ?? null)
        || ! is_string($decoded['bigint_map'] ?? null)) {
        throw new RuntimeException('The rc.1/rc.2 JSON read fixture is incomplete.');
    }

    return [
        'nul_key_map' => $decoded['nul_key_map'],
        'malformed_sqlite_json' => $decoded['malformed_sqlite_json'],
        'empty_object' => $decoded['empty_object'],
        'bigint_map' => $decoded['bigint_map'],
    ];
}

beforeEach(function (): void {
    app()->instance('rc-json-schema', new ArraySettingsSchema([
        Definition::json('modules')->default(['fallback']),
    ]));
    app()->tag('rc-json-schema', SettingsSchemaContract::class);
});

it('reads a map whose key starts with NUL from the rc.1 and rc.2 fixture', function (): void {
    $fixtures = rcJsonReadFixtures();
    DB::table('settings')->insert([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'modules',
        'value' => $fixtures['nul_key_map'],
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);

    expect(Setting::query()->where('key', 'modules')->first()?->value)->toBe(["\0foo" => 1])
        ->and(app(SettingsContract::class)->array('modules'))->toBe(["\0foo" => 1]);
});

it('uses the declared default when SQLite holds malformed JSON from the rc.1 and rc.2 fixture', function (): void {
    $fixtures = rcJsonReadFixtures();
    DB::table('settings')->insert([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'modules',
        'value' => $fixtures['malformed_sqlite_json'],
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);

    expect(Setting::query()->where('key', 'modules')->first()?->value)->toBeNull()
        ->and(app(SettingsContract::class)->array('modules'))->toBe(['fallback']);
})->skip(
    fn (): bool => DB::connection()->getDriverName() !== 'sqlite',
    'Only SQLite stores malformed JSON text in the value column.',
);

it('reads a stored empty object from the rc.1 and rc.2 fixture as an empty array', function (): void {
    $fixtures = rcJsonReadFixtures();
    DB::table('settings')->insert([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'modules',
        'value' => $fixtures['empty_object'],
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);

    expect(Setting::query()->where('key', 'modules')->first()?->value)->toBe([])
        ->and(app(SettingsContract::class)->array('modules'))->toBe([]);
});

it('keeps archive integers exact while a typed JSON read still rounds them as rc.1 and rc.2 did', function (): void {
    $fixtures = rcJsonReadFixtures();
    DB::table('settings')->insert([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'modules',
        'value' => $fixtures['bigint_map'],
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);

    $typed = app(SettingsContract::class)->array('modules');

    expect($typed)->toBeArray()
        ->and($typed['count'] ?? null)->toBeFloat()
        ->and((string) DB::table('settings')->where('key', 'modules')->value('value'))->toContain('9223372036854775809');
});
