<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Testing\ArraySettingsSchema;
use Qiick\Settings\Tests\Support\SettingsWriteRace;

uses(DatabaseMigrations::class);

it('allows only one editor to claim revision zero on separate connections', function (bool $hasSeededBuckets): void {
    if (DB::connection()->getDriverName() === 'sqlite') {
        $this->markTestSkipped('The two-process race runs on each server database.');
    }

    app()->instance('race-settings-schema', new ArraySettingsSchema([
        Definition::string('left'),
        Definition::string('right'),
    ]));
    app()->tag('race-settings-schema', SettingsSchemaContract::class);

    if (! $hasSeededBuckets) {
        DB::table('settings_write_locks')->delete();
    }

    expect((new SettingsWriteRace)->outcomes())->toBe(['saved', 'stale'])
        ->and(app(SettingsContract::class)->revision('app'))->toBe(1)
        ->and(DB::table('settings')->count())->toBe(1)
        ->and(DB::table('settings_write_locks')->where('id', 36)->count())->toBe(1);
})->with(['seeded lock table' => [true], 'empty lock table' => [false]]);
