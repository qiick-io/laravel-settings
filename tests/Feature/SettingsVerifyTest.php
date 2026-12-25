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
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Testing\ArraySettingsSchema;

uses(DatabaseMigrations::class);

enum VerifiedSettingsPolicy: string
{
    case Required = 'required';
}

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC', 'settings.encryption.accept_legacy' => true]);
    app()->instance('verification-settings-schema', new ArraySettingsSchema([
        Definition::string('name')->scopes('instance', 'organisation'),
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

it('fails verification without printing stored values', function (): void {
    DB::table('settings')->insert([
        ['scope' => 'instance', 'group' => 'app', 'key' => 'token', 'value' => '"synthetic plaintext"', 'encryption' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'instance', 'group' => 'app', 'key' => 'secondary', 'value' => '"synthetic invalid ciphertext"', 'encryption' => 'laravel-v1', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'instance', 'group' => 'app', 'key' => 'undeclared identifier', 'value' => '"synthetic orphan"', 'encryption' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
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

it('lists every failing row with its identity and reason but no value', function (array $row, string $reason): void {
    $row += ['scope' => 'instance', 'scope_id' => '', 'group' => 'app', 'value' => '"synthetic value"', 'encryption' => null, 'value_version' => 1];
    $id = DB::table('settings')->insertGetId([...$row, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
    app(SettingsContract::class)->set(['name' => 'synthetic valid row'], ScopeRef::organisation('0197a3c2-0000-7000-8000-000000000001'));

    $this->artisan('settings:verify')
        ->expectsOutput(json_encode([
            'id' => $id, 'group' => $row['group'], 'key' => $row['key'], 'scope' => $row['scope'],
            'scope_id' => $row['scope_id'], 'organisation_id' => null, 'reason' => $reason,
        ], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_UNESCAPED_SLASHES))
        ->expectsOutput('1 settings rows failed verification.')
        ->doesntExpectOutputToContain('synthetic')
        ->assertExitCode(1);
})->with([
    'undeclared key with a console tag' => [['key' => "orphan/<error>\e[31m"], 'The key is not declared.'],
    'other group' => [['key' => 'name', 'group' => 'other'], 'The key is declared in another group.'],
    'invalid scope' => [['key' => 'name', 'scope_id' => '42'], 'An instance-like settings scope requires an empty identifier.'],
    'undeclared scope' => [['key' => 'name', 'scope' => 'user', 'scope_id' => 'e8c6c069-4527-41da-9483-c65bbdad5d6b'], 'The key is not declared for this scope.'],
    'plaintext secret' => [['key' => 'token'], 'The secret is stored without encryption.'],
    'newer value version' => [['key' => 'name', 'value_version' => 2], 'Stored setting name has an unknown value version.'],
    'wrong type' => [['key' => 'name', 'value' => '9'], 'The stored value does not match the declared type.'],
    'encrypted plain setting' => [['key' => 'name', 'encryption' => 'v3:aes-256-cbc:0000000000000000'], 'The value is encrypted but the key is not declared as a secret.'],
    'unknown format' => [['key' => 'token', 'encryption' => 'synthetic-format'], 'The encryption format is unknown.'],
    'no ciphertext' => [['key' => 'token', 'value' => null, 'encryption' => 'v3:aes-256-cbc:0000000000000000'], 'The secret has no ciphertext.'],
    'missing key' => [['key' => 'token', 'encryption' => 'v3:aes-256-cbc:0000000000000000'], 'No configured APP_KEY or APP_PREVIOUS_KEYS entry matches the settings secret.'],
    'damaged ciphertext' => [['key' => 'token', 'encryption' => 'laravel-v1'], 'The settings secret could not be decrypted.'],
]);

it('lists legacy secrets with the reason they fail', function (bool $isAccepted, string $reason): void {
    config(['settings.encryption.accept_legacy' => $isAccepted]);
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token',
        'value' => json_encode(app(StringEncrypter::class)->encryptString('synthetic secret'), JSON_THROW_ON_ERROR),
        'encryption' => 'laravel-v1',
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    $this->artisan('settings:verify')->expectsOutputToContain('"key":"token","scope":"instance","scope_id":"","organisation_id":null,"reason":"'.$reason.'"')->assertFailed();
})->with([
    'accepted' => [true, 'The secret uses legacy encryption without row binding.'],
    'refused' => [false, 'The secret uses a refused legacy encryption format.'],
]);

it('reports an unusable application key as the reason a secret fails', function (): void {
    app(SettingsContract::class)->set(['token' => 'synthetic secret']);
    config(['app.key' => '']);
    app()->forgetInstance('encrypter');

    $this->artisan('settings:verify')
        ->expectsOutputToContain('"reason":"The application encryption key or cipher is not usable."')
        ->assertFailed();
});

it('names invalid JSON as the reason without quoting it', function (): void {
    // Server engines refuse invalid JSON in a JSON column, so the row is built in memory.
    $row = (new Setting)->setRawAttributes([
        'scope' => 'instance', 'scope_id' => '', 'organisation_id' => null, 'group' => 'app', 'key' => 'name',
        'value' => 'synthetic {', 'encryption' => null, 'value_version' => 1,
    ], sync: true);

    expect(app(SettingsVerification::class)->failureReason($row, app(DefinitionRegistry::class)->definitions()))
        ->toBe('The stored value is not valid JSON.');
});
