<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Erasure\ErasureReport;
use Qiick\Settings\Erasure\SettingsEraser;
use Qiick\Settings\Events\SettingsUpdatedEvent;
use Qiick\Settings\Events\SubjectErasedEvent;
use Qiick\Settings\Export\SettingsExporter;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\ScopeRegistry;
use Qiick\Settings\StaleSettingException;
use Qiick\Settings\Testing\ArraySettingsSchema;

uses(DatabaseMigrations::class);

function erasedSettingsUserPublicId(): string
{
    return 'e8c6c069-4527-41da-9483-c65bbdad5d6b';
}

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
    app()->instance('erasure-settings-schema', new ArraySettingsSchema([
        Definition::string('name')->scopes('instance', 'user', 'organisation'),
        Definition::string('token')->in('credentials')->scopes('user')->secret(),
    ]));
    app()->tag('erasure-settings-schema', SettingsSchemaContract::class);
});

it('keeps the fleet signature and report shape', function (): void {
    $eraser = new ReflectionClass(SettingsEraser::class);
    $method = $eraser->getMethod('erase');
    $shape = array_map(
        static fn (ReflectionParameter $parameter): array => [
            $parameter->getName(), (string) $parameter->getType(), $parameter->isDefaultValueAvailable() ? [$parameter->getDefaultValue()] : [],
        ],
        $method->getParameters(),
    );

    expect($eraser->isFinal())->toBeTrue()
        ->and($method->isPublic())->toBeTrue()
        ->and((string) $method->getReturnType())->toBe(ErasureReport::class)
        ->and($shape)->toBe([
            ['userId', 'string', []], ['userPublicId', 'string', []], ['mode', 'string', []],
            ['publicIds', 'array', [[]]], ['identifiers', 'array', [[]]], ['organisationId', '?string', [null]], ['dryRun', 'bool', [false]],
        ]);

    $report = new ErasureReport('qiick/laravel-settings', 'anonymise', true, [
        'settings' => ['deleted' => 2, 'anonymised' => 1, 'kept' => 1, 'reason' => 'legal_obligation'],
        'cache:settings' => ['deleted' => 1, 'anonymised' => 0, 'kept' => 0, 'reason' => null],
    ]);
    expect($report->changed())->toBe(4)->and($report->toArray()['dry_run'])->toBeTrue();
});

it('classifies all package columns for fleet erasure', function (): void {
    $classified = [
        'settings' => [
            'id' => 'other', 'scope' => 'other', 'scope_id' => 'personal', 'group' => 'other', 'key' => 'other',
            'value' => 'personal', 'encryption' => 'other', 'revision' => 'other', 'metadata' => 'personal',
            'updated_by' => 'personal', 'created_at' => 'other', 'updated_at' => 'other',
            'organisation_id' => 'other', 'organisation_key' => 'other', 'value_version' => 'other',
        ],
        'settings_group_revisions' => [
            'scope' => 'other', 'scope_id' => 'personal', 'organisation_key' => 'other', 'group' => 'other', 'revision' => 'other', 'generation' => 'other',
        ],
        'settings_write_locks' => ['id' => 'other'],
        'settings_revision_generations' => ['id' => 'other'],
    ];

    foreach ($classified as $table => $columns) {
        expect(Schema::getColumnListing($table))->toEqualCanonicalizing(array_keys($columns));
    }
});

it('deletes exactly the person’s settings and memo in either full erasure mode', function (string $mode): void {
    $settings = app(SettingsContract::class);
    $person = ScopeRef::of('user', erasedSettingsUserPublicId());
    $other = ScopeRef::of('user', 'a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d');
    $organisation = ScopeRef::organisation(erasedSettingsUserPublicId());
    $settings->set(['name' => 'synthetic person name', 'token' => 'synthetic person secret'], $person);
    $settings->set(['name' => 'other person'], $other);
    $settings->set(['name' => 'organisation'], $organisation);
    $settings->set(['name' => 'global']);
    DB::table('settings')->where('scope', 'user')->where('scope_id', $person->id)->update([
        'metadata' => json_encode(['private' => [erasedSettingsUserPublicId()]], JSON_THROW_ON_ERROR),
    ]);
    $otherRows = DB::table('settings')->whereNot(fn ($query) => $query->where('scope', 'user')->where('scope_id', $person->id))->orderBy('id')->get()->all();
    expect($settings->string('name', $person))->toBe('synthetic person name')
        ->and($settings->secret('token', $person)->reveal())->toBe('synthetic person secret');
    Event::fake([SubjectErasedEvent::class, SettingsUpdatedEvent::class]);
    $eraser = app(SettingsEraser::class);

    $preview = $eraser->erase('042', erasedSettingsUserPublicId(), $mode, dryRun: true);
    expect($preview->changed())->toBe(6)
        ->and($settings->string('name', $person))->toBe('synthetic person name')
        ->and(DB::table('settings')->count())->toBe(5);
    Event::assertNotDispatched(SubjectErasedEvent::class);

    $report = $eraser->erase('042', erasedSettingsUserPublicId(), $mode, identifiers: ['synthetic person name']);
    expect($report)->toBeInstanceOf(ErasureReport::class)
        ->and($report->toArray())->toBe([
            'package' => 'qiick/laravel-settings', 'mode' => $mode, 'dry_run' => false,
            'stores' => [
                'settings' => ['deleted' => 2, 'anonymised' => 0, 'kept' => 0, 'reason' => null],
                'settings_group_revisions' => ['deleted' => 2, 'anonymised' => 0, 'kept' => 0, 'reason' => null],
                'cache:settings' => ['deleted' => 2, 'anonymised' => 0, 'kept' => 0, 'reason' => null],
            ],
        ])
        ->and($report->stores)->toBe($preview->stores)
        ->and(DB::table('settings')->orderBy('id')->get()->all())->toEqual($otherRows);
    Event::assertDispatchedTimes(SubjectErasedEvent::class, 1);
    Event::assertDispatched(SubjectErasedEvent::class, fn (SubjectErasedEvent $event): bool => get_object_vars($event) === ['report' => $report]);
    Event::assertNotDispatched(SettingsUpdatedEvent::class);

    expect($eraser->erase('042', erasedSettingsUserPublicId(), $mode)->changed())->toBe(0)
        ->and($settings->string('name', $person))->toBeNull()
        ->and($settings->secret('token', $person))->toBeNull();
    Event::assertDispatchedTimes(SubjectErasedEvent::class, 2);
})->with(['delete', 'anonymise']);

it('nulls the person’s authorship of settings in other scopes and keeps the values', function (string $mode): void {
    $settings = app(SettingsContract::class);
    $person = ScopeRef::of('user', erasedSettingsUserPublicId());
    $this->actingAs(new GenericUser(['id' => '042', 'public_id' => strtoupper(erasedSettingsUserPublicId())]));
    $settings->set(['name' => 'own value'], $person);
    $settings->set(['name' => 'instance value']);
    $settings->set(['name' => 'organisation value'], ScopeRef::organisation(erasedSettingsUserPublicId()));
    $this->actingAs(new GenericUser(['id' => '42', 'public_id' => 'a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d']));
    // A row authored under the person's internal key, as no writer stores it, is not the person's authorship.
    DB::table('settings')->insert(['scope' => 'instance', 'group' => 'legacy', 'key' => 'name', 'updated_by' => '042', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
    $settings->set(['name' => 'other author'], ScopeRef::of('user', 'a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d'));
    $authoredRows = fn () => DB::table('settings')->orderBy('id')->get(['scope', 'value', 'updated_by', 'revision', 'updated_at'])->all();
    $before = $authoredRows();
    $eraser = app(SettingsEraser::class);

    $preview = $eraser->erase('042', erasedSettingsUserPublicId(), $mode, dryRun: true);
    expect($preview->stores['settings'])->toBe(['deleted' => 1, 'anonymised' => 2, 'kept' => 0, 'reason' => null])
        ->and($authoredRows())->toEqual($before);

    $report = $eraser->erase('042', strtoupper(erasedSettingsUserPublicId()), $mode);
    expect($report->stores)->toBe($preview->stores)
        ->and($authoredRows())->toEqual([
            (object) [...(array) $before[1], 'updated_by' => null],
            (object) [...(array) $before[2], 'updated_by' => null],
            $before[3],
            $before[4],
        ])
        ->and($settings->string('name'))->toBe('instance value')
        ->and($eraser->erase('042', erasedSettingsUserPublicId(), $mode)->changed())->toBe(0);
})->with(['delete', 'anonymise']);

it('erases only the person’s rows of one organisation and keeps their global and other-organisation settings', function (bool $isDryRun): void {
    $settings = app(SettingsContract::class);
    $erasedOrganisation = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    $otherOrganisation = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';
    $global = ScopeRef::of('user', erasedSettingsUserPublicId());
    $inErased = ScopeRef::of('user', erasedSettingsUserPublicId(), $erasedOrganisation);
    $inOther = ScopeRef::of('user', erasedSettingsUserPublicId(), $otherOrganisation);
    $settings->set(['name' => 'global user settings'], $global);
    $settings->set(['name' => 'erased organisation'], $inErased);
    $settings->set(['name' => 'other organisation'], $inOther);
    Event::fake([SubjectErasedEvent::class]);

    $report = app(SettingsEraser::class)->erase('042', erasedSettingsUserPublicId(), 'delete', organisationId: strtoupper($erasedOrganisation), dryRun: $isDryRun);

    expect($report->stores['settings']['deleted'])->toBe(1)
        ->and($settings->string('name', $inErased))->toBe($isDryRun ? 'erased organisation' : null)
        ->and($settings->string('name', $global))->toBe('global user settings')
        ->and($settings->string('name', $inOther))->toBe('other organisation')
        ->and(fn () => app(SettingsEraser::class)->erase('042', erasedSettingsUserPublicId(), 'delete', organisationId: 'not-a-uuid'))
        ->toThrow(InvalidArgumentException::class, 'The organisation ID must be a UUID.');
})->with([false, true]);

it('keeps earlier edit revisions stale when erased user settings are recreated', function (?string $organisationId): void {
    $settings = app(SettingsContract::class);
    $scope = ScopeRef::of('user', erasedSettingsUserPublicId(), $organisationId);
    $other = ScopeRef::of('user', 'a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d', $organisationId);
    $eraser = app(SettingsEraser::class);
    $settings->set(['name' => 'another owner'], $other);
    $otherRevision = $settings->revision('app', $other);
    $settings->set(['name' => 'first membership'], $scope);
    $firstRevision = $settings->revision('app', $scope);

    foreach (['second membership', 'third membership'] as $name) {
        $previousRevision = $settings->revision('app', $scope);
        $eraser->erase('042', $scope->id, 'delete', organisationId: $organisationId);

        expect(DB::table('settings_group_revisions')->where('scope_id', $scope->id)->exists())->toBeFalse()
            ->and($settings->revision('app', $scope))->toBe(0)
            ->and($settings->revision('app', $other))->toBe($otherRevision);

        $settings->set(['name' => $name], $scope, expectedRevision: 0);

        expect($settings->revision('app', $scope))->toBeGreaterThan($previousRevision)
            ->and(fn () => $settings->set(['name' => 'earlier edit'], $scope, expectedRevision: $firstRevision))->toThrow(StaleSettingException::class)
            ->and(fn () => $settings->set(['name' => 'prior edit'], $scope, expectedRevision: $previousRevision))->toThrow(StaleSettingException::class)
            ->and($settings->string('name', $scope))->toBe($name);
    }

    $currentRevision = $settings->revision('app', $scope);
    $settings->set(['name' => 'current edit'], $scope, expectedRevision: $currentRevision);
    expect($settings->revision('app', $scope))->toBe($currentRevision + 1)
        ->and(DB::table('settings_revision_generations')->count())->toBe(0);
})->with([null, 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']);

it('dispatches a zero report when the only memo entry is an empty group', function (): void {
    Event::fake([SubjectErasedEvent::class]);
    $settings = app(SettingsContract::class);
    expect($settings->string('name', ScopeRef::of('user', erasedSettingsUserPublicId())))->toBeNull();
    $report = app(SettingsEraser::class)->erase('042', erasedSettingsUserPublicId(), 'delete');
    $empty = ['deleted' => 0, 'anonymised' => 0, 'kept' => 0, 'reason' => null];
    expect($report->changed())->toBe(0)->and($report->stores)->toBe(['settings' => $empty, 'settings_group_revisions' => $empty, 'cache:settings' => $empty]);
    Event::assertDispatchedTimes(SubjectErasedEvent::class, 1);
});

it('clears memo and dispatches only after a caller’s transaction commits', function (): void {
    $settings = app(SettingsContract::class);
    $person = ScopeRef::of('user', erasedSettingsUserPublicId());
    $settings->set(['name' => 'still set'], $person);
    expect($settings->string('name', $person))->toBe('still set');
    $seen = [];
    Event::listen(SubjectErasedEvent::class, function (SubjectErasedEvent $event) use ($settings, $person, &$seen): void {
        $seen[] = [DB::transactionLevel(), $settings->string('name', $person), $event->report->changed()];
    });
    $eraser = app(SettingsEraser::class);
    DB::beginTransaction();

    try {
        $eraser->erase('042', erasedSettingsUserPublicId(), 'delete');
        expect($seen)->toBe([])->and($settings->string('name', $person))->toBeNull();
    } finally {
        DB::rollBack();
    }

    expect($seen)->toBe([])->and($settings->string('name', $person))->toBe('still set');
    DB::beginTransaction();

    try {
        $eraser->erase('042', erasedSettingsUserPublicId(), 'delete');
        expect($seen)->toBe([]);
        DB::commit();
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }

    expect($seen)->toBe([[0, null, 3]]);
});

it('rolls back a failed delete and keeps personal data out of the query exception', function (): void {
    $settings = app(SettingsContract::class);
    $person = ScopeRef::of('user', erasedSettingsUserPublicId());
    $settings->set(['name' => 'synthetic personal value'], $person);
    expect($settings->string('name', $person))->toBe('synthetic personal value');
    Event::fake([SubjectErasedEvent::class]);
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'delete from') && str_contains($query->sql, 'settings')) {
            throw new QueryException('settings', $query->sql, $query->bindings, new RuntimeException('synthetic personal value'));
        }
    });

    try {
        app(SettingsEraser::class)->erase('042', erasedSettingsUserPublicId(), 'delete');
        test()->fail('The eraser must propagate a failure.');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Could not erase user settings.')
            ->and($exception->getPrevious())->toBeNull();
    }

    expect(DB::table('settings')->count())->toBe(1)
        ->and($settings->string('name', $person))->toBe('synthetic personal value');
    Event::assertNotDispatched(SubjectErasedEvent::class);
});

it('exports and erases the exact subject from the configured scope ID column', function (): void {
    Schema::table('settings', fn ($table) => $table->renameColumn('scope_id', 'scope_ref'));
    config(['settings.columns.scope_id' => 'scope_ref']);
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'erase'], ScopeRef::of('user', erasedSettingsUserPublicId()));
    $settings->set(['name' => 'keep'], ScopeRef::of('user', 'a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d'));

    $publicId = erasedSettingsUserPublicId();
    $export = app(SettingsExporter::class)->export('042', $publicId);
    expect(array_column($export['settings']['rows'], 'scope_id'))->toBe([$publicId])
        ->and(array_column($export['settings']['rows'], 'value'))->toBe(['"erase"']);

    $report = app(SettingsEraser::class)->erase('042', $publicId, 'delete');
    expect($report->stores['settings']['deleted'])->toBe(1)
        ->and(DB::table('settings')->pluck('scope_ref')->all())->toBe(['a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d']);
});

it('leaves custom person-keyed scopes to the product’s data lifecycle', function (): void {
    app(ScopeRegistry::class)->register('member');
    app()->instance('member-settings-schema', new ArraySettingsSchema([Definition::string('nickname')->scopes('member')]));
    app()->tag('member-settings-schema', SettingsSchemaContract::class);
    $settings = app(SettingsContract::class);
    $memberScope = ScopeRef::of('member', '4711');
    $settings->set(['nickname' => 'synthetic member setting'], $memberScope);

    expect(app(SettingsExporter::class)->export('4711', erasedSettingsUserPublicId(), [erasedSettingsUserPublicId()])['settings']['rows'])->toBe([])
        ->and(app(SettingsEraser::class)->erase('4711', erasedSettingsUserPublicId(), 'delete', identifiers: ['4711'])->stores['settings']['deleted'])->toBe(0)
        ->and($settings->string('nickname', $memberScope))->toBe('synthetic member setting')
        ->and(DB::table('settings')->count())->toBe(1);
});

it('rejects malformed fleet erasure arguments without quoting those arguments', function (array $arguments, string $message): void {
    $arguments = array_replace(['userId' => '042', 'userPublicId' => erasedSettingsUserPublicId(), 'mode' => 'delete'], $arguments);
    expect(fn () => app(SettingsEraser::class)->erase(...$arguments))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'mode' => [['mode' => 'private-mode'], 'The erasure mode must be delete or anonymise.'],
    'subject public ID' => [['userPublicId' => 'private-id'], 'Every public ID must be a UUID.'],
    'additional public ID' => [['publicIds' => ['private-id']], 'Every public ID must be a UUID.'],
    'additional ID type' => [['publicIds' => [42]], 'Every public ID must be a UUID.'],
    'empty identifier' => [['identifiers' => [' ']], 'Every identifier must be a non-empty string.'],
    'identifier type' => [['identifiers' => [42]], 'Every identifier must be a non-empty string.'],
]);

it('clears the person’s authorship only in the organisation being erased', function (): void {
    $settings = app(SettingsContract::class);
    $erasedOrganisation = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    $otherOrganisation = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';
    auth()->guard()->setUser(new GenericUser(['id' => '042', 'public_id' => erasedSettingsUserPublicId()]));
    $settings->set(['name' => 'written in the erased organisation'], ScopeRef::organisation($erasedOrganisation));
    $settings->set(['name' => 'written in another organisation'], ScopeRef::organisation($otherOrganisation));
    auth()->forgetGuards();

    $report = app(SettingsEraser::class)->erase('042', erasedSettingsUserPublicId(), 'anonymise', organisationId: strtoupper($erasedOrganisation));

    expect($report->stores['settings']['anonymised'])->toBe(1)
        ->and(DB::table('settings')->where('organisation_id', $erasedOrganisation)->value('updated_by'))->toBeNull()
        ->and(DB::table('settings')->where('organisation_id', $otherOrganisation)->value('updated_by'))->toBe(erasedSettingsUserPublicId());
});
