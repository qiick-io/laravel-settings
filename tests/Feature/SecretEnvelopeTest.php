<?php

declare(strict_types=1);

use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\ScopeRegistry;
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
    config(['settings.encryption.accept_legacy' => true]);
    app()->instance('envelope-settings-schema', new ArraySettingsSchema([
        Definition::string('token')->secret(),
        Definition::string('legacy')->secret(),
        Definition::string('api_token')->in('api')->scopes('instance', 'user')->secret()->inherits(),
        Definition::string('webhook_secret')->in('webhooks')->scopes('user')->secret(),
    ]));
    app()->tag('envelope-settings-schema', SettingsSchemaContract::class);
});

it('writes the v3 marker and reads legacy laravel-v1 rows side by side', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['token' => 'synthetic current value']);
    insertLegacySecret('legacy', 'synthetic legacy value', new Encrypter($this->oldKey, 'AES-256-CBC'));

    expect(DB::table('settings')->where('key', 'token')->value('encryption'))->toBe(SecretEnvelope::currentMarker())
        ->and(SecretEnvelope::currentMarker())->toMatch('/^v3:aes-256-cbc:[0-9a-f]{16}$/')
        ->and($settings->secret('token')?->reveal())->toBe('synthetic current value')
        ->and($settings->secret('legacy')?->reveal())->toBe('synthetic legacy value')
        ->and($settings->forEdit('app'))->toMatchArray(['has_token' => true, 'has_legacy' => true]);
});

it('can read and write the frozen v3 derivation context', function (): void {
    $context = 'qiick-settings-v3:aes-256-cbc:a:5:{i:0;s:8:"instance";i:1;s:0:"";i:2;N;i:3;s:3:"app";i:4;s:5:"token";}';
    $encrypter = new Encrypter(hash_hkdf('sha256', $this->oldKey, 32, $context), 'AES-256-CBC');
    $settings = app(SettingsContract::class);
    $settings->set(['token' => 'synthetic new secret']);
    $stored = DB::table('settings')->where('key', 'token')->value('value');

    expect($encrypter->decryptString(json_decode($stored, flags: JSON_THROW_ON_ERROR)))->toBe('synthetic new secret');

    DB::table('settings')->where('key', 'token')->update([
        'value' => json_encode($encrypter->encryptString('synthetic archived secret'), JSON_THROW_ON_ERROR),
    ]);

    expect($settings->secret('token')?->reveal())->toBe('synthetic archived secret');
});

it('rejects a missing configured cipher when opening a legacy archive payload', function (): void {
    $ciphertext = app(Encrypter::class)->encryptString('synthetic legacy secret');
    config(['app.cipher' => null]);

    expect(fn () => SecretEnvelope::decrypt('laravel-v1', $ciphertext, '', mustUseCurrentKey: true))
        ->toThrow(UndecryptableSettingException::class, 'app.cipher must name the Laravel cipher.');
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
    $this->artisan('settings:verify')->expectsOutputToContain('2 settings secrets use legacy encryption without row binding.')->assertFailed();

    useSettingsEncryptionKeys($this->newKey, cipher: 'AES-256-GCM');
    $this->artisan('settings:check')->assertSuccessful();
    $settings->set(['token' => 'synthetic replacement value']);
    expect(DB::table('settings')->where('key', 'token')->value('encryption'))->toStartWith('v3:aes-256-gcm:');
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
        ->and(SecretEnvelope::currentMarker())->toStartWith('v3:aes-256-gcm:');
});

it('fails closed on an unknown marker or a malformed key id', function (string $encryption): void {
    $identity = SecretEnvelope::associatedData(ScopeRef::instance(), 'app', 'token');
    $ciphertext = SecretEnvelope::encrypt('synthetic secret', $identity)['ciphertext'];

    expect(SecretEnvelope::isKnownMarker($encryption))->toBeFalse()
        ->and(fn () => SecretEnvelope::decrypt($encryption, $ciphertext, $identity))->toThrow(UndecryptableSettingException::class);
})->with([
    'unknown version' => fn () => 'v4'.substr(SecretEnvelope::currentMarker(), 2),
    'unknown legacy name' => 'laravel-v2',
    'malformed key id' => 'v2:aes-256-cbc:not-a-key-id',
]);

it('refuses a known marker whose key or cipher no configured key matches', function (string $encryption): void {
    $identity = SecretEnvelope::associatedData(ScopeRef::instance(), 'app', 'token');
    $ciphertext = SecretEnvelope::encrypt('synthetic secret', $identity)['ciphertext'];

    expect(SecretEnvelope::isKnownMarker($encryption))->toBeTrue()
        ->and(fn () => SecretEnvelope::decrypt($encryption, $ciphertext, $identity))->toThrow(UndecryptableSettingException::class);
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
    expect(DB::table('settings')->where('key', 'token')->value('encryption'))->toStartWith('v3:aes-256-gcm:');
});

it('rejects a secret copied into another user’s webhook setting', function (string $cipher): void {
    useSettingsEncryptionKeys($this->oldKey, cipher: $cipher);
    $settings = app(SettingsContract::class);
    $owner = ScopeRef::of('user', 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    $recipient = ScopeRef::of('user', 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff');
    $settings->set(['api_token' => 'synthetic original secret'], $owner);
    $settings->set(['webhook_secret' => 'synthetic recipient secret'], $recipient);
    $copied = DB::table('settings')->where('key', 'api_token')->first(['value', 'encryption']);
    DB::table('settings')->where('key', 'webhook_secret')->update((array) $copied);

    expect(fn () => $settings->secret('webhook_secret', $recipient))->toThrow(UndecryptableSettingException::class)
        ->and($settings->forEdit('webhooks', $recipient)['has_webhook_secret'])->toBeFalse()
        ->and($settings->secret('api_token', $owner)?->reveal())->toBe('synthetic original secret')
        ->and($settings->forEdit('api', $owner)['has_api_token'])->toBeTrue();

    $this->artisan('settings:verify')->expectsOutput('1 settings rows failed verification.')->assertFailed();
    $this->artisan('settings:reencrypt', ['--dry-run' => true])->assertFailed();

    // Relabelling the v3 payload must not turn it into a readable unbound secret.
    DB::table('settings')->where('key', 'webhook_secret')->update(['encryption' => 'v2'.substr($copied->encryption, 2)]);
    expect(fn () => $settings->secret('webhook_secret', $recipient))->toThrow(UndecryptableSettingException::class);
})->with(['AES-256-CBC', 'AES-256-GCM']);

it('authenticates each component of the natural key independently', function (): void {
    app(ScopeRegistry::class)->register('custom');
    $ownerId = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    $organisationId = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';
    $scope = ScopeRef::of('user', $ownerId, $organisationId);
    $identity = SecretEnvelope::associatedData($scope, 'app', 'token');
    ['ciphertext' => $ciphertext, 'encryption' => $encryption] = SecretEnvelope::encrypt('synthetic secret', $identity);

    foreach ([
        [ScopeRef::of('custom', $ownerId, $organisationId), 'app', 'token'],
        [ScopeRef::of('user', $organisationId, $organisationId), 'app', 'token'],
        [ScopeRef::of('user', $ownerId), 'app', 'token'],
        [$scope, 'other', 'token'],
        [$scope, 'app', 'other'],
    ] as [$otherScope, $otherGroup, $otherKey]) {
        expect(fn () => SecretEnvelope::decrypt($encryption, $ciphertext, SecretEnvelope::associatedData($otherScope, $otherGroup, $otherKey)))
            ->toThrow(UndecryptableSettingException::class);
    }
});

it('authenticates an inherited secret using the row owner’s scope', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['api_token' => 'synthetic instance secret']);

    expect($settings->secret('api_token', ScopeRef::of('user', 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'))?->reveal())
        ->toBe('synthetic instance secret');
});
