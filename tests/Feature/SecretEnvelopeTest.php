<?php

declare(strict_types=1);

use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Support\SecretEnvelope;
use Qiick\Settings\Testing\ArraySettingsSchema;
use Qiick\Settings\UndecryptableSettingException;

/*
 * A secret's `encryption` marker names its format version, cipher and key, so
 * an APP_KEY rotation or a cipher change reads old rows without a migration,
 * legacy `laravel-v1` rows keep reading, and an unknown format fails closed.
 */

uses(DatabaseMigrations::class);

/** @param list<string> $previousKeys */
function useSettingsEncryptionKeys(string $key, array $previousKeys = [], string $cipher = 'AES-256-CBC'): void
{
    config([
        'app.key' => 'base64:'.base64_encode($key),
        'app.previous_keys' => array_map(fn (string $previousKey): string => 'base64:'.base64_encode($previousKey), $previousKeys),
        'app.cipher' => $cipher,
    ]);
    app()->forgetInstance('encrypter');
}

function insertLegacySecret(string $key, string $plaintext, Encrypter $encrypter): void
{
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => $key, 'encryption' => 'laravel-v1',
        'value' => json_encode($encrypter->encryptString($plaintext), JSON_THROW_ON_ERROR),
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
}

beforeEach(function (): void {
    $this->oldKey = random_bytes(32);
    $this->newKey = random_bytes(32);
    useSettingsEncryptionKeys($this->oldKey);
    app()->instance('envelope-settings-schema', new ArraySettingsSchema([
        Definition::string('token')->secret(),
        Definition::string('legacy')->secret(),
    ]));
    app()->tag('envelope-settings-schema', SettingsSchemaContract::class);
});

it('writes the v2 marker and reads legacy laravel-v1 rows side by side', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['token' => 'synthetic current value']);
    insertLegacySecret('legacy', 'synthetic legacy value', new Encrypter($this->oldKey, 'AES-256-CBC'));

    expect(DB::table('settings')->where('key', 'token')->value('encryption'))->toBe(SecretEnvelope::currentMarker())
        ->and(SecretEnvelope::currentMarker())->toMatch('/^v2:aes-256-cbc:[0-9a-f]{16}$/')
        ->and($settings->secret('token')?->reveal())->toBe('synthetic current value')
        ->and($settings->secret('legacy')?->reveal())->toBe('synthetic legacy value')
        ->and($settings->forEdit('app'))->toMatchArray(['has_token' => true, 'has_legacy' => true]);
});

it('rejects AES-128 for new writes and deploys while preserving reads with the existing key', function (string $cipher): void {
    $previousKey = random_bytes(16);
    useSettingsEncryptionKeys($previousKey, cipher: $cipher);
    $keyFingerprint = substr(hash_hmac('sha256', 'qiick-settings-key-id', $previousKey), 0, 16);
    $previousEncrypter = new Encrypter($previousKey, $cipher);
    insertLegacySecret('legacy', 'synthetic legacy value', $previousEncrypter);
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token',
        'encryption' => 'v2:'.strtolower($cipher).':'.$keyFingerprint,
        'value' => json_encode($previousEncrypter->encryptString('synthetic beta value'), JSON_THROW_ON_ERROR),
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    $settings = app(SettingsContract::class);
    $diagnostic = 'app.cipher must be AES-256-CBC or AES-256-GCM for settings encryption.';
    $this->artisan('settings:check')->expectsOutput($diagnostic)->assertFailed();
    expect(fn () => $settings->set(['token' => 'rejected write']))->toThrow(InvalidArgumentException::class, $diagnostic)
        ->and($settings->secret('token')?->reveal())->toBe('synthetic beta value')
        ->and($settings->secret('legacy')?->reveal())->toBe('synthetic legacy value');
    $this->artisan('settings:verify')->assertSuccessful();

    useSettingsEncryptionKeys($this->newKey, cipher: 'AES-256-GCM');
    $this->artisan('settings:check')->assertSuccessful();
    $settings->set(['token' => 'synthetic replacement value']);
    expect(DB::table('settings')->where('key', 'token')->value('encryption'))->toStartWith('v2:aes-256-gcm:');
})->with(['AES-128-CBC', 'aes-128-gcm']);

it('reports a malformed cipher setting during the deploy check', function (): void {
    config(['app.cipher' => null]);

    $this->artisan('settings:check')->expectsOutputToContain('app.cipher must be AES-256')->assertFailed();
});

it('reads a previous APP_KEY by key id, and fails closed once the key is gone', function (): void {
    app(SettingsContract::class)->set(['token' => 'synthetic rotated value']);

    useSettingsEncryptionKeys($this->newKey, [$this->oldKey]);
    expect(app(SettingsContract::class)->secret('token')?->reveal())->toBe('synthetic rotated value');

    useSettingsEncryptionKeys($this->newKey);
    expect(fn () => app(SettingsContract::class)->secret('token')?->reveal())
        ->toThrow(UndecryptableSettingException::class);
});

it('reads rows of the previous cipher after app.cipher changes', function (): void {
    app(SettingsContract::class)->set(['token' => 'synthetic cbc value']);

    useSettingsEncryptionKeys($this->oldKey, cipher: 'AES-256-GCM');

    expect(app(SettingsContract::class)->secret('token')?->reveal())->toBe('synthetic cbc value')
        ->and(SecretEnvelope::currentMarker())->toStartWith('v2:aes-256-gcm:');
});

it('fails closed on an unknown marker or a malformed key id', function (string $encryption): void {
    $ciphertext = SecretEnvelope::encrypt('synthetic secret')['ciphertext'];

    expect(SecretEnvelope::isKnownMarker($encryption))->toBeFalse()
        ->and(fn () => SecretEnvelope::decrypt($encryption, $ciphertext))->toThrow(UndecryptableSettingException::class);
})->with([
    'unknown version' => fn () => 'v3'.substr(SecretEnvelope::currentMarker(), 2),
    'unknown legacy name' => 'laravel-v2',
    'malformed key id' => 'v2:aes-256-cbc:not-a-key-id',
]);

it('refuses a known marker whose key or cipher no configured key matches', function (string $encryption): void {
    $ciphertext = SecretEnvelope::encrypt('synthetic secret')['ciphertext'];

    expect(SecretEnvelope::isKnownMarker($encryption))->toBeTrue()
        ->and(fn () => SecretEnvelope::decrypt($encryption, $ciphertext))->toThrow(UndecryptableSettingException::class);
})->with([
    'key id of no configured key' => 'v2:aes-256-cbc:0000000000000000',
    'unknown cipher' => fn () => str_replace(':aes-256-cbc:', ':rot13:', SecretEnvelope::currentMarker()),
    'cipher that needs another key length' => fn () => str_replace(':aes-256-cbc:', ':aes-128-cbc:', SecretEnvelope::currentMarker()),
]);

it('moves legacy, previous-key and old-cipher rows to the current marker with settings:reencrypt', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['token' => 'synthetic old-key value']);
    insertLegacySecret('legacy', 'synthetic legacy value', new Encrypter($this->oldKey, 'AES-256-CBC'));
    useSettingsEncryptionKeys($this->newKey, [$this->oldKey]);

    $this->artisan('settings:reencrypt', ['--dry-run' => true])->expectsOutput('2 settings rows need re-encryption.')->assertSuccessful();
    $this->artisan('settings:reencrypt')->expectsOutput('Re-encrypted 2 settings rows.')->assertSuccessful();

    expect(DB::table('settings')->whereNotNull('encryption')->pluck('encryption')->unique()->all())->toBe([SecretEnvelope::currentMarker()]);

    // The old key can now leave APP_PREVIOUS_KEYS, and the cipher can change.
    useSettingsEncryptionKeys($this->newKey, cipher: 'AES-256-GCM');
    expect($settings->secret('token')?->reveal())->toBe('synthetic old-key value')
        ->and($settings->secret('legacy')?->reveal())->toBe('synthetic legacy value');

    $this->artisan('settings:reencrypt')->expectsOutput('Re-encrypted 2 settings rows.')->assertSuccessful();
    $this->artisan('settings:reencrypt')->expectsOutput('Re-encrypted 0 settings rows.')->assertSuccessful();
    expect(DB::table('settings')->where('key', 'token')->value('encryption'))->toStartWith('v2:aes-256-gcm:');
});
