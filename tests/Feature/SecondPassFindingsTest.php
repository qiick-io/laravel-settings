<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Erasure\SettingsEraser;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Testing\ArraySettingsSchema;

uses(DatabaseMigrations::class);

/*
 * Regression tests for problems found in the second test pass on the 1.0 release candidate (after rc.6).
 */

beforeEach(function (): void {
    app()->instance('second-pass-schema', new ArraySettingsSchema([
        Definition::string('theme')->in('ui')->scopes('instance', 'user', 'organisation')->default('light'),
        Definition::string('sidebar')->in('layout')->scopes('instance', 'user'),
        Definition::string('token')->scopes('user')->secret(),
        Definition::json('tree')->in('trees'),
    ]));
    app()->tag('second-pass-schema', SettingsSchemaContract::class);
});

it('writes a user setting when an erasure committed after the caller transaction took its InnoDB snapshot', function (): void {
    $userId = '0193bbbb-0000-7000-8000-000000000001';
    $user = ScopeRef::of('user', $userId);
    $settings = app(SettingsContract::class);
    $settings->set(['theme' => 'dark'], $user);
    $default = DB::getDefaultConnection();
    config(['database.connections.other_process' => config("database.connections.{$default}")]);

    DB::transaction(function () use ($settings, $user, $userId, $default): void {
        // Any read fixes the snapshot of this transaction: it still shows the group's revision row.
        expect($settings->string('theme', $user))->toBe('dark');

        // Another process erases the user and commits.
        DB::setDefaultConnection('other_process');
        app(SettingsEraser::class)->erase('1', $userId, SettingsEraser::DELETE);
        DB::setDefaultConnection($default);

        $settings->set(['theme' => 'light'], $user);
    });
    DB::purge('other_process');

    expect($settings->string('theme', $user))->toBe('light');
})->skip(fn (): bool => ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'The snapshot read is specific to InnoDB.');

it('restores the revision row when it disappears between the check and the lock', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['theme' => 'dark']);
    $isDeleted = false;

    // The check still sees the row, as an older InnoDB snapshot does after an erasure committed.
    DB::listen(function (QueryExecuted $query) use (&$isDeleted): void {
        if (! $isDeleted && str_contains($query->sql, 'exists') && str_contains($query->sql, 'settings_group_revisions')) {
            $isDeleted = true;
            DB::table('settings_group_revisions')->delete();
        }
    });
    $settings->set(['theme' => 'light']);

    expect($isDeleted)->toBeTrue()
        ->and($settings->string('theme'))->toBe('light')
        ->and((int) DB::table('settings_group_revisions')->value('revision'))->toBe(2);
});

it('creates a missing revision row before it locks it and inserts nothing for an existing one', function (): void {
    $settings = app(SettingsContract::class);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        if (str_contains($query->sql, 'settings_group_revisions')) {
            $statements[] = strtok($query->sql, ' ');
        }
    });

    // A locking read of a missing row takes a gap lock on InnoDB, and two first writers then deadlock.
    $settings->set(['theme' => 'dark']);
    expect($statements)->toBe(['select', 'insert', 'select', 'update']);

    $statements = [];
    $settings->set(['theme' => 'light']);
    expect($statements)->toBe(['select', 'select', 'update']);
});

it('drops memo entries that expired instead of holding them for the life of the instance', function (): void {
    $userId = '0193bbbb-0000-7000-8000-000000000002';
    $settings = app(SettingsContract::class);
    $settings->set(['theme' => 'dark'], ScopeRef::of('user', $userId));
    $settings->string('theme', ScopeRef::of('user', $userId));
    expect(app(SettingsGroupMemo::class)->countScope('user', $userId))->toBe(1);

    Date::setTestNow(Date::now()->addSeconds(6));
    $settings->string('theme');

    // A daemon that reads many owners would otherwise keep every one of them.
    expect(app(SettingsGroupMemo::class)->countScope('user', $userId))->toBe(0);
});

it('keeps fresh memo entries when it drops the expired ones', function (): void {
    $first = ScopeRef::of('user', '0193bbbb-0000-7000-8000-000000000003');
    $second = ScopeRef::of('user', '0193bbbb-0000-7000-8000-000000000004');
    $memo = app(SettingsGroupMemo::class);
    $settings = app(SettingsContract::class);
    $settings->set(['theme' => 'dark', 'sidebar' => 'wide'], $first);
    $settings->set(['theme' => 'dark'], $second);
    Date::setTestNow('2026-12-25 10:00:00');
    $settings->string('theme', $first);
    Date::setTestNow('2026-12-25 10:00:03');
    $settings->string('sidebar', $first);
    $settings->string('theme', $second);

    Date::setTestNow('2026-12-25 10:00:05');
    $settings->string('theme');

    expect($memo->countScope('user', $first->id))->toBe(1)
        ->and($memo->countScope('user', $second->id))->toBe(1);

    // The memo is swept at most once per lifetime, so entries that expire in between wait for the next sweep.
    Date::setTestNow('2026-12-25 10:00:09');
    $settings->string('sidebar');
    expect($memo->countScope('user', $second->id))->toBe(1);

    Date::setTestNow('2026-12-25 10:00:10');
    $settings->string('theme');
    expect($memo->countScope('user', $first->id))->toBe(0)
        ->and($memo->countScope('user', $second->id))->toBe(0);
});

it('does not bring back the revision row of an owner erased while secrets are re-encrypted', function (): void {
    $userId = '0193bbbb-0000-7000-8000-000000000005';
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
    app(SettingsContract::class)->set(['token' => 'synthetic secret'], ScopeRef::of('user', $userId));
    $isErased = false;

    // The erasure lands after the command listed the row and before it locks the group.
    DB::connection()->beforeStartingTransaction(function () use (&$isErased, $userId): void {
        if (! $isErased) {
            $isErased = true;
            app(SettingsEraser::class)->erase('1', $userId, SettingsEraser::DELETE);
        }
    });

    $this->artisan('settings:reencrypt')->assertSuccessful();

    expect($isErased)->toBeTrue()
        ->and(DB::table('settings')->count())->toBe(0)
        ->and(DB::table('settings_group_revisions')->count())->toBe(0);
});

it('removes only the revision rows an erasure by an older release left, with the documented statement', function (): void {
    $erasedId = '0193bbbb-0000-7000-8000-000000000006';
    $keptId = '0193bbbb-0000-7000-8000-000000000007';
    $organisationId = '0193cccc-0000-7000-8000-000000000001';
    $settings = app(SettingsContract::class);
    $settings->set(['theme' => 'dark']);
    $scopes = [
        ScopeRef::of('user', $keptId), ScopeRef::of('user', $keptId, $organisationId), ScopeRef::organisation($organisationId),
        ScopeRef::of('user', $erasedId), ScopeRef::of('user', $erasedId, $organisationId),
    ];

    foreach ($scopes as $scope) {
        $settings->set(['theme' => 'dark'], $scope);
    }

    // 1.0.0-rc.5 deletes the settings and does not know the revisions table.
    DB::table('settings')->where('scope_id', $erasedId)->delete();
    // An organisation's own group keeps its revision after the organisation is deleted.
    DB::table('settings')->where('scope', 'organisation')->delete();
    $statement = Str::match('/```sql\n(DELETE FROM settings_group_revisions.*?);\n```/s', (string) file_get_contents(dirname(__DIR__, 2).'/UPGRADING.md'));
    $isMySql = in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);

    expect(DB::delete($isMySql ? str_replace('"', '`', $statement) : $statement))->toBe(2)
        ->and(DB::table('settings_group_revisions')->where('scope_id', $erasedId)->exists())->toBeFalse()
        ->and(DB::table('settings_group_revisions')->count())->toBe(4);
});

it('reads a blank environment value as the default', function (string $option, bool $default): void {
    config(["settings.{$option}" => '']);
    $config = app(SettingsConfig::class);
    $config->validateStorageOptions();

    expect($option === 'migrations.load' ? $config->shouldLoadMigrations() : $config->shouldAcceptLegacySecrets())->toBe($default);
})->with([
    'SETTINGS_MIGRATIONS_LOAD' => ['migrations.load', true],
    'SETTINGS_ACCEPT_LEGACY_SECRETS' => ['encryption.accept_legacy', false],
]);

it('imports the archive it exported for a stored value nested 511 levels', function (): void {
    DB::table('settings')->insert([
        'scope' => 'instance', 'scope_id' => '', 'group' => 'trees', 'key' => 'tree',
        'value' => str_repeat('[', 511).str_repeat(']', 511), 'revision' => 1,
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
    $file = tempnam(sys_get_temp_dir(), 'settings-archive');

    try {
        $this->artisan('settings:verify')->assertSuccessful();
        Artisan::call('settings:export');
        file_put_contents($file, Artisan::output());

        $this->artisan('settings:import', ['file' => $file, '--dry-run' => true])
            ->expectsOutput('Validated 1 settings rows.')
            ->assertSuccessful();
    } finally {
        unlink($file);
    }
})->skip(fn (): bool => in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'MySQL and MariaDB refuse to store this depth.');
