<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Erasure\SettingsEraser;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\StaleSettingException;
use Qiick\Settings\Testing\ArraySettingsSchema;
use Qiick\Settings\Tests\Support\ConcurrentSettingsWriters;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    app()->instance('group-revision-schema', new ArraySettingsSchema([
        Definition::string('theme')->in('ui')->scopes('instance', 'user'),
        Definition::string('density')->in('ui')->scopes('instance', 'user'),
        Definition::int('counter')->in('counters'),
    ]));
    app()->tag('group-revision-schema', SettingsSchemaContract::class);
});

/** Stores a row the way 1.0.0-rc.5 did: the revision lives only on the settings row. */
function insertSettingWithoutGroupRevision(string $key, string $value, int $revision, string $scope = 'instance', string $scopeId = ''): void
{
    DB::table('settings')->insert([
        'scope' => $scope, 'scope_id' => $scopeId, 'group' => 'ui', 'key' => $key, 'value' => json_encode($value),
        'revision' => $revision, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-02 00:00:00',
    ]);
}

it('lets eight concurrent writers save first settings for different users', function (bool $isInCallerTransaction): void {
    $failures = (new ConcurrentSettingsWriters)->failures(8, 25, function () use ($isInCallerTransaction): void {
        $save = static fn () => app(SettingsContract::class)->set(['theme' => 'dark'], ScopeRef::of('user', (string) Str::uuid7()));

        // The package cannot retry a deadlock inside a transaction it did not open.
        $isInCallerTransaction ? DB::transaction($save) : $save();
    });

    expect($failures)->toBe([])
        ->and(DB::table('settings')->where('revision', 1)->count())->toBe(200)
        ->and(DB::table('settings_group_revisions')->where('revision', 1)->count())->toBe(200);
})->with(['set() alone' => [false], 'inside a caller transaction' => [true]])
    ->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'Concurrent writers need a server database.');

it('loses no update when eight writers share a group', function (bool $isInCallerTransaction): void {
    $failures = (new ConcurrentSettingsWriters)->failures(8, 10, function () use ($isInCallerTransaction): void {
        while (true) {
            try {
                app()->forgetScopedInstances();
                $settings = app(SettingsContract::class);
                $revision = $settings->revision('counters');
                $counter = $settings->int('counter') ?? 0;
                $save = static fn () => $settings->set(['counter' => $counter + 1], expectedRevision: $revision);
                $isInCallerTransaction ? DB::transaction($save) : $save();

                return;
            } catch (StaleSettingException) {
                continue;
            }
        }
    });

    expect($failures)->toBe([])
        ->and(app(SettingsContract::class)->int('counter'))->toBe(80)
        ->and(app(SettingsContract::class)->revision('counters'))->toBe(80);
})->with(['set() alone' => [false], 'inside a caller transaction' => [true]])
    ->skip(fn (): bool => DB::getDriverName() === 'sqlite', 'Concurrent writers need a server database.');

it('reads the committed revision when the caller transaction has an older InnoDB snapshot', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['theme' => 'first']);
    config(['database.connections.other_writer' => config('database.connections.'.DB::getDefaultConnection())]);

    DB::transaction(function () use ($settings): void {
        expect($settings->revision('ui'))->toBe(1);
        // Another process commits revision 2 and a new key after this transaction took its snapshot.
        DB::connection('other_writer')->table('settings_group_revisions')->update(['revision' => 2]);
        DB::connection('other_writer')->table('settings')->insert([
            'scope' => 'instance', 'group' => 'ui', 'key' => 'density', 'value' => '"compact"', 'revision' => 2,
            'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);

        expect(fn () => $settings->set(['theme' => 'stale'], expectedRevision: 1))->toThrow(StaleSettingException::class);
        $settings->set(['density' => 'wide'], expectedRevision: 2);
    });
    DB::purge('other_writer');

    expect($settings->string('density'))->toBe('wide')
        ->and($settings->string('theme'))->toBe('first')
        ->and($settings->revision('ui'))->toBe(3);
})->skip(fn (): bool => ! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'The snapshot read is specific to InnoDB.');

it('upgrades a release candidate store without changing its rows or restarting a revision', function (): void {
    $user = ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b');
    $this->artisan('migrate:rollback', ['--step' => 2])->assertSuccessful();
    expect(Schema::hasTable('settings_group_revisions'))->toBeFalse()
        ->and(Schema::hasTable('settings'))->toBeTrue();
    insertSettingWithoutGroupRevision('theme', 'dark', 7);
    insertSettingWithoutGroupRevision('density', 'compact', 4);
    insertSettingWithoutGroupRevision('theme', 'light', 2, 'user', $user->id);
    $rowsBefore = DB::table('settings')->orderBy('id')->get()->all();

    $this->artisan('migrate')->assertSuccessful();

    $settings = app(SettingsContract::class);
    expect(DB::table('settings')->orderBy('id')->get()->all())->toEqual($rowsBefore)
        ->and($settings->revision('ui'))->toBe(7)
        ->and($settings->revision('ui', $user))->toBe(2)
        ->and($settings->string('theme'))->toBe('dark')
        ->and(fn () => $settings->set(['density' => 'wide'], expectedRevision: 4))->toThrow(StaleSettingException::class);

    $settings->set(['density' => 'wide'], expectedRevision: 7);

    expect($settings->revision('ui'))->toBe(8)
        ->and($settings->string('theme'))->toBe('dark')
        ->and($settings->revision('ui', $user))->toBe(2)
        ->and(DB::table('settings_group_revisions')->pluck('revision')->all())->toEqual([8]);
});

it('follows a revision an older release wrote during a rolling deploy', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['theme' => 'dark']);
    DB::table('settings')->update(['revision' => 5]);

    expect($settings->revision('ui'))->toBe(5);
    $settings->set(['theme' => 'light'], expectedRevision: 5);
    expect(DB::table('settings_group_revisions')->value('revision'))->toEqual(6);
});

it('keeps the group revision when its settings rows are gone', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['theme' => 'dark']);
    $settings->set(['theme' => 'light']);
    DB::table('settings')->delete();

    expect($settings->revision('ui'))->toBe(2);
    $settings->set(['theme' => 'dark'], expectedRevision: 2);
    expect($settings->revision('ui'))->toBe(3);
});

it('erases the revision rows of only the erased user and organisation', function (): void {
    $settings = app(SettingsContract::class);
    $user = ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b');
    $userInOrganisation = $user->inOrganisation('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    $otherUser = ScopeRef::of('user', 'f8c6c069-4527-41da-9483-c65bbdad5d6b');

    foreach ([ScopeRef::instance(), $user, $userInOrganisation, $otherUser] as $scope) {
        $settings->set(['theme' => 'dark'], $scope);
    }

    $identities = static fn (): array => DB::table('settings_group_revisions')->orderBy('scope_id')->orderBy('organisation_key')
        ->get(['scope_id', 'organisation_key'])->map(static fn (object $row): array => array_values((array) $row))->all();
    $eraser = app(SettingsEraser::class);

    $eraser->erase('1', $user->id, 'delete', dryRun: true);
    expect($identities())->toHaveCount(4);

    $eraser->erase('1', $user->id, 'delete', organisationId: strtoupper((string) $userInOrganisation->organisationId));
    expect($identities())->toBe([['', ''], [$user->id, ''], [$otherUser->id, '']]);

    $eraser->erase('1', strtoupper($user->id), 'delete');
    expect($identities())->toBe([['', ''], [$otherUser->id, '']]);
});

it('fails closed when the group revision row cannot be created', function (): void {
    // A view accepts the INSERT OR IGNORE through a trigger that stores nothing.
    Schema::drop('settings_group_revisions');
    DB::statement("CREATE VIEW settings_group_revisions AS SELECT '' AS scope, '' AS scope_id, '' AS organisation_key, '' AS \"group\", 0 AS revision, 0 AS generation WHERE 0");
    DB::statement('CREATE TRIGGER ignore_revision INSTEAD OF INSERT ON settings_group_revisions BEGIN SELECT 1; END');

    try {
        expect(fn () => app(SettingsContract::class)->set(['theme' => 'dark']))
            ->toThrow(RuntimeException::class, 'A settings group revision row is unavailable.')
            ->and(DB::table('settings')->count())->toBe(0);
    } finally {
        DB::statement('DROP VIEW settings_group_revisions');
        Schema::create('settings_group_revisions', static fn ($table) => $table->id());
    }
})->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'SQLite can stand in a view that ignores inserts.');
