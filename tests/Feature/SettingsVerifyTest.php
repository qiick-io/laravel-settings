<?php

declare(strict_types=1);

use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Database\SettingsVerification;
use Qiick\Settings\Definition;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\Testing\ArraySettingsSchema;

uses(DatabaseMigrations::class);

enum VerifiedSettingsPolicy: string
{
    case Required = 'required';
}

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC', 'settings.encryption.accept_legacy' => true]);
    app()->instance('verification-settings-schema', new ArraySettingsSchema([
        Definition::string('name'),
        Definition::string('token')->secret(),
        Definition::string('secondary')->secret(),
        Definition::enum('policy', VerifiedSettingsPolicy::class),
    ]));
    app()->tag('verification-settings-schema', SettingsSchemaContract::class);
});

it('verifies secrets encrypted with a previous application key', function (): void {
    $previousKey = config('app.key');
    app(SettingsContract::class)->set(['token' => 'synthetic previous-key secret']);
    config([
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'app.previous_keys' => [$previousKey],
    ]);
    app()->forgetInstance('encrypter');

    $this->artisan('settings:verify')
        ->expectsOutput('Verified 1 settings rows.')
        ->doesntExpectOutputToContain('failed verification')
        ->assertSuccessful();
});

it('fails verification when an instance-only key is stored on a user scope', function (): void {
    DB::table('settings')->insert([
        'scope' => 'user',
        'scope_id' => 'e8c6c069-4527-41da-9483-c65bbdad5d6b',
        'group' => 'app',
        'key' => 'name',
        'value' => '"plain"',
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);

    $this->artisan('settings:verify')
        ->expectsOutput('1 settings rows failed verification.')
        ->assertExitCode(1);
});

it('verifies declared rows, encrypted values and cleared secrets', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'plain setting', 'token' => 'synthetic secret', 'secondary' => null, 'policy' => VerifiedSettingsPolicy::Required]);

    $this->artisan('settings:verify')
        ->expectsOutput('Verified 4 settings rows.')
        ->doesntExpectOutputToContain('failed verification')
        ->doesntExpectOutputToContain('without row binding')
        ->assertSuccessful();
});

it('verifies stored rows when a host Json decoder rewrites model attributes', function (): void {
    app(SettingsContract::class)->set(['name' => 'plain setting', 'token' => 'synthetic secret']);

    Json::decodeUsing(fn (mixed $json, ?bool $associative): array => ['decoded_by' => 'host']);

    try {
        $this->artisan('settings:verify')
            ->expectsOutput('Verified 2 settings rows.')
            ->assertSuccessful();
    } finally {
        Json::decodeUsing(null);
    }
});

it('flags even one readable unbound v2 secret and points to re-encryption', function (): void {
    $encrypter = app(Encrypter::class);
    $keyId = substr(hash_hmac('sha256', 'qiick-settings-key-id', $encrypter->getKey()), 0, 16);
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token',
        'value' => json_encode($encrypter->encryptString('synthetic v2 secret'), JSON_THROW_ON_ERROR),
        'encryption' => 'v2:aes-256-cbc:'.$keyId,
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    $this->artisan('settings:verify')
        ->expectsOutputToContain('1 settings secrets use legacy encryption without row binding.')
        ->expectsOutputToContain('php artisan settings:reencrypt --dry-run')
        ->doesntExpectOutputToContain('failed verification')
        ->doesntExpectOutputToContain('synthetic')
        ->assertFailed();
});

it('fails verification for rows that cannot round-trip through the declared settings API', function (string $policy): void {
    DB::table('settings')->insert([
        ['scope' => 'instance', 'group' => 'app', 'key' => 'policy', 'value' => $policy, 'encryption' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'instance', 'group' => 'app', 'key' => 'name', 'value' => json_encode(app(StringEncrypter::class)->encryptString('synthetic secret'), JSON_THROW_ON_ERROR), 'encryption' => 'laravel-v1', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
    ]);

    $this->artisan('settings:verify')
        ->expectsOutput('2 settings rows failed verification.')
        ->assertExitCode(1);
})->with(['"invalid backing value"', '9', 'false']);

it('fails verification without printing stored values or undeclared identifiers', function (): void {
    DB::table('settings')->insert([
        ['scope' => 'instance', 'group' => 'app', 'key' => 'token', 'value' => '"synthetic plaintext"', 'encryption' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'instance', 'group' => 'app', 'key' => 'secondary', 'value' => '"synthetic invalid ciphertext"', 'encryption' => 'laravel-v1', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'instance', 'group' => 'app', 'key' => 'synthetic undeclared identifier', 'value' => null, 'encryption' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
    ]);

    $this->artisan('settings:verify')
        ->expectsOutput('3 settings rows failed verification.')
        ->doesntExpectOutputToContain('synthetic')
        ->assertExitCode(1);
});

it('fails verification if the row uses a different group or an unauthorized scope', function (): void {
    DB::table('settings')->insert([
        ['scope' => 'instance', 'scope_id' => '', 'group' => 'other', 'key' => 'name', 'value' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'user', 'scope_id' => '42', 'group' => 'app', 'key' => 'name', 'value' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'instance', 'scope_id' => '42', 'group' => 'app', 'key' => 'name', 'value' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
    ]);

    $this->artisan('settings:verify')
        ->expectsOutput('3 settings rows failed verification.')
        ->assertExitCode(1);
});

it('reports a database inspection failure without connection details', function (): void {
    DB::statement('DROP TABLE settings');

    $this->artisan('settings:verify')
        ->expectsOutput('Could not verify the settings store.')
        ->doesntExpectOutputToContain('SQLSTATE')
        ->assertExitCode(1);
});

it('rejects a single encrypted row with an unsupported algorithm', function (): void {
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token',
        'value' => json_encode(app(StringEncrypter::class)->encryptString('synthetic secret'), JSON_THROW_ON_ERROR),
        'encryption' => 'future-v2',
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    $this->artisan('settings:verify')
        ->expectsOutput('1 settings rows failed verification.')
        ->assertExitCode(1);
});

it('decodes JSON integers beyond PHP_INT_MAX without rounding them to floats', function (): void {
    $row = new Setting;
    $row->setRawAttributes([
        'value' => '{"count":9223372036854775809}',
        'metadata' => '9223372036854775809',
    ], sync: true);
    $verification = app(SettingsVerification::class);

    expect($verification->json($row, 'value')->count)->toBe('9223372036854775809')
        ->and($verification->json($row, 'metadata'))->toBe('9223372036854775809');
});
