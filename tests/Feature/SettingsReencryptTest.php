<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Support\SecretEnvelope;
use Qiick\Settings\Testing\ArraySettingsSchema;
use Qiick\Settings\UndecryptableSettingException;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC', 'settings.encryption.accept_legacy' => true]);
    app()->instance('rotation-settings-schema', new ArraySettingsSchema([
        Definition::string('token')->secret(),
        Definition::string('current')->secret(),
    ]));
    app()->tag('rotation-settings-schema', SettingsSchemaContract::class);
});

it('rotates previous keys only and leaves the database untouched in dry run', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['token' => 'synthetic previous-key value']);
    $retiredCiphertext = app(StringEncrypter::class)->encryptString('synthetic undeclared value');
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'retired', 'encryption' => 'laravel-v1',
        'value' => json_encode($retiredCiphertext, JSON_THROW_ON_ERROR),
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
    $previousKey = config('app.key');
    $currentKey = random_bytes(32);
    config(['app.key' => 'base64:'.base64_encode($currentKey), 'app.previous_keys' => [$previousKey]]);
    app()->forgetInstance('encrypter');
    $settings->set(['current' => 'synthetic current-key value']);
    $old = DB::table('settings')->where('key', 'token')->first(['value', 'encryption']);
    $currentCiphertext = DB::table('settings')->where('key', 'current')->value('value');
    $revision = $settings->revision('app');
    expect($settings->secret('token')->reveal())->toBe('synthetic previous-key value');

    $this->artisan('settings:reencrypt', ['--dry-run' => true])
        ->expectsOutput('2 settings rows need re-encryption.')
        ->assertSuccessful();

    expect(DB::table('settings')->where('key', 'token')->value('value'))->toBe($old->value)
        ->and($settings->revision('app'))->toBe($revision);

    $previousTimezone = date_default_timezone_get();
    config(['app.timezone' => 'Asia/Tokyo']);
    date_default_timezone_set('Asia/Tokyo');
    Date::setTestNow('2026-11-25 20:00:00 Asia/Tokyo');
    $database = DB::connection()->getPdo();
    $database->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

    try {
        $this->artisan('settings:reencrypt')
            ->expectsOutput('Re-encrypted 2 settings rows.')
            ->assertSuccessful();
    } finally {
        Date::setTestNow();
        date_default_timezone_set($previousTimezone);
        $database->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }

    $rotatedRetired = DB::table('settings')->where('key', 'retired')->first(['value', 'encryption']);
    $tokenIdentity = SecretEnvelope::associatedData(ScopeRef::instance(), 'app', 'token');
    $retiredIdentity = SecretEnvelope::associatedData(ScopeRef::instance(), 'app', 'retired');
    expect(fn () => SecretEnvelope::decrypt($old->encryption, json_decode($old->value, true), $tokenIdentity, mustUseCurrentKey: true))
        ->toThrow(UndecryptableSettingException::class)
        ->and(SecretEnvelope::decrypt($rotatedRetired->encryption, json_decode($rotatedRetired->value, true), $retiredIdentity, mustUseCurrentKey: true))
        ->toBe('synthetic undeclared value')
        ->and(DB::table('settings')->where('key', 'current')->value('value'))->toBe($currentCiphertext)
        ->and(DB::table('settings')->where('key', 'token')->value('updated_at'))->toBe('2026-11-25 11:00:00');

    config(['app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    expect($settings->secret('token')->reveal())->toBe('synthetic previous-key value')
        ->and($settings->revision('app'))->toBe($revision + 2)
        ->and(DB::table('settings')->whereIn('key', ['token', 'retired'])->orderBy('id')->pluck('revision')->all())->toEqual([$revision + 1, $revision + 2])
        ->and(DB::table('settings_group_revisions')->where('scope', 'instance')->where('group', 'app')->value('revision'))->toEqual($revision + 2);

    $this->artisan('settings:reencrypt')
        ->expectsOutput('Re-encrypted 0 settings rows.')
        ->assertSuccessful();
});

it('reads current ciphertext when a host Json decoder rewrites model attributes', function (): void {
    app(SettingsContract::class)->set(['token' => 'synthetic secret']);

    Json::decodeUsing(fn (mixed $json, ?bool $associative): array => ['decoded_by' => 'host']);

    try {
        $this->artisan('settings:reencrypt', ['--dry-run' => true])
            ->expectsOutput('0 settings rows need re-encryption.')
            ->assertSuccessful();
    } finally {
        Json::decodeUsing(null);
    }
});

it('reports invalid stored ciphertext without printing or changing it', function (string $value): void {
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token',
        'value' => $value, 'encryption' => 'laravel-v1',
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    $this->artisan('settings:reencrypt')
        ->expectsOutput('1 encrypted settings rows could not be read.')
        ->doesntExpectOutputToContain('synthetic')
        ->assertExitCode(1);

    expect(DB::table('settings')->where('key', 'token')->value('revision'))->toEqual(1);
})->with(['"synthetic invalid ciphertext"', 'false']);

it('continues after encountering an invalid stored scope', function (): void {
    $ciphertext = json_encode(app(StringEncrypter::class)->encryptString('synthetic secret'), JSON_THROW_ON_ERROR);
    DB::table('settings')->insert([
        ['scope' => 'unregistered', 'scope_id' => 'other', 'group' => 'app', 'key' => 'invalid', 'value' => $ciphertext, 'encryption' => 'laravel-v1', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'instance', 'scope_id' => '', 'group' => 'app', 'key' => 'token', 'value' => $ciphertext, 'encryption' => 'laravel-v1', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
    ]);
    $previousKey = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$previousKey]]);
    app()->forgetInstance('encrypter');

    $this->artisan('settings:reencrypt')
        ->expectsOutput('Re-encrypted 1 settings rows.')
        ->expectsOutput('1 encrypted settings rows could not be read.')
        ->assertExitCode(1);
});

it('fails without modifying ciphertext when the group write lock is unavailable', function (): void {
    $ciphertext = json_encode(app(StringEncrypter::class)->encryptString('synthetic secret'), JSON_THROW_ON_ERROR);
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token', 'value' => $ciphertext, 'encryption' => 'laravel-v1',
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
    Schema::rename('settings_write_locks', 'unavailable_write_locks');

    try {
        $this->artisan('settings:reencrypt')
            ->expectsOutput('Could not finish settings re-encryption.')
            ->assertExitCode(1);
    } finally {
        Schema::rename('unavailable_write_locks', 'settings_write_locks');
    }

    expect(DB::table('settings')->where('key', 'token')->value('value'))->toBe($ciphertext);
});

it('refreshes the memo after rotating a previously read secret', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['token' => 'synthetic rotation secret']);
    $previousKey = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$previousKey]]);
    app()->forgetInstance('encrypter');
    expect($settings->secret('token')->reveal())->toBe('synthetic rotation secret');

    $this->artisan('settings:reencrypt')->assertSuccessful();
    config(['app.previous_keys' => []]);
    app()->forgetInstance('encrypter');

    expect($settings->secret('token')->reveal())->toBe('synthetic rotation secret');
});
