<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Database\Eloquent\JsonEncodingException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Models\Setting;

uses(DatabaseMigrations::class);

it('round-trips JSON values with their original type', function (mixed $value): void {
    $setting = new Setting;
    $setting->forceFill([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'example',
        'value' => $value,
        'metadata' => ['source' => 'test'],
    ])->save();
    $stored = $setting->fresh();

    expect($stored->value)->toBe($value)
        ->and($stored->metadata)->toBe(['source' => 'test'])
        ->and($stored->revision)->toBe(1)
        ->and($stored->scope_id)->toBe('');
})->with([
    'boolean' => [false],
    'integer' => [18],
    'float' => [2.25],
    'whole float' => [2.0],
    'ciphertext string' => ['synthetic-ciphertext'],
    'list' => [[false, 'item']],
    'object' => [['item' => 8]],
    'null' => [null],
]);

it('stores a whole float with a fractional part so it round-trips as a float', function (): void {
    $setting = new Setting;
    $setting->forceFill([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'example',
        'value' => 2.0,
    ])->save();

    expect($setting->getAttributes()['value'])->toBe('2.0')
        ->and($setting->fresh()?->value)->toBe(2.0);
});

it('reads an empty stored JSON value as null', function (): void {
    $setting = new Setting;
    $setting->setRawAttributes(['value' => ''], sync: true);

    expect($setting->value)->toBeNull();
});

it('decodes stored JSON with the package decoder even when a host decoder rewrites casts', function (): void {
    $setting = new Setting;
    $setting->setRawAttributes(['value' => '{"modules":true}'], sync: true);

    Json::decodeUsing(fn (mixed $json, ?bool $associative): array => ['decoded_by' => 'host']);

    try {
        expect($setting->decodedValue())->toBe(['modules' => true])
            ->and($setting->value)->toBe(['decoded_by' => 'host']);
    } finally {
        Json::decodeUsing(null);
    }
});

it('reads a missing or empty stored JSON document as null from the package decoder', function (mixed $rawValue): void {
    $setting = new Setting;
    $setting->setRawAttributes(['value' => $rawValue], sync: true);

    expect($setting->decodedValue())->toBeNull();
})->with([
    'missing' => [null],
    'empty' => [''],
]);

it('returns a non-string raw JSON value unchanged from the package decoder', function (): void {
    $alreadyDecoded = ['modules' => true];
    $setting = new Setting;
    $setting->setRawAttributes(['value' => $alreadyDecoded], sync: true);

    expect($setting->decodedValue())->toBe($alreadyDecoded);
});

it('stores angle brackets without hex-escaping them', function (): void {
    $setting = new Setting;
    $setting->forceFill([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'example',
        'value' => '<tag>',
    ])->save();

    expect($setting->getAttributes()['value'])->toBe('"<tag>"');
});

it('preserves the stored value when a later write cannot be encoded as JSON', function (): void {
    $setting = new Setting;
    $setting->forceFill([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'example',
        'value' => ['kept' => true],
    ])->save();

    expect(fn () => $setting->forceFill(['value' => INF])->save())
        ->toThrow(JsonEncodingException::class);

    // MySQL and MariaDB rewrite JSON object spacing, so the stored text is compared decoded.
    expect(Setting::query()->where('key', 'example')->first()?->value)->toBe(['kept' => true])
        ->and(json_decode(DB::table('settings')->where('key', 'example')->value('value'), true))->toBe(['kept' => true]);
});

it('decodes stored JSON through a host Json::decodeUsing() callback', function (): void {
    DB::table('settings')->insert([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'example',
        'value' => '{"modules":true}',
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);

    Json::decodeUsing(fn (mixed $json, ?bool $associative): array => ['decoded_by' => 'host']);

    try {
        expect(Setting::query()->where('key', 'example')->first()?->value)->toBe(['decoded_by' => 'host']);
    } finally {
        Json::decodeUsing(null);
    }
});

it('reads a stored empty JSON object as an empty array', function (): void {
    DB::table('settings')->insert([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'example',
        'value' => '{}',
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);

    expect(Setting::query()->where('key', 'example')->first()?->value)->toBe([]);

    DB::table('settings')->where('key', 'example')->update(['value' => '[]']);

    expect(Setting::query()->where('key', 'example')->first()?->value)->toBe([]);
});

it('keeps raw values, the author and the internal ID out of model serialization', function (): void {
    $setting = new Setting;
    $setting->setRawAttributes([
        'id' => 42,
        'key' => 'example',
        'value' => '"sensitive"',
        'metadata' => '{"source":"private"}',
        'revision' => '7',
        'updated_by' => '042',
    ]);

    expect($setting->toArray())->toBe(['key' => 'example', 'revision' => 7]);

    $setting->makeVisible(['id', 'value', 'metadata', 'updated_by'])->makeHidden('revision');

    expect($setting->toArray())->toBe(['key' => 'example']);
});

it('writes and reads timestamps in UTC when the application uses another timezone', function (): void {
    $timezone = date_default_timezone_get();
    date_default_timezone_set('Asia/Tokyo');
    Date::setTestNow(CarbonImmutable::parse('2026-11-25 12:45:00', 'UTC'));

    try {
        $setting = new Setting;
        $setting->forceFill(['scope' => 'instance', 'group' => 'app', 'key' => 'example'])->save();
        $row = DB::table('settings')->find($setting->getKey());

        expect($row->created_at)->toBe('2026-11-25 12:45:00')
            ->and($row->updated_at)->toBe('2026-11-25 12:45:00')
            ->and($setting->fresh()->created_at->format(DATE_ATOM))->toBe('2026-11-25T12:45:00+00:00');
    } finally {
        Date::setTestNow();
        date_default_timezone_set($timezone);
    }
});

it('accepts Unix timestamps supplied as numeric strings', function (): void {
    $setting = new Setting;
    $setting->created_at = '1';

    expect($setting->getAttributes()['created_at'])->toBe('1970-01-01 00:00:01');
});
