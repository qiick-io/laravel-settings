<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsChangeRecorderContract;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Data\SettingChangeData;
use Qiick\Settings\Definition;
use Qiick\Settings\Laravel\SettingsServiceProvider;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Support\NullSettingsChangeRecorder;
use Qiick\Settings\Support\SecretEnvelope;
use Qiick\Settings\Testing\ArraySettingsSchema;

/*
 * Every settings write hands each key to the bound recorder inside the write
 * transaction, with old and new values and secrets masked.
 */

uses(DatabaseMigrations::class);

/** Collects the changes and whether each arrived inside a transaction. */
final class CollectingSettingsChangeRecorder implements SettingsChangeRecorderContract
{
    /** @var list<array{change: SettingChangeData, transactionLevel: int}> */
    public array $records = [];

    public bool $shouldFail = false;

    public function record(SettingChangeData $change): void
    {
        $this->records[] = ['change' => $change, 'transactionLevel' => DB::transactionLevel()];

        if ($this->shouldFail) {
            throw new RuntimeException('synthetic recorder failure');
        }
    }
}

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
    app()->instance('recorder-settings-schema', new ArraySettingsSchema([
        Definition::string('name')->scopes('instance', 'user'),
        Definition::int('limit')->scopes('instance', 'user'),
        Definition::string('token')->scopes('instance', 'user')->secret(),
    ]));
    app()->tag('recorder-settings-schema', SettingsSchemaContract::class);
    $this->recorder = new CollectingSettingsChangeRecorder;
    app()->instance(SettingsChangeRecorderContract::class, $this->recorder);
});

it('binds a recorder that keeps nothing by default', function (): void {
    app()->forgetInstance(SettingsChangeRecorderContract::class);
    app()->offsetUnset(SettingsChangeRecorderContract::class);
    app()->register(SettingsServiceProvider::class, force: true);

    expect(app(SettingsChangeRecorderContract::class))->toBeInstanceOf(NullSettingsChangeRecorder::class);
});

it('records created, updated and cleared values with the revision, organisation and actor', function (): void {
    $settings = app(SettingsContract::class);
    $scope = ScopeRef::userInOrganisation(new GenericUser(['id' => '042']), 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    auth()->guard()->setUser(new GenericUser(['id' => '042', 'public_id' => 'e8c6c069-4527-41da-9483-c65bbdad5d6b']));

    $settings->set(['name' => 'first', 'limit' => 3], $scope);
    $settings->set(['name' => 'second'], $scope);
    $settings->forget('limit', $scope);

    $changes = array_map(fn (array $record): SettingChangeData => $record['change'], $this->recorder->records);

    expect(array_map(fn (SettingChangeData $change): array => [$change->key, $change->operation, $change->oldValue, $change->newValue, $change->revision], $changes))->toBe([
        ['name', 'created', null, 'first', 1],
        ['limit', 'created', null, 3, 1],
        ['name', 'updated', 'first', 'second', 2],
        ['limit', 'cleared', 3, null, 3],
    ])
        ->and($changes[0]->scope)->toBe('user')
        ->and($changes[0]->scopeId)->toBe('042')
        ->and($changes[0]->organisationId)->toBe('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee')
        ->and($changes[0]->group)->toBe('app')
        ->and($changes[0]->isSecret)->toBeFalse()
        ->and($changes[0]->actorPublicId)->toBe('e8c6c069-4527-41da-9483-c65bbdad5d6b')
        ->and(array_column($this->recorder->records, 'transactionLevel'))->each->toBeGreaterThan(0);
});

it('masks secret values and never hands over plaintext or ciphertext', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['token' => 'synthetic first secret']);
    $settings->set(['token' => 'synthetic second secret']);
    $settings->forget('token');
    $ciphertexts = DB::table('settings')->pluck('value')->all();

    $changes = array_map(fn (array $record): SettingChangeData => $record['change'], $this->recorder->records);
    $serialized = serialize($changes);

    expect(array_map(fn (SettingChangeData $change): array => [$change->operation, $change->oldValue, $change->newValue, $change->isSecret], $changes))->toBe([
        ['created', null, '[redacted]', true],
        ['updated', '[redacted]', '[redacted]', true],
        ['cleared', '[redacted]', null, true],
    ])
        ->and($serialized)->not->toContain('synthetic');
});

it('rolls the write back when the recorder throws', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'kept']);
    $this->recorder->shouldFail = true;

    expect(fn () => $settings->set(['name' => 'rolled back']))->toThrow(RuntimeException::class, 'synthetic recorder failure')
        ->and($settings->string('name'))->toBe('kept')
        ->and($settings->revision('app'))->toBe(1);
});

it('masks a row that held ciphertext even after its definition stopped being secret', function (): void {
    // As if `name` had been declared secret in an earlier release.
    ['encryption' => $encryption, 'ciphertext' => $ciphertext] = SecretEnvelope::encrypt('synthetic former secret');
    DB::table('settings')->insert([
        'scope' => 'instance', 'scope_id' => '', 'group' => 'app', 'key' => 'name',
        'value' => json_encode($ciphertext, JSON_THROW_ON_ERROR), 'encryption' => $encryption,
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    app(SettingsContract::class)->set(['name' => 'now plain']);

    $change = $this->recorder->records[0]['change'];

    expect([$change->operation, $change->oldValue, $change->newValue, $change->isSecret])->toBe(['updated', '[redacted]', '[redacted]', true])
        ->and(serialize($change))->not->toContain($ciphertext)->not->toContain('synthetic former secret');
});
