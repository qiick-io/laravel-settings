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
 * The application encrypts other values with the same APP_KEY. A person who can write to the database
 * but does not have the key must not be able to turn one of those values into a settings secret.
 */

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
    app()->instance('legacy-refusal-schema', new ArraySettingsSchema([Definition::string('token')->secret()]));
    app()->tag('legacy-refusal-schema', SettingsSchemaContract::class);
});

dataset('planted application ciphertext', [
    'laravel-v1 with an encrypted string' => [fn (): array => ['laravel-v1', app(Encrypter::class)->encryptString('attacker-chosen')]],
    'laravel-v1 with a serialized value' => [fn (): array => ['laravel-v1', app(Encrypter::class)->encrypt('attacker-chosen')]],
    // The key ID is public: every v3 row shows it.
    'v2 with an encrypted string' => [fn (): array => ['v2'.substr(SecretEnvelope::currentMarker(), 2), app(Encrypter::class)->encryptString('attacker-chosen')]],
]);

it('refuses application ciphertext planted as a settings secret', function (array $planted): void {
    [$marker, $ciphertext] = $planted;
    $settings = app(SettingsContract::class);
    $settings->set(['token' => 'synthetic real secret']);
    $row = ['encryption' => $marker, 'value' => json_encode($ciphertext, JSON_THROW_ON_ERROR)];
    DB::table('settings')->update($row);
    app()->forgetScopedInstances();
    $settings = app(SettingsContract::class);

    expect(fn () => $settings->secret('token'))->toThrow(UndecryptableSettingException::class, 'settings.encryption.accept_legacy')
        ->and($settings->forEdit('app'))->toBe(['has_token' => false]);

    $this->artisan('settings:verify')
        ->expectsOutput('1 settings secrets use a legacy encryption format and are refused.')
        ->expectsOutputToContain('UPGRADING.md#legacy-secrets')
        ->doesntExpectOutputToContain('failed verification')
        ->doesntExpectOutputToContain('settings:reencrypt')
        ->assertFailed();

    foreach ([true, false] as $isDryRun) {
        $this->artisan('settings:reencrypt', ['--dry-run' => $isDryRun])
            ->expectsOutput('1 encrypted settings rows could not be read.')
            ->expectsOutputToContain('1 of them use a legacy encryption format, refused while settings.encryption.accept_legacy is off.')
            ->assertFailed();
    }

    expect((array) DB::table('settings')->first(['encryption', 'value']))->toBe($row);
    $this->artisan('settings:export')->expectsOutput('Could not export the settings store.')->assertFailed();

    // Saving the secret again repairs the row.
    $settings->set(['token' => 'synthetic real secret']);
    $this->artisan('settings:verify')->doesntExpectOutputToContain('are refused')->assertSuccessful();
})->with('planted application ciphertext');

it('upgrades legacy secrets only while the operator accepts them', function (): void {
    $ciphertext = json_encode(app(Encrypter::class)->encryptString('synthetic legacy secret'), JSON_THROW_ON_ERROR);
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token', 'encryption' => 'laravel-v1',
        'value' => $ciphertext,
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
    config(['settings.encryption.accept_legacy' => true]);
    DB::table('settings')->update(['value' => '"synthetic damaged ciphertext"']);
    $this->artisan('settings:reencrypt')->doesntExpectOutputToContain('legacy encryption format')->assertFailed();
    DB::table('settings')->update(['value' => $ciphertext]);
    $this->artisan('settings:check')->expectsOutputToContain('settings.encryption.accept_legacy is on.')->assertSuccessful();
    $this->artisan('settings:reencrypt')->expectsOutput('Re-encrypted 1 settings rows.')->assertSuccessful();

    config(['settings.encryption.accept_legacy' => false]);
    $this->artisan('settings:check')->doesntExpectOutputToContain('accept_legacy')->assertSuccessful();
    $this->artisan('settings:verify')->assertSuccessful();
    expect(app(SettingsContract::class)->secret('token')?->reveal())->toBe('synthetic legacy secret');
});

it('does not call a damaged current secret a legacy one', function (): void {
    app(SettingsContract::class)->set(['token' => 'synthetic secret']);
    DB::table('settings')->update(['value' => '"synthetic damaged ciphertext"']);

    $this->artisan('settings:reencrypt')
        ->expectsOutput('1 encrypted settings rows could not be read.')
        ->doesntExpectOutputToContain('legacy encryption format')
        ->assertFailed();
});
