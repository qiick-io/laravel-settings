<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Database\SettingsArchive;
use Qiick\Settings\Database\SettingsVerification;
use Qiick\Settings\Definition;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\ScopeRegistry;
use Qiick\Settings\Testing\ArraySettingsSchema;
use Symfony\Component\Console\Output\BufferedOutput;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC', 'settings.encryption.accept_legacy' => true]);
    app(ScopeRegistry::class)->register('project', instanceLike: true);
    app()->instance('archive-settings-schema', new ArraySettingsSchema([
        Definition::string('name')->default('fallback')->scopes('instance', 'user', 'project'),
        Definition::string('token')->scopes('instance', 'organisation')->secret(),
        Definition::float('ratio')->in('display'),
        Definition::json('layout')->scopes('instance')->version(32767, fn (mixed $value, int $storedVersion): mixed => $value),
    ]));
    app()->tag('archive-settings-schema', SettingsSchemaContract::class);
});

function settingsArchiveFile(mixed $document): string
{
    $file = tempnam(sys_get_temp_dir(), 'qiick-settings-');
    file_put_contents($file, is_string($document) ? $document : json_encode($document, JSON_THROW_ON_ERROR));

    return $file;
}

/** Flattens the strings a stack trace recorded as arguments, including inside arrays, stdClass rows and models. */
function settingsTraceArguments(mixed $value, int $depth = 0): string
{
    if ($depth > 6) {
        return '';
    }

    if (is_string($value)) {
        return $value."\n";
    }

    if ($value instanceof Model) {
        $value = $value->getAttributes();
    } elseif ($value instanceof stdClass) {
        $value = get_object_vars($value);
    }

    if (! is_array($value)) {
        return '';
    }

    return implode('', array_map(fn (mixed $item): string => settingsTraceArguments($item, $depth + 1), $value));
}

/** @return array<string, mixed> */
function settingsArchiveRow(array $changes = []): array
{
    return array_replace([
        'scope' => 'instance',
        'scope_id' => '',
        'organisation_id' => null,
        'group' => 'app',
        'key' => 'name',
        'value' => 'from archive',
        'encryption' => null,
        'value_version' => 1,
        'revision' => 3,
        'metadata' => null,
        'created_at' => null,
        'updated_at' => null,
    ], $changes);
}

it('round-trips JSON metadata timestamps and ciphertext without exposing row IDs', function (): void {
    $settings = app(SettingsContract::class);
    $plain = '<info>literal markup</info>';
    $settings->set(['name' => $plain, 'token' => 'synthetic backup secret', 'ratio' => 2.0]);
    $timestamp = '2026-11-25 11:00:00';
    DB::table('settings')->where('key', 'token')->update([
        'metadata' => '{"source":"fixture","empty_object":{}}',
        'created_at' => $timestamp,
        'updated_at' => $timestamp,
        'revision' => 5,
    ]);
    $ciphertext = json_decode(DB::table('settings')->where('key', 'token')->value('value'), true);
    expect(Artisan::call('settings:export'))->toBe(0);
    $output = Artisan::output();
    $archive = json_decode($output, flags: JSON_THROW_ON_ERROR);
    $rows = collect($archive->settings)->keyBy('key');
    $token = $rows->get('token');

    expect($archive->version)->toBe(2)
        ->and($output)->not->toContain('synthetic backup secret')
        ->and($rows->get('name')->value)->toBe($plain)
        ->and($rows->get('ratio')->value)->toBe(2.0)
        ->and($token->value)->toBe($ciphertext)
        ->and(get_object_vars($token))->not->toHaveKey('id')
        ->and($token->revision)->toBe(5)
        ->and($token->metadata->source)->toBe('fixture')
        ->and($token->metadata->empty_object)->toBeInstanceOf(stdClass::class)
        ->and($token->created_at)->toBe($timestamp)
        ->and($token->updated_at)->toBe($timestamp);

    DB::table('settings')->delete();
    $file = settingsArchiveFile($output);

    try {
        $this->artisan('settings:import', ['file' => $file])
            ->expectsOutput('Imported 3 settings rows.')
            ->assertSuccessful();
        $restored = DB::table('settings')->where('key', 'token')->first();
        expect(json_decode($restored->value, true))->toBe($ciphertext)
            ->and(json_decode($restored->metadata)->empty_object)->toBeInstanceOf(stdClass::class)
            ->and($restored->created_at)->toBe($timestamp)
            ->and($restored->updated_at)->toBe($timestamp)
            ->and($settings->revision('app'))->toBe(5)
            ->and($settings->string('name'))->toBe($plain)
            ->and($settings->float('ratio'))->toBe(2.0)
            ->and($settings->secret('token')->reveal())->toBe('synthetic backup secret');
    } finally {
        unlink($file);
    }
});

it('restores a shared v2 envelope in two organisation settings', function (): void {
    $settings = app(SettingsContract::class);
    $first = ScopeRef::organisation('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    $other = ScopeRef::organisation('bbbbbbbb-cccc-4ddd-8eee-ffffffffffff');
    $encrypter = app(Encrypter::class);
    $ciphertext = $encrypter->encryptString('synthetic shared setting');
    $keyId = substr(hash_hmac('sha256', 'qiick-settings-key-id', $encrypter->getKey()), 0, 16);
    $rows = array_map(fn (ScopeRef $scope): array => settingsArchiveRow([
        'scope' => $scope->scope, 'scope_id' => $scope->id, 'organisation_id' => $scope->organisationId,
        'key' => 'token', 'value' => $ciphertext, 'encryption' => 'v2:aes-256-cbc:'.$keyId,
    ]), [$first, $other]);
    $file = settingsArchiveFile(['version' => 2, 'settings' => $rows]);

    try {
        $this->artisan('settings:import', ['file' => $file])->assertSuccessful();
        $this->artisan('settings:verify')->expectsOutputToContain('2 settings secrets use legacy encryption without row binding.')->assertFailed();
        expect($settings->secret('token', $first)?->reveal())->toBe('synthetic shared setting')
            ->and($settings->secret('token', $other)?->reveal())->toBe('synthetic shared setting');

        $this->artisan('settings:reencrypt', ['--dry-run' => true])->expectsOutput('2 settings rows need re-encryption.')->assertSuccessful();
        expect(DB::table('settings')->where('encryption', 'v2:aes-256-cbc:'.$keyId)->count())->toBe(2);
        $this->artisan('settings:reencrypt')->expectsOutput('Re-encrypted 2 settings rows.')->assertSuccessful();
        $this->artisan('settings:verify')->assertSuccessful();
        expect($settings->secret('token', $first)?->reveal())->toBe('synthetic shared setting')
            ->and($settings->secret('token', $other)?->reveal())->toBe('synthetic shared setting')
            ->and(DB::table('settings')->where('encryption', 'v3:aes-256-cbc:'.$keyId)->count())->toBe(2);
    } finally {
        unlink($file);
    }
});

it('accepts the highest stored value version the column allows', function (): void {
    $file = settingsArchiveFile(['version' => 2, 'settings' => [
        settingsArchiveRow(['key' => 'layout', 'value' => [], 'value_version' => 32767]),
    ]]);

    try {
        $this->artisan('settings:import', ['file' => $file, '--dry-run' => true])
            ->expectsOutput('Validated 1 settings rows.')
            ->assertSuccessful();
    } finally {
        unlink($file);
    }
});

it('accepts a UTF-8 BOM on import', function (): void {
    $file = settingsArchiveFile("\xEF\xBB\xBF".json_encode(['version' => 2, 'settings' => [
        settingsArchiveRow(['key' => 'layout', 'value' => []]),
    ]], JSON_THROW_ON_ERROR));

    try {
        $this->artisan('settings:import', ['file' => $file, '--dry-run' => true])
            ->expectsOutput('Validated 1 settings rows.')
            ->assertSuccessful();
    } finally {
        unlink($file);
    }
});

it('validates a dry run and refuses to overwrite an existing settings table', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'already present']);
    $file = settingsArchiveFile(['version' => 2, 'settings' => [settingsArchiveRow()]]);

    try {
        $this->artisan('settings:import', ['file' => $file, '--dry-run' => true])
            ->expectsOutput('Validated 1 settings rows.')
            ->assertSuccessful();

        $this->artisan('settings:import', ['file' => $file])
            ->expectsOutput('Settings import requires an empty settings table.')
            ->assertExitCode(1);
        expect($settings->string('name'))->toBe('already present')
            ->and($settings->revision('app'))->toBe(1)
            ->and(DB::table('settings')->count())->toBe(1);
    } finally {
        unlink($file);
    }
});

it('writes the full backup document even in quiet mode', function (): void {
    app(SettingsContract::class)->set(['name' => 'stored value']);
    $output = new BufferedOutput;

    expect(Artisan::call('settings:export', ['--quiet' => true], $output))->toBe(0);
    $json = $output->fetch();
    expect($json)->toEndWith("]}\n");
    $document = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($document['version'])->toBe(2)
        ->and($document['settings'][0]['value'])->toBe('stored value');
});

it('diagnoses the first orphaned row without printing its key, scope identity or contents', function (): void {
    app(SettingsContract::class)->set(['name' => 'kept']);
    $rowId = DB::table('settings')->insertGetId([
        'scope' => 'user', 'scope_id' => 'synthetic-private-id', 'group' => 'app',
        'key' => 'synthetic-retired-key', 'value' => '"synthetic plaintext"',
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    $this->artisan('settings:export')
        ->expectsOutput("Cannot export settings row {$rowId} because its key is no longer declared.")
        ->doesntExpectOutputToContain('synthetic')
        ->assertExitCode(1);
});

it('validates every archived row before writing', function (array $changes): void {
    $file = settingsArchiveFile(['version' => 2, 'settings' => [
        settingsArchiveRow(),
        settingsArchiveRow(array_replace(['key' => 'token', 'value' => null], $changes)),
    ]]);

    try {
        $this->artisan('settings:import', ['file' => $file])
            ->expectsOutput('The settings archive is invalid or incompatible.')
            ->doesntExpectOutputToContain('synthetic')
            ->assertExitCode(1);

        expect(DB::table('settings')->count())->toBe(0);
    } finally {
        unlink($file);
    }
})->with([
    'undeclared key' => [['key' => 'synthetic unknown']],
    'duplicate key' => [['key' => 'name']],
    'plaintext secret' => [['value' => 'synthetic plaintext']],
    'unreadable secret' => [['encryption' => 'laravel-v1', 'value' => 'synthetic invalid']],
    'invalid scope ID' => [['scope_id' => 10]],
    'legacy user ID' => [['scope' => 'user', 'scope_id' => '4711']],
    'invalid scope name' => [['scope' => false]],
    'wrong declared value type' => [['key' => 'ratio', 'group' => 'display', 'value' => '2.5']],
    'invalid group' => [['group' => false]],
    'invalid key' => [['key' => false]],
    'invalid encryption' => [['encryption' => false]],
    'invalid revision type' => [['revision' => '11']],
    'zero revision' => [['revision' => 0]],
    'overflowed revision' => [['revision' => 2147483648]],
    'invalid timestamp type' => [['updated_at' => 10]],
    'invalid timestamp' => [['created_at' => '2026-02-31 12:00:00']],
    'unparseable timestamp' => [['created_at' => 'wednesday morning']],
    'timestamp with a null byte' => [['created_at' => "2026-11-25 11:00:00\0"]],
    'unexpected ID' => [['id' => 10]],
    'invalid organisation type' => [['organisation_id' => 7]],
    'zero value version' => [['value_version' => 0]],
    'value version above the column' => [['value_version' => 32768]],
    'value version as a string' => [['value_version' => '1']],
]);

it('rejects malformed files and unsupported archive formats', function (mixed $document): void {
    $file = settingsArchiveFile($document);

    try {
        $this->artisan('settings:import', ['file' => $file, '--dry-run' => true])
            ->expectsOutput('The settings archive is invalid or incompatible.')
            ->assertExitCode(1);
    } finally {
        unlink($file);
    }
})->with([
    'malformed JSON' => ['{'],
    'nonobject document' => [[1, []]],
    'version-1 row with version-2 fields' => [['version' => 1, 'settings' => [settingsArchiveRow()]]],
    'version-1 row with a value version' => [['version' => 1, 'settings' => [array_diff_key(settingsArchiveRow(), ['organisation_id' => true])]]],
    'version-1 row with an organisation' => [['version' => 1, 'settings' => [array_diff_key(settingsArchiveRow(), ['value_version' => true])]]],
    'version-1 row that is not an object' => [['version' => 1, 'settings' => [false]]],
    'unknown version' => [['version' => 3, 'settings' => []]],
    'invalid rows' => [['version' => 2, 'settings' => false]],
    'nonobject row' => [['version' => 2, 'settings' => [false]]],
    'missing field' => [['version' => 2, 'settings' => [['scope' => 'instance']]]],
]);

it('refuses transfer until ciphertext has been moved off a previous key', function (): void {
    app(SettingsContract::class)->set(['token' => 'synthetic old key value']);
    expect(Artisan::call('settings:export'))->toBe(0);
    $file = settingsArchiveFile(Artisan::output());
    $previousKey = config('app.key');
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => [$previousKey]]);
    app()->forgetInstance('encrypter');

    try {
        $this->artisan('settings:export')
            ->expectsOutput('Could not export the settings store.')
            ->expectsOutputToContain('settings:reencrypt before the export')
            ->doesntExpectOutputToContain('synthetic')
            ->assertExitCode(1);
        DB::table('settings')->delete();
        $this->artisan('settings:import', ['file' => $file])
            ->expectsOutput('The settings archive is invalid or incompatible.')
            ->doesntExpectOutputToContain('synthetic')
            ->assertExitCode(1);
        expect(DB::table('settings')->count())->toBe(0);
    } finally {
        unlink($file);
    }
});

it('transfers the stored scope string through the configured scope ID column', function (): void {
    $file = settingsArchiveFile(['version' => 2, 'settings' => [settingsArchiveRow(['scope' => 'user', 'scope_id' => 'e8c6c069-4527-41da-9483-c65bbdad5d6b'])]]);
    Schema::table('settings', fn ($table) => $table->renameColumn('scope_id', 'scope_ref'));
    config(['settings.migrations.load' => false, 'settings.columns.scope_id' => 'scope_ref']);

    try {
        $this->artisan('settings:import', ['file' => $file])->assertSuccessful();
        expect(DB::table('settings')->value('scope_ref'))->toBe('e8c6c069-4527-41da-9483-c65bbdad5d6b')
            ->and(app(SettingsContract::class)->string('name', ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b')))->toBe('from archive');

        expect(Artisan::call('settings:export'))->toBe(0);
        $archive = json_decode(Artisan::output(), flags: JSON_THROW_ON_ERROR);
        expect($archive->settings[0]->scope_id)->toBe('e8c6c069-4527-41da-9483-c65bbdad5d6b');
    } finally {
        unlink($file);
    }
});

it('restores a row whose archive predates the non-null timestamps with the restore time', function (): void {
    $file = settingsArchiveFile(['version' => 2, 'settings' => [settingsArchiveRow()]]);
    $previousTimezone = date_default_timezone_get();
    config(['app.timezone' => 'Asia/Tokyo']);
    date_default_timezone_set('Asia/Tokyo');
    Date::setTestNow('2026-12-01 19:00:00 Asia/Tokyo');

    try {
        $this->artisan('settings:import', ['file' => $file])->assertSuccessful();
        $row = DB::table('settings')->first();
        expect($row->created_at)->toBe('2026-12-01 10:00:00')
            ->and($row->updated_at)->toBe('2026-12-01 10:00:00');
    } finally {
        Date::setTestNow();
        date_default_timezone_set($previousTimezone);
        unlink($file);
    }
});

it('keeps a beta database\'s null stamps as null in the archive, so a restore fills them', function (): void {
    Schema::table('settings', function ($table): void {
        $table->dateTime('created_at')->nullable()->change();
        $table->dateTime('updated_at')->nullable()->change();
    });
    app(SettingsContract::class)->set(['name' => 'beta']);
    DB::table('settings')->where('key', 'name')->update(['created_at' => null, 'updated_at' => '2026-11-25 11:00:00']);

    expect(Artisan::call('settings:export'))->toBe(0);
    $row = json_decode(Artisan::output(), flags: JSON_THROW_ON_ERROR)->settings[0];

    expect($row->created_at)->toBeNull()
        ->and($row->updated_at)->toBe('2026-11-25 11:00:00');
});

it('requires a readable archive file', function (): void {
    $this->artisan('settings:import', ['file' => sys_get_temp_dir()])
        ->expectsOutput('The settings archive is invalid or incompatible.')
        ->assertExitCode(1);
});

it('names an unreadable archive file before trying to decode it', function (): void {
    $file = settingsArchiveFile(['version' => 2, 'settings' => []]);
    chmod($file, 0000);

    try {
        if (is_readable($file)) {
            // root, and some container filesystems, read a file whatever its mode.
            $this->markTestSkipped('This process can read a file without read permission.');
        }

        expect(fn () => app(SettingsArchive::class)->restore($file, true))
            ->toThrow(InvalidArgumentException::class, 'The settings archive file is unreadable.');
    } finally {
        chmod($file, 0600);
        unlink($file);
    }
});

it('does not resolve an encrypter while validating a plaintext archive', function (): void {
    config(['app.cipher' => null]);
    $file = settingsArchiveFile(['version' => 2, 'settings' => [settingsArchiveRow()]]);

    try {
        $this->artisan('settings:import', ['file' => $file, '--dry-run' => true])
            ->expectsOutput('Validated 1 settings rows.')
            ->assertSuccessful();
    } finally {
        unlink($file);
    }
});

it('rolls back all inserted rows if a later chunk fails', function (): void {
    $rows = array_map(
        fn (int $id): array => settingsArchiveRow(['scope' => 'user', 'scope_id' => sprintf('a6b5c4d3-e2f1-4a0b-9c8d-%012d', $id)]),
        range(1, 51),
    );
    $file = settingsArchiveFile(['version' => 2, 'settings' => $rows]);
    $bindingCounts = [];
    DB::listen(function (QueryExecuted $query) use (&$bindingCounts): void {
        if (str_starts_with($query->sql, 'insert into ') && str_contains($query->sql, 'settings')) {
            $bindingCounts[] = count($query->bindings);

            if (count($bindingCounts) === 2) {
                throw new RuntimeException('Synthetic storage error.');
            }
        }
    });

    try {
        $this->artisan('settings:import', ['file' => $file])
            ->expectsOutput('Could not import the settings store.')
            ->doesntExpectOutputToContain('Synthetic')
            ->assertExitCode(1);
        expect($bindingCounts)->toBe([600, 12])->and(DB::table('settings')->count())->toBe(0);
    } finally {
        unlink($file);
    }
});

it('recreates every write lock before restoring an archive', function (): void {
    $file = settingsArchiveFile(['version' => 2, 'settings' => [settingsArchiveRow()]]);
    DB::table('settings_write_locks')->where('id', 63)->delete();

    try {
        $this->artisan('settings:import', ['file' => $file])
            ->expectsOutput('Imported 1 settings rows.')
            ->assertSuccessful();
        expect(DB::table('settings_write_locks')->orderBy('id')->pluck('id')->all())->toBe(range(0, 63))
            ->and(DB::table('settings')->count())->toBe(1);
    } finally {
        unlink($file);
    }
});

it('invalidates empty group snapshots for every imported scope after commit', function (): void {
    $file = settingsArchiveFile(['version' => 2, 'settings' => [
        settingsArchiveRow(['revision' => 2147483647]),
        settingsArchiveRow(['scope' => 'project', 'value' => 'project value']),
        settingsArchiveRow(['group' => 'display', 'key' => 'ratio', 'value' => 2.5]),
    ]]);
    $settings = app(SettingsContract::class);
    $project = ScopeRef::of('project', '');
    expect($settings->string('name'))->toBe('fallback')
        ->and($settings->string('name', $project))->toBe('fallback')
        ->and($settings->float('ratio'))->toBeNull();

    try {
        $this->artisan('settings:import', ['file' => $file])->assertSuccessful();
        expect($settings->string('name'))->toBe('from archive')
            ->and($settings->string('name', $project))->toBe('project value')
            ->and($settings->float('ratio'))->toBe(2.5)
            ->and($settings->revision('app'))->toBe(2147483647);
    } finally {
        unlink($file);
    }
});

it('keeps archive values out of validation exception traces even when PHP records arguments', function (string $failure): void {
    $previousIgnoreArgs = ini_set('zend.exception_ignore_args', '0');
    $ciphertext = encrypt('synthetic archive secret', false);
    $rows = [
        settingsArchiveRow(['value' => 'synthetic public value']),
        settingsArchiveRow(['key' => 'token', 'value' => $ciphertext, 'encryption' => 'laravel-v1']),
        match ($failure) {
            'row shape' => 'not an object',
            'transfer verification' => settingsArchiveRow(['key' => 'undeclared']),
            'revision', 'malformed JSON' => settingsArchiveRow(['revision' => 0]),
        },
    ];
    $document = ['version' => 2, 'settings' => $rows];
    $file = settingsArchiveFile($failure === 'malformed JSON' ? json_encode($document, JSON_THROW_ON_ERROR).',' : $document);

    try {
        app(SettingsArchive::class)->restore($file, true);
        $this->fail('The archive should not validate.');
    } catch (InvalidArgumentException $exception) {
        $trace = settingsTraceArguments($exception->getTrace()).$exception->getTraceAsString();

        expect($trace)->not->toContain('synthetic public value')
            ->and($trace)->not->toContain($ciphertext)
            ->and($trace)->not->toContain('synthetic archive secret');
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previousIgnoreArgs);
        unlink($file);
    }
})->with(['row shape', 'transfer verification', 'revision', 'malformed JSON']);

it('restores a version-1 archive outside any organisation at value version 1', function (): void {
    $row = settingsArchiveRow(['scope' => 'user', 'scope_id' => 'e8c6c069-4527-41da-9483-c65bbdad5d6b']);
    unset($row['organisation_id'], $row['value_version']);
    $file = settingsArchiveFile(['version' => 1, 'settings' => [$row]]);

    try {
        $this->artisan('settings:import', ['file' => $file])->assertSuccessful();
    } finally {
        unlink($file);
    }

    $stored = DB::table('settings')->first();
    expect($stored->organisation_id)->toBeNull()
        ->and((int) $stored->value_version)->toBe(1)
        ->and(app(SettingsContract::class)->string('name', ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b')))->toBe('from archive');
});

it('restores the same key in two organisations', function (): void {
    $file = settingsArchiveFile(['version' => 2, 'settings' => [
        settingsArchiveRow(['scope' => 'user', 'scope_id' => 'e8c6c069-4527-41da-9483-c65bbdad5d6b', 'organisation_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']),
        settingsArchiveRow(['scope' => 'user', 'scope_id' => 'e8c6c069-4527-41da-9483-c65bbdad5d6b', 'organisation_id' => 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff']),
    ]]);

    try {
        $this->artisan('settings:import', ['file' => $file])->assertSuccessful();
    } finally {
        unlink($file);
    }

    expect(DB::table('settings')->orderBy('id')->pluck('organisation_id')->all())->toBe(['aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee', 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff']);
});

it('keeps JSON integers beyond PHP_INT_MAX exact through verification and the archive', function (): void {
    app()->instance('archive-json-schema', new ArraySettingsSchema([
        Definition::json('payload'),
    ]));
    app()->tag('archive-json-schema', SettingsSchemaContract::class);
    $digits = '9223372036854775809';
    DB::table('settings')->insert([
        'scope' => 'instance',
        'group' => 'app',
        'key' => 'payload',
        'value' => '{"count":'.$digits.'}',
        'metadata' => $digits,
        'created_at' => '2026-12-01 00:00:00',
        'updated_at' => '2026-12-01 00:00:00',
    ]);
    $row = Setting::query()->where('key', 'payload')->first();
    $decoded = app(SettingsVerification::class)->json($row, 'value');

    expect($decoded->count)->toBe($digits)
        ->and(app(SettingsVerification::class)->json($row, 'metadata'))->toBe($digits);

    $this->artisan('settings:verify')->assertSuccessful();
    expect(Artisan::call('settings:export'))->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain($digits)
        ->and($output)->not->toContain('9.223372036854776e+18')
        ->and($output)->not->toContain('"'.$digits.'"');

    DB::table('settings')->delete();
    $file = settingsArchiveFile($output);

    try {
        $this->artisan('settings:import', ['file' => $file])->assertSuccessful();
        $restored = DB::table('settings')->where('key', 'payload')->first();
        expect($restored->value)->toBe('{"count":'.$digits.'}')
            ->and($restored->metadata)->toBe($digits);
    } finally {
        unlink($file);
    }
})->skip(
    fn (): bool => DB::connection()->getDriverName() !== 'sqlite',
    'Only SQLite stores these numbers verbatim in a JSON column.',
);

it('exports and imports a store far larger than the memory it uses', function (): void {
    $rowCount = 4000;
    $value = json_encode(str_repeat('v', 5000), JSON_THROW_ON_ERROR);

    foreach (array_chunk(range(1, $rowCount), 100) as $numbers) {
        DB::table('settings')->insert(array_map(static fn (int $number): array => [
            'scope' => 'user', 'scope_id' => sprintf('a6b5c4d3-e2f1-4a0b-9c8d-%012d', $number), 'group' => 'app', 'key' => 'name',
            'value' => $value, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ], $numbers));
    }

    $before = DB::table('settings')->orderBy('id')->pluck('scope_id')->all();
    $file = settingsArchiveFile('');
    $archive = app(SettingsArchive::class);
    $peakOf = static function (Closure $run): int {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $usage = memory_get_usage();
        $run();

        return memory_get_peak_usage() - $usage;
    };

    try {
        $exportPeak = $peakOf(function () use ($archive, $file): void {
            $stream = fopen($file, 'wb');
            $archive->export(static fn (string $json) => fwrite($stream, $json));
            fclose($stream);
        });
        $verifyPeak = $peakOf(fn () => app(SettingsVerification::class)->inspect(fn () => null));
        DB::table('settings')->delete();
        $importPeak = $peakOf(fn () => expect($archive->restore($file, false))->toBe($rowCount));

        expect(filesize($file))->toBeGreaterThan(20_000_000)
            ->and(max($exportPeak, $verifyPeak, $importPeak))->toBeLessThan(10_000_000)
            ->and(DB::table('settings')->orderBy('id')->pluck('scope_id')->all())->toBe($before);
    } finally {
        unlink($file);
    }
});

it('exports one committed state while another connection writes', function (): void {
    // More rows than one read holds, so the export needs several queries.
    DB::table('settings')->insert(array_map(static fn (int $number): array => [
        'scope' => 'user', 'scope_id' => sprintf('a6b5c4d3-e2f1-4a0b-9c8d-%012d', $number), 'group' => 'app', 'key' => 'name',
        'value' => '"before"', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ], range(1, 450)));
    config(['database.connections.other_writer' => DB::connection()->getConfig()]);
    $json = '';

    app(SettingsArchive::class)->export(function (string $piece) use (&$json): void {
        if ($json === '') {
            DB::connection('other_writer')->table('settings')->update(['value' => '"after"']);
        }

        $json .= $piece;
    });
    DB::purge('other_writer');

    expect(array_count_values(array_column(json_decode($json, true, flags: JSON_THROW_ON_ERROR)['settings'], 'value')))->toBe(['before' => 450])
        ->and(DB::transactionLevel())->toBe(0);
})->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'Another connection needs a server database.');

it('writes nothing when a later row cannot be exported', function (): void {
    app(SettingsContract::class)->set(['name' => 'kept']);
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token', 'value' => '"plaintext"',
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
    $pieces = [];

    expect(function () use (&$pieces): void {
        app(SettingsArchive::class)->export(function (string $piece) use (&$pieces): void {
            $pieces[] = $piece;
        });
    })->toThrow(InvalidArgumentException::class)
        ->and($pieces)->toBe([]);
});

it('exports an empty store as an importable archive', function (): void {
    expect(Artisan::call('settings:export'))->toBe(0)
        ->and(Artisan::output())->toBe('{"version":2,"settings":[]}'."\n");
});

it('refuses a duplicate setting anywhere in the archive', function (): void {
    $file = settingsArchiveFile(['version' => 2, 'settings' => [
        settingsArchiveRow(), settingsArchiveRow(['key' => 'layout', 'value' => []]), settingsArchiveRow(['value' => 'again']),
    ]]);

    try {
        expect(fn () => app(SettingsArchive::class)->restore($file, true))
            ->toThrow(InvalidArgumentException::class, 'The settings archive contains a duplicate setting.');
    } finally {
        unlink($file);
    }
});
