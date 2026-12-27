<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Contracts\SettingsActorResolverContract;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Database\SettingsTable;
use Qiick\Settings\DatabaseSettings;
use Qiick\Settings\Definition;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\SettingsReader;
use Qiick\Settings\SettingsWriter;
use Qiick\Settings\SettingTypeMismatchException;
use Qiick\Settings\StaleSettingException;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Support\SecretEnvelope;
use Qiick\Settings\Testing\ArraySettingsSchema;
use Qiick\Settings\UndecryptableSettingException;

uses(DatabaseMigrations::class);

enum RuntimePasswordPolicy: string implements JsonSerializable
{
    case Optional = 'optional';
    case Required = 'required';

    public function jsonSerialize(): string
    {
        return 'external presentation';
    }
}

enum RuntimeIntegerPolicy: int
{
    case Optional = 0;
    case Required = 1;
}

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
    app()->instance('runtime-settings-schema', new ArraySettingsSchema([
        Definition::string('token')->secret(),
        Definition::string('name')->default('default name')->scopes('instance', 'user'),
        Definition::bool('enabled')->default(false)->scopes('instance', 'user'),
        Definition::bool('two_factor_required')->default(true)->in('security'),
        Definition::int('limit')->default(5)->scopes('instance', 'user'),
        Definition::float('ratio')->default(1.0)->scopes('instance', 'user'),
        Definition::json('modules')->default(fn () => ['one'])->scopes('instance', 'user'),
        Definition::enum('policy', RuntimePasswordPolicy::class)->default(RuntimePasswordPolicy::Optional)->scopes('instance', 'user'),
        Definition::string('footer')->in('design'),
        Definition::string('42')->in('13'),
    ]));
    app()->tag('runtime-settings-schema', SettingsSchemaContract::class);
});

it('round-trips the declared scalar, array and enum types', function (): void {
    $settings = app(SettingsContract::class);
    expect($settings->string('name'))->toBe('default name')
        ->and($settings->int('limit'))->toBe(5)
        ->and($settings->bool('enabled'))->toBeFalse()
        ->and($settings->float('ratio'))->toBe(1.0)
        ->and($settings->array('modules'))->toBe(['one'])
        ->and($settings->enum('policy', RuntimePasswordPolicy::class))->toBe(RuntimePasswordPolicy::Optional);

    $settings->set([
        'name' => 'saved name', 'limit' => 0, 'enabled' => true, 'ratio' => 2.0,
        'modules' => ['two' => false], 'policy' => RuntimePasswordPolicy::Required,
    ]);

    expect(app(SettingsContract::class))->toBe($settings)
        ->and($settings->string('name'))->toBe('saved name')
        ->and($settings->int('limit'))->toBe(0)
        ->and($settings->bool('enabled'))->toBeTrue()
        ->and($settings->float('ratio'))->toBe(2.0)
        ->and($settings->array('modules'))->toBe(['two' => false])
        ->and($settings->enum('policy', RuntimePasswordPolicy::class))->toBe(RuntimePasswordPolicy::Required)
        ->and(json_decode(DB::table('settings')->where('key', 'policy')->value('value'), true))->toBe('required');
});

it('round-trips an integer-backed enum', function (): void {
    app()->instance('runtime-integer-schema', new ArraySettingsSchema([
        Definition::enum('int_policy', RuntimeIntegerPolicy::class)->default(RuntimeIntegerPolicy::Required),
    ]));
    app()->tag('runtime-integer-schema', SettingsSchemaContract::class);
    app()->forgetScopedInstances();

    $settings = app(SettingsContract::class);
    $settings->set(['int_policy' => RuntimeIntegerPolicy::Optional]);

    expect($settings->enum('int_policy', RuntimeIntegerPolicy::class))->toBe(RuntimeIntegerPolicy::Optional)
        ->and(json_decode(DB::table('settings')->where('key', 'int_policy')->value('value'), true))->toBe(0);
});

it('preserves JSON list order and exposes the engine’s object key order', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['modules' => ['z' => 'last', 'a' => 'first']]);

    $expectedOrder = DB::connection()->getDriverName() === 'mysql' ? ['a', 'z'] : ['z', 'a'];
    $modules = $settings->array('modules');

    expect(array_keys($modules))->toBe($expectedOrder)
        ->and($modules)->toMatchArray(['z' => 'last', 'a' => 'first']);

    $orderedModules = [['key' => 'z'], ['key' => 'a']];
    $settings->set(['modules' => $orderedModules]);

    expect($settings->array('modules'))->toBe($orderedModules);
});

it('creates a revision-one tombstone when forgetting a key that has never been written', function (): void {
    $settings = app(SettingsContract::class);
    expect($settings->revision('app'))->toBe(0);

    $settings->forget('name');
    $row = DB::table('settings')->where('key', 'name')->sole();

    expect($row->value)->toBeNull()
        ->and($row->revision)->toBe(1)
        ->and($settings->revision('app'))->toBe(1)
        ->and($settings->string('name'))->toBe('default name');
});

it('recreates only the needed write lock after a restore or table truncation', function (): void {
    DB::table('settings_write_locks')->delete();
    $this->artisan('settings:check')->assertSuccessful();
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'saved without seeded buckets']);
    $settings->set(['name' => 'updated without duplicate buckets'], expectedRevision: 1);

    expect(DB::table('settings_write_locks')->pluck('id')->all())->toBe([36])
        ->and($settings->string('name'))->toBe('updated without duplicate buckets')
        ->and($settings->revision('app'))->toBe(2);
    $this->artisan('settings:check')->assertSuccessful();
});

it('keeps scopes isolated and restricts writes to declared keys and types', function (): void {
    $settings = app(SettingsContract::class);
    $user = ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b');
    $settings->set([
        'name' => 'user name', 'limit' => 9, 'enabled' => true, 'ratio' => 2.5,
        'modules' => ['user-module'], 'policy' => RuntimePasswordPolicy::Required,
    ], $user);

    expect($settings->string('name', $user))->toBe('user name')
        ->and($settings->string('name'))->toBe('default name')
        ->and($settings->int('limit', $user))->toBe(9)
        ->and($settings->bool('enabled', $user))->toBeTrue()
        ->and($settings->float('ratio', $user))->toBe(2.5)
        ->and($settings->array('modules', $user))->toBe(['user-module'])
        ->and($settings->enum('policy', RuntimePasswordPolicy::class, $user))->toBe(RuntimePasswordPolicy::Required)
        ->and($settings->revision('app', $user))->toBeGreaterThan(1)
        ->and($settings->all('app', $user)['name'])->toBe('user name')
        ->and($settings->forEdit('app', $user))->not->toHaveKey('has_token')
        ->and(fn () => $settings->set(['enabled' => true, 'never_declared' => 'synthetic']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $settings->set(['footer' => 'disallowed'], $user))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $settings->set(['limit' => '4']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $settings->forget('never_declared'))->toThrow(InvalidArgumentException::class)
        ->and($settings->bool('enabled'))->toBeFalse();
});

it('rejects invalid typed reads even when the setting has no stored row', function (Closure $read, string $message): void {
    $settings = app(SettingsContract::class);
    expect($settings->bool('two_factor_required'))->toBeTrue()
        ->and(fn () => $read($settings))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'unknown security flag' => [fn (SettingsContract $settings) => $settings->bool('two_factor_requird'), 'Setting two_factor_requird is not declared.'],
    'unknown secret' => [fn (SettingsContract $settings) => $settings->secret('missing'), 'Setting missing is not declared.'],
    'wrong scope' => [fn (SettingsContract $settings) => $settings->bool('two_factor_required', ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b')), 'Setting two_factor_required is not declared for scope user.'],
    'wrong secret scope' => [fn (SettingsContract $settings) => $settings->secret('token', ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b')), 'Setting token is not declared for scope user.'],
    'wrong getter' => [fn (SettingsContract $settings) => $settings->string('enabled'), 'Setting enabled cannot be read as string.'],
    'wrong enum' => [fn (SettingsContract $settings) => $settings->enum('policy', RuntimeIntegerPolicy::class), 'Setting policy cannot be read as enum.'],
    'secret read as string' => [fn (SettingsContract $settings) => $settings->string('token'), 'Setting token cannot be read as string.'],
    'public setting read as secret' => [fn (SettingsContract $settings) => $settings->secret('name'), 'Setting name cannot be read as a secret.'],
]);

it('repeats an undeclared key in the error only when it is printable and fits the key column', function (string $key, string $message): void {
    expect(fn () => app(SettingsContract::class)->string($key))->toThrow(function (InvalidArgumentException $exception) use ($message): void {
        expect($exception->getMessage())->toBe($message);
    });
})->with([
    'line break' => ["missing\n[2026-12-26 00:00:00] production.CRITICAL: forged", 'The settings key is not declared.'],
    'escape sequence' => ["missing\e[31m", 'The settings key is not declared.'],
    'line separator' => ["missing\u{2028}forged", 'The settings key is not declared.'],
    'invalid UTF-8' => ["missing\xFF", 'The settings key is not declared.'],
    'empty' => ['', 'The settings key is not declared.'],
    'longer than the key column' => [str_repeat('a', 192), 'The settings key is not declared.'],
    'as long as the key column' => [str_repeat('a', 191), 'Setting '.str_repeat('a', 191).' is not declared.'],
    'accented' => ['größe', 'Setting größe is not declared.'],
]);

it('reports mismatched database values without including the stored value', function (): void {
    $reporter = Mockery::mock(ExceptionHandler::class);
    $reporter->shouldReceive('report')->times(4)->with(Mockery::on(static function (Throwable $exception): bool {
        return $exception instanceof SettingTypeMismatchException && ! str_contains((string) $exception, 'synthetic-invalid-value');
    }));
    app()->instance(ExceptionHandler::class, $reporter);
    DB::table('settings')->insert([
        ['scope' => 'instance', 'group' => 'app', 'key' => 'limit', 'value' => '"synthetic-invalid-value"', 'encryption' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'instance', 'group' => 'app', 'key' => 'policy', 'value' => '"synthetic-invalid-value"', 'encryption' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ['scope' => 'instance', 'group' => 'app', 'key' => 'enabled', 'value' => 'true', 'encryption' => 'laravel-v1', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
    ]);
    $settings = app(SettingsContract::class);

    expect($settings->int('limit'))->toBe(5)
        ->and($settings->enum('policy', RuntimePasswordPolicy::class))->toBe(RuntimePasswordPolicy::Optional);
    DB::table('settings')->where('key', 'policy')->update(['value' => '1', 'revision' => 2]);
    app()->forgetScopedInstances();
    $settings = app(SettingsContract::class);
    expect($settings->enum('policy', RuntimePasswordPolicy::class))->toBe(RuntimePasswordPolicy::Optional)
        ->and($settings->bool('enabled'))->toBeFalse();
});

it('reads a stored empty JSON object as an empty array', function (): void {
    DB::table('settings')->insert([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'modules',
        'value' => '{}',
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);
    app()->forgetScopedInstances();
    $settings = app(SettingsContract::class);

    expect($settings->array('modules'))->toBe([])
        ->and($settings->all('app')['modules'])->toBe([]);
});

it('reads a null boolean default as false from bool() and as null from all()', function (): void {
    app()->instance('nullable-bool-schema', new ArraySettingsSchema([
        Definition::bool('optional_flag'),
    ]));
    app()->tag('nullable-bool-schema', SettingsSchemaContract::class);
    app()->forgetScopedInstances();
    $settings = app(SettingsContract::class);

    expect($settings->bool('optional_flag'))->toBeFalse()
        ->and($settings->all('app')['optional_flag'])->toBeNull();

    $settings->set(['optional_flag' => false]);

    expect($settings->bool('optional_flag'))->toBeFalse()
        ->and($settings->all('app')['optional_flag'])->toBeFalse();
});

it('returns null when an enum read is not an instance of the declared enum', function (): void {
    $reader = new readonly class(app(DefinitionRegistry::class), app(SettingsGroupMemo::class), app(SettingsConfig::class), app(ExceptionHandler::class)) extends SettingsReader
    {
        public function value(string $key, ScopeRef $scope, string $type, ?string $enum = null): mixed
        {
            return 'required';
        }
    };
    $settings = new DatabaseSettings(
        $reader,
        app(SettingsWriter::class),
        app(SettingsTable::class),
        app(SettingsGroupMemo::class),
    );

    expect($settings->enum('policy', RuntimePasswordPolicy::class))->toBeNull();
});

it('returns null when a JSON read is not an array', function (): void {
    $reader = new readonly class(app(DefinitionRegistry::class), app(SettingsGroupMemo::class), app(SettingsConfig::class), app(ExceptionHandler::class)) extends SettingsReader
    {
        public function value(string $key, ScopeRef $scope, string $type, ?string $enum = null): mixed
        {
            return (object) ['unexpected' => true];
        }
    };
    $settings = new DatabaseSettings(
        $reader,
        app(SettingsWriter::class),
        app(SettingsTable::class),
        app(SettingsGroupMemo::class),
    );

    expect($settings->array('modules'))->toBeNull();
});

it('treats a stored JSON number outside the finite float range as a type mismatch', function (): void {
    DB::table('settings')->insert([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'modules',
        'value' => '{"count":1e400}',
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);
    $settings = app(SettingsContract::class);

    expect($settings->array('modules'))->toBe(['one'])
        ->and($settings->all('app')['modules'])->toBe(['one']);

    $this->artisan('settings:verify')
        ->expectsOutput('1 settings rows failed verification.')
        ->assertExitCode(1);
})->skip(
    fn (): bool => DB::connection()->getDriverName() !== 'sqlite',
    'Only SQLite stores a JSON number beyond the float range verbatim.',
);

it('stores ciphertext and exposes only a presence flag for secret settings', function (): void {
    $settings = app(SettingsContract::class);
    $plaintext = 'synthetic database secret';
    expect($settings->secret('token'))->toBeNull()->and($settings->forEdit('app')['has_token'])->toBeFalse();
    $settings->set(['name' => 'editable', 'token' => $plaintext]);
    $row = DB::table('settings')->where('key', 'token')->first();
    $ciphertext = json_decode($row->value, true);
    $secret = $settings->secret('token');

    expect($row->encryption)->toMatch('/^v3:aes-256-cbc:[0-9a-f]{16}$/')
        ->and($ciphertext)->toBeString()->not->toContain($plaintext)
        ->and($secret->reveal())->toBe($plaintext)
        ->and(array_values(get_mangled_object_vars($secret)))->toBe([
            $ciphertext, $row->encryption, SecretEnvelope::associatedData(ScopeRef::instance(), 'app', 'token'),
        ])
        ->and($settings->all('app'))->toHaveKey('name', 'editable')
        ->and($settings->all('app'))->not->toHaveKey('token')
        ->and($settings->all('app'))->not->toHaveKey('has_token')
        ->and($settings->forEdit('app'))->not->toHaveKey('token')
        ->and($settings->forEdit('app')['has_token'])->toBeTrue()
        ->and($settings->forEdit('app')['name'])->toBe('editable');

    $settings->set(['token' => null]);
    expect($settings->secret('token'))->toBeNull()
        ->and($settings->forEdit('app')['has_token'])->toBeFalse()
        ->and(DB::table('settings')->where('key', 'token')->first()->encryption)->toBeNull();
});

it('reads typed values and secrets when a host Json decoder rewrites model attributes', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set([
        'name' => 'host-safe name',
        'limit' => 0,
        'modules' => ['two' => false],
        'token' => 'synthetic host-safe secret',
    ]);

    Json::decodeUsing(fn (mixed $json, ?bool $associative): array => ['decoded_by' => 'host']);

    try {
        app()->forgetScopedInstances();
        $settings = app(SettingsContract::class);

        $memo = app(SettingsGroupMemo::class);
        $memoizedRows = $memo->rows(ScopeRef::instance(), 'app');

        expect($settings->string('name'))->toBe('host-safe name')
            ->and($settings->int('limit'))->toBe(0)
            ->and($settings->array('modules'))->toBe(['two' => false])
            ->and($settings->secret('token')?->reveal())->toBe('synthetic host-safe secret')
            ->and($settings->forEdit('app')['has_token'])->toBeTrue()
            ->and($memo->rows(ScopeRef::instance(), 'app'))->toBe($memoizedRows)
            ->and($settings->string('name'))->toBe('host-safe name');
    } finally {
        Json::decodeUsing(null);
        app()->forgetScopedInstances();
    }
});

it('returns the edit payload when the host encrypter cannot be resolved', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'editable', 'token' => 'synthetic secret']);
    config(['app.key' => null]);
    app()->forgetInstance('encrypter');
    app()->forgetScopedInstances();

    $edit = app(SettingsContract::class)->forEdit('app');

    expect($edit['name'])->toBe('editable')
        ->and($edit['has_token'])->toBeFalse();
});

it('fails closed when a stored secret is corrupt or plaintext', function (?string $encryption, string $value): void {
    $settings = app(SettingsContract::class);
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token',
        'value' => $value, 'encryption' => $encryption,
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    expect(fn () => $settings->secret('token'))->toThrow(UndecryptableSettingException::class);
    config(['settings.encryption.strict' => false]);
    expect($settings->secret('token'))->toBeNull();
})->with([
    [null, '"synthetic-invalid-payload"'],
    ['laravel-v1', '"synthetic-invalid-payload"'],
    ['unknown', '"synthetic-invalid-payload"'],
    ['laravel-v1', 'false'],
]);

it('uses previous Laravel keys for stored secrets during rotation', function (): void {
    $settings = app(SettingsContract::class);
    $previousKey = config('app.key');
    $settings->set(['token' => 'synthetic rotation value']);
    config([
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'app.previous_keys' => [$previousKey],
    ]);
    app()->forgetInstance('encrypter');

    expect($settings->secret('token')->reveal())->toBe('synthetic rotation value')
        ->and(app(StringEncrypter::class)->getAllKeys())->toHaveCount(2);
});

it('advances the group revision even when writing a different key or clearing a value', function (): void {
    $settings = app(SettingsContract::class);
    expect($settings->revision('app'))->toBe(0);
    $settings->set(['name' => 'created'], expectedRevision: 0);
    expect($settings->revision('app'))->toBe(1);
    $settings->set(['enabled' => true], expectedRevision: 1);
    expect($settings->revision('app'))->toBe(2);
    $settings->forget('name');

    expect($settings->revision('app'))->toBe(3)
        ->and($settings->string('name'))->toBe('default name')
        ->and(DB::table('settings')->where('key', 'name')->first()->value)->toBeNull()
        ->and(fn () => $settings->set(['name' => 'stale'], expectedRevision: 1))->toThrow(StaleSettingException::class);

    $settings->set(['name' => 'recreated'], expectedRevision: 3);
    expect($settings->revision('app'))->toBe(4)->and($settings->string('name'))->toBe('recreated');
});

it('accepts a conditional batch only within one group and writes unconditional groups atomically', function (): void {
    $settings = app(SettingsContract::class);

    expect(fn () => $settings->set(['name' => 'app', 'footer' => 'design'], expectedRevision: 0))
        ->toThrow(InvalidArgumentException::class, 'one settings group')
        ->and($settings->revision('app'))->toBe(0)
        ->and($settings->revision('design'))->toBe(0);

    $settings->set(['name' => 'app', 'footer' => 'design']);
    expect($settings->revision('app'))->toBe(1)
        ->and($settings->revision('design'))->toBe(1)
        ->and($settings->all('design'))->toBe(['footer' => 'design']);
});

it('rolls back values and revisions with an enclosing transaction', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'before']);

    DB::beginTransaction();

    try {
        $settings->set(['name' => 'inside', 'footer' => 'inside']);
        expect($settings->string('name'))->toBe('inside')->and($settings->revision('app'))->toBe(2);
    } finally {
        DB::rollBack();
    }

    expect($settings->string('name'))->toBe('before')
        ->and($settings->revision('app'))->toBe(1)
        ->and($settings->revision('design'))->toBe(0);
});

it('rejects a batch whose JSON or group revision cannot be stored', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set([]);
    expect($settings->revision('app'))->toBe(0);
    expect(fn () => $settings->set(['name' => 'first', 'modules' => [INF]]))
        ->toThrow(InvalidArgumentException::class, 'does not match its declared type');

    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'design', 'key' => 'footer', 'revision' => 2147483646, 'value' => '"previous"',
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
    $settings->set(['footer' => 'current']);
    expect($settings->revision('design'))->toBe(2147483647);

    expect(fn () => $settings->set(['name' => 'first', 'footer' => 'new']))
        ->toThrow(OverflowException::class)
        ->and($settings->revision('app'))->toBe(0)
        ->and($settings->string('footer'))->toBe('current');
});

it('inserts and updates settings using the configured scope ID column', function (): void {
    Schema::table('settings', fn (Blueprint $table) => $table->renameColumn('scope_id', 'scope_ref'));
    config(['settings.migrations.load' => false, 'settings.columns.scope_id' => 'scope_ref']);

    $settings = app(SettingsContract::class);
    $user = ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b');
    $settings->set(['name' => 'user'], $user);
    $settings->set(['name' => 'instance']);

    $settings->set(['name' => 'updated user'], $user);

    expect(DB::table('settings')->where('scope', 'user')->pluck('scope_ref')->all())->toBe([$user->id])
        ->and(DB::table('settings')->where('scope', 'instance')->value('scope_ref'))->toBe('')
        ->and($settings->string('name', $user))->toBe('updated user')
        ->and($settings->string('name'))->toBe('instance');
});

it('uses fixed identity-free locks and restores a missing bucket without adding others', function (): void {
    expect(DB::table('settings_write_locks')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all())
        ->toBe(range(0, 63));
    DB::table('settings_write_locks')->where('id', 36)->delete();

    app(SettingsContract::class)->set(['name' => 'saved']);

    expect(DB::table('settings_write_locks')->orderBy('id')->pluck('id')->all())->toBe(range(0, 63))
        ->and(DB::table('settings')->count())->toBe(1);
});

it('supports numeric keys and groups and normalizes a string database revision', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['42' => 'numeric']);
    $database = DB::connection()->getPdo();
    $database->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

    try {
        expect($settings->string('42'))->toBe('numeric')
            ->and($settings->revision('13'))->toBe(1);
    } finally {
        $database->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }
});

it('preserves the creation time and records the last write in UTC', function (): void {
    $settings = app(SettingsContract::class);
    $previousTimezone = date_default_timezone_get();
    config(['app.timezone' => 'Asia/Tokyo']);
    date_default_timezone_set('Asia/Tokyo');
    Date::setTestNow('2026-11-25 18:00:00 Asia/Tokyo');

    try {
        $settings->set(['name' => 'original']);
        Date::setTestNow('2026-11-25 19:00:00 Asia/Tokyo');
        $settings->set(['name' => 'updated']);
        $row = DB::table('settings')->where('key', 'name')->first();

        expect($row->created_at)->toBe('2026-11-25 09:00:00')
            ->and($row->updated_at)->toBe('2026-11-25 10:00:00');
    } finally {
        Date::setTestNow();
        date_default_timezone_set($previousTimezone);
    }
});

it('records the public ID of the user on the default guard, never the internal key', function (): void {
    $settings = app(SettingsContract::class);
    $updatedBy = fn (): ?string => DB::table('settings')->where('key', 'name')->value('updated_by');

    $this->actingAs(new GenericUser(['id' => 42, 'public_id' => 'B8D0A6C8-3F2E-4F0A-9D7E-1C5B2A3E4F60']));
    $settings->set(['name' => 'by a person']);
    expect($updatedBy())->toBe('b8d0a6c8-3f2e-4f0a-9d7e-1c5b2a3e4f60');

    $this->actingAs(new GenericUser(['id' => 43, 'public_id' => '6f1c2d3e-4b5a-4c6d-8e7f-90a1b2c3d4e5']));
    $settings->forget('name');
    expect($updatedBy())->toBe('6f1c2d3e-4b5a-4c6d-8e7f-90a1b2c3d4e5');

    $this->actingAs(new GenericUser(['id' => 44]));
    $settings->set(['name' => 'by a user without a public ID']);
    expect($updatedBy())->toBeNull();

    $this->actingAs(new GenericUser(['id' => 45, 'public_id' => 'not-a-uuid']));
    $settings->set(['name' => 'by a user with an invalid public ID']);
    expect($updatedBy())->toBeNull();

    $this->actingAs(new GenericUser(['id' => 46, 'public_id' => '6f1c2d3e-4b5a-4c6d-8e7f-90a1b2c3d4e5']));
    $settings->set(['name' => 'again by a person']);
    auth()->forgetGuards();
    $settings->set(['name' => 'by the system']);
    expect($updatedBy())->toBeNull();
});

it('records the actor of a product-bound resolver, such as an API key owner', function (): void {
    app()->instance(SettingsActorResolverContract::class, new class implements SettingsActorResolverContract
    {
        public function actorPublicId(): ?string
        {
            return '0E9D8C7B-6A5F-4E3D-9C2B-1A0F9E8D7C6B';
        }
    });
    app()->forgetScopedInstances();

    app(SettingsContract::class)->set(['name' => 'through the API']);

    expect(DB::table('settings')->where('key', 'name')->value('updated_by'))->toBe('0e9d8c7b-6a5f-4e3d-9c2b-1a0f9e8d7c6b');
});

it('rejects a resolver that returns an internal key instead of a public UUID', function (): void {
    app()->instance(SettingsActorResolverContract::class, new class implements SettingsActorResolverContract
    {
        public function actorPublicId(): ?string
        {
            return '42';
        }
    });
    app()->forgetScopedInstances();

    expect(fn () => app(SettingsContract::class)->set(['name' => 'rejected']))
        ->toThrow(InvalidArgumentException::class, 'The settings actor resolver must return a UUID or null.')
        ->and(DB::table('settings')->count())->toBe(0);
});
