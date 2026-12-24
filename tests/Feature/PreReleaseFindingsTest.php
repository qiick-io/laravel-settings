<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Actions\DeleteOrganisationSettingsAction;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Laravel\SettingsServiceProvider;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\SettingTypeMismatchException;
use Qiick\Settings\Testing\ArraySettingsSchema;

uses(DatabaseMigrations::class);

/*
 * Regression tests for problems found while testing the 1.0 release candidate. The tests for the group
 * revision are in SettingsGroupRevisionTest and DeleteOrganisationSettingsTest.
 */

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
    app()->instance('pre-release-findings-schema', new ArraySettingsSchema([
        Definition::string('theme')->in('ui')->scopes('instance', 'organisation', 'user')->default('light'),
        Definition::json('tree')->in('ui'),
        Definition::json('shape')->in('shapes')->version(2, static fn (array $value): array => $value),
        Definition::string('plain')->in('shapes')->default('fallback'),
    ]));
    app()->tag('pre-release-findings-schema', SettingsSchemaContract::class);
});

it('counts a row its upcaster cannot read as invalid instead of aborting verification', function (): void {
    app(SettingsContract::class)->set(['plain' => 'stored']);
    DB::table('settings')->insert([
        'scope' => 'instance', 'scope_id' => '', 'group' => 'shapes', 'key' => 'shape', 'value' => '"a string"',
        'value_version' => 1, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    $this->artisan('settings:verify')
        ->expectsOutput('1 settings rows failed verification.')
        ->assertFailed();
});

it('reads the declared default when an upcaster cannot read the stored row', function (): void {
    app(SettingsContract::class)->set(['plain' => 'stored']);
    DB::table('settings')->insert([
        'scope' => 'instance', 'scope_id' => '', 'group' => 'shapes', 'key' => 'shape', 'value' => '"a string"',
        'value_version' => 1, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
    app()->forgetScopedInstances();

    // One unreadable row must not take the rest of the group down with it.
    expect(app(SettingsContract::class)->all('shapes'))->toBe(['shape' => null, 'plain' => 'stored']);
});

it('reports a JSON value the database refuses as an invalid argument', function (): void {
    $tree = [];
    $branch = &$tree;

    for ($depth = 0; $depth < 120; $depth++) {
        $branch['child'] = [];
        $branch = &$branch['child'];
    }

    // MySQL refuses more than 100 levels and MariaDB refuses 32, so every engine has the smallest limit.
    expect(fn () => app(SettingsContract::class)->set(['tree' => $tree]))
        ->toThrow(InvalidArgumentException::class, 'Setting tree cannot be encoded as JSON or is nested deeper than 31 levels.');
});

it('stores a JSON value at the depth limit on every engine and refuses the next level', function (): void {
    $nested = static fn (int $levels): array => json_decode(str_repeat('[', $levels).'1'.str_repeat(']', $levels), true);
    $settings = app(SettingsContract::class);
    $settings->set(['tree' => $nested(31)]);

    expect($settings->array('tree'))->toBe($nested(31))
        ->and(fn () => $settings->set(['tree' => $nested(32)]))->toThrow(InvalidArgumentException::class);
});

it('rejects a published config section that is not an array', function (string $section): void {
    config(["settings.{$section}" => 'not-an-array']);

    $this->artisan('settings:check')->expectsOutput("settings.{$section} must be an array.")->assertFailed();

    config(["settings.{$section}" => null]);
    expect(fn () => app()->call([new SettingsServiceProvider(app()), 'boot']))
        ->toThrow(InvalidArgumentException::class, "settings.{$section} must be an array.");
})->with(['encryption', 'migrations', 'columns']);

it('names the exception of a failing upcaster without its message', function (): void {
    $definition = Definition::json('shape')->version(2, static fn (mixed $value): mixed => throw new LogicException('synthetic stored value'));

    expect(fn () => $definition->upcast(['synthetic stored value'], 1))->toThrow(function (SettingTypeMismatchException $exception): void {
        expect($exception->getMessage())->toBe('The upcaster of setting shape failed with LogicException.')
            ->and($exception->getPrevious())->toBeNull();
    });
});

it('fails the deploy check without a usable APP_KEY only when a secret is declared', function (?string $key): void {
    config(['app.key' => $key]);
    app()->forgetInstance('encrypter');
    $this->artisan('settings:check')->assertSuccessful();

    app()->instance('secret-schema', new ArraySettingsSchema([Definition::string('token')->secret()]));
    app()->tag('secret-schema', SettingsSchemaContract::class);
    app()->forgetScopedInstances();

    $this->artisan('settings:check')
        ->expectsOutput('APP_KEY is missing or does not fit app.cipher, but the settings schema declares secrets.')
        ->assertFailed();
})->with(['missing' => [null], 'wrong length' => ['base64:'.base64_encode('short')]]);

it('turns only an InnoDB lock wait timeout into a retry message', function (int $driverCode, string $exceptionClass, string $message): void {
    $attempts = 0;
    DB::listen(function (QueryExecuted $query) use (&$attempts, $driverCode): void {
        // The teardown drops the table and must not fail.
        if (str_contains($query->sql, 'settings_write_locks') && ! str_starts_with($query->sql, 'drop')) {
            $attempts++;
            $failure = new PDOException('Synthetic driver error');
            $failure->errorInfo = ['HY000', $driverCode, 'Synthetic driver error'];

            throw new QueryException('settings', $query->sql, $query->bindings, $failure);
        }
    });

    expect(fn () => app(SettingsContract::class)->set(['theme' => 'dark']))->toThrow($exceptionClass, $message)
        ->and($attempts)->toBe(1);
})->with([
    'lock wait timeout' => [1205, RuntimeException::class, 'Another transaction holds the settings write lock. Try the write again.'],
    'another error' => [1064, QueryException::class, 'Synthetic driver error'],
]);

it('waits for a locked group only once and says that the write can be retried', function (): void {
    config(['database.connections.lock_holder' => DB::connection()->getConfig()]);
    $holder = DB::connection('lock_holder');
    $holder->beginTransaction();
    $holder->table('settings_write_locks')->lockForUpdate()->get();
    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
    $startedAt = hrtime(true);

    try {
        expect(fn () => app(SettingsContract::class)->set(['theme' => 'dark']))->toThrow(function (RuntimeException $exception): void {
            expect($exception->getMessage())->toBe('Another transaction holds the settings write lock. Try the write again.')
                ->and($exception->getPrevious())->toBeInstanceOf(QueryException::class);
        });
        expect((hrtime(true) - $startedAt) / 1e9)->toBeLessThan(2.5)
            ->and(DB::transactionLevel())->toBe(0);
    } finally {
        $holder->rollBack();
        DB::purge('lock_holder');
    }
})->skip(fn (): bool => ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'The lock wait timeout is specific to InnoDB.');

it('deletes organisation settings while a writer commits at REPEATABLE READ', function (): void {
    $organisationId = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    app(SettingsContract::class)->set(['theme' => 'dark'], ScopeRef::organisation($organisationId));
    [$parentSocket, $childSocket] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    // A child must never inherit the parent's open database connection.
    DB::disconnect();
    $processId = pcntl_fork();

    if ($processId === 0) {
        DB::purge();
        DB::transaction(static function () use ($childSocket): void {
            // The last bucket: the deletion reaches it long after its first statement.
            DB::table('settings_write_locks')->where('id', 63)->update(['id' => 63]);
            fwrite($childSocket, "locked\n");
            usleep(500_000);
        });
        exit(0);
    }

    try {
        expect(fgets($parentSocket))->toBe("locked\n");
        DB::statement('SET SESSION CHARACTERISTICS AS TRANSACTION ISOLATION LEVEL REPEATABLE READ');

        expect(app(DeleteOrganisationSettingsAction::class)->execute($organisationId))->toBe(1);
    } finally {
        pcntl_waitpid($processId, $status);
        DB::purge();
    }
})->skip(fn (): bool => DB::getDriverName() !== 'pgsql', 'Only PostgreSQL refuses to update a row newer than the snapshot.');
