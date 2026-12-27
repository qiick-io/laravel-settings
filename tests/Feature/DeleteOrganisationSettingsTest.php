<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Qiick\Settings\Actions\DeleteOrganisationSettingsAction;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Events\OrganisationSettingsDeletedEvent;
use Qiick\Settings\Events\SettingsUpdatedEvent;
use Qiick\Settings\Events\SubjectErasedEvent;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\ScopeRegistry;
use Qiick\Settings\StaleSettingException;
use Qiick\Settings\Testing\ArraySettingsSchema;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    app(ScopeRegistry::class)->register('project');
    app()->instance('organisation-deletion-schema', new ArraySettingsSchema([
        Definition::string('name')->scopes('instance', 'organisation', 'user', 'project'),
    ]));
    app()->tag('organisation-deletion-schema', SettingsSchemaContract::class);
});

it('deletes every scope of only the named organisation under the write lock', function (): void {
    $organisation = ScopeRef::organisation('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    $other = ScopeRef::organisation('bbbbbbbb-cccc-4ddd-8eee-ffffffffffff');
    $user = ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b');
    $userInOrganisation = $user->inOrganisation($organisation->id);
    $project = ScopeRef::of('project', 'project-public-id', $organisation->id);
    $settings = app(SettingsContract::class);

    foreach ([$organisation, $other, $user, $userInOrganisation, $project, ScopeRef::instance()] as $scope) {
        $settings->set(['name' => 'saved'], $scope);
        expect($settings->string('name', $scope))->toBe('saved');
    }

    Event::fake([OrganisationSettingsDeletedEvent::class, SettingsUpdatedEvent::class, SubjectErasedEvent::class]);
    DB::table('settings_write_locks')->delete();
    $action = app(DeleteOrganisationSettingsAction::class);

    expect($action->execute(strtoupper($organisation->id)))->toBe(3)
        ->and(DB::table('settings_write_locks')->orderBy('id')->pluck('id')->all())->toBe(range(0, 63))
        ->and($settings->string('name', $organisation))->toBeNull()
        ->and($settings->string('name', $userInOrganisation))->toBeNull()
        ->and($settings->string('name', $project))->toBeNull()
        ->and($settings->string('name', $other))->toBe('saved')
        ->and($settings->string('name', $user))->toBe('saved')
        ->and($settings->string('name'))->toBe('saved')
        ->and($action->execute($organisation->id))->toBe(0);
    Event::assertNotDispatched(SettingsUpdatedEvent::class);
    Event::assertNotDispatched(SubjectErasedEvent::class);
    Event::assertDispatchedTimes(OrganisationSettingsDeletedEvent::class, 2);
    Event::assertDispatched(OrganisationSettingsDeletedEvent::class, fn (OrganisationSettingsDeletedEvent $event): bool => get_object_vars($event) === [
        'organisationId' => $organisation->id, 'deletedRows' => 3,
    ]);
    Event::assertDispatched(OrganisationSettingsDeletedEvent::class, fn (OrganisationSettingsDeletedEvent $event): bool => $event->deletedRows === 0);
});

it('refuses a revision read before the organisation settings were deleted', function (): void {
    $settings = app(SettingsContract::class);
    $organisation = ScopeRef::organisation('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    $other = ScopeRef::organisation('bbbbbbbb-cccc-4ddd-8eee-ffffffffffff');
    $userInOrganisation = ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b', $organisation->id);
    $project = ScopeRef::of('project', 'project-public-id', $organisation->id);

    foreach ([$organisation, $other, $userInOrganisation, $project] as $scope) {
        $settings->set(['name' => 'first'], $scope);
        $settings->set(['name' => 'second'], $scope);
    }

    $revisionOnTheOpenForm = $settings->revision('app', $organisation);
    $userRevision = $settings->revision('app', $userInOrganisation);
    $projectRevision = $settings->revision('app', $project);
    app(DeleteOrganisationSettingsAction::class)->execute($organisation->id);

    expect($settings->revision('app', $organisation))->toBe(3)
        ->and($settings->revision('app', $other))->toBe(2)
        ->and(DB::table('settings_group_revisions')->orderBy('scope_id')->pluck('scope_id')->all())->toBe([$organisation->id, $other->id])
        ->and(fn () => $settings->set(['name' => 'stale'], $organisation, $revisionOnTheOpenForm))->toThrow(StaleSettingException::class);

    $settings->set(['name' => 'third'], $organisation);
    expect($settings->revision('app', $organisation))->toBe(4);

    foreach ([[$userInOrganisation, $userRevision], [$project, $projectRevision]] as [$scope, $oldRevision]) {
        $settings->set(['name' => 'recreated'], $scope);

        expect($settings->revision('app', $scope))->toBeGreaterThan($oldRevision)
            ->and(fn () => $settings->set(['name' => 'stale'], $scope, $oldRevision))->toThrow(StaleSettingException::class)
            ->and($settings->string('name', $scope))->toBe('recreated');
    }
});

it('deletes an organisation whose group reached the revision limit', function (): void {
    $settings = app(SettingsContract::class);
    $organisation = ScopeRef::organisation('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    $settings->set(['name' => 'saved'], $organisation);
    DB::table('settings')->update(['revision' => 2147483647]);

    expect(app(DeleteOrganisationSettingsAction::class)->execute($organisation->id))->toBe(1)
        ->and($settings->revision('app', $organisation))->toBe(2147483647);
});

it('defers memo invalidation and the audit event to the outer commit and discards both on rollback', function (): void {
    $organisation = ScopeRef::organisation('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee');
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'saved'], $organisation);
    expect($settings->string('name', $organisation))->toBe('saved');

    $memo = app(SettingsGroupMemo::class);
    $action = app(DeleteOrganisationSettingsAction::class);
    $deliveries = [];
    Event::listen(OrganisationSettingsDeletedEvent::class, function (OrganisationSettingsDeletedEvent $event) use (&$deliveries, $memo, $settings, $organisation): void {
        $deliveries[] = [get_object_vars($event), DB::transactionLevel(), $memo->countScope('organisation', $organisation->id), $settings->string('name', $organisation)];
    });
    DB::beginTransaction();

    try {
        expect($action->execute($organisation->id))->toBe(1)
            ->and($settings->string('name', $organisation))->toBeNull()
            ->and($memo->countScope('organisation', $organisation->id))->toBe(1)
            ->and($deliveries)->toBe([]);
    } finally {
        DB::rollBack();
    }

    expect($settings->string('name', $organisation))->toBe('saved')
        ->and($memo->countScope('organisation', $organisation->id))->toBe(1)
        ->and($deliveries)->toBe([]);

    DB::transaction(function () use ($action, $organisation, &$deliveries): void {
        expect($action->execute($organisation->id))->toBe(1)->and($deliveries)->toBe([]);
    });

    expect($deliveries)->toBe([[['organisationId' => $organisation->id, 'deletedRows' => 1], 0, 0, null]])
        ->and($settings->string('name', $organisation))->toBeNull();
});

it('rejects invalid IDs and reports database failures without exposing the query', function (): void {
    $action = app(DeleteOrganisationSettingsAction::class);
    expect(fn () => $action->execute('synthetic invalid identifier'))->toThrow(InvalidArgumentException::class, 'requires a UUID');

    Schema::rename('settings', 'unavailable_settings');

    try {
        expect(fn () => $action->execute('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'))
            ->toThrow(function (RuntimeException $exception): void {
                expect($exception->getMessage())->toBe('Could not delete organisation settings.')
                    ->and($exception->getPrevious())->toBeNull();
            });
    } finally {
        Schema::rename('unavailable_settings', 'settings');
    }
});
