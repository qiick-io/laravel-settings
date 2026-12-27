<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\ScopeRegistry;
use Qiick\Settings\SettingTypeMismatchException;
use Qiick\Settings\Testing\ArraySettingsSchema;

/*
 * Pre-RC schema headroom: a user's settings per organisation, opt-in read
 * inheritance (user in organisation, organisation, instance, default) and
 * value-shape versions upcast on read.
 */

uses(DatabaseMigrations::class);

const SETTINGS_ORGANISATION = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';

const SETTINGS_OTHER_ORGANISATION = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
    app()->instance('organisation-settings-schema', new ArraySettingsSchema([
        Definition::string('theme')->scopes('instance', 'organisation', 'user')->default('light')->inherits(),
        Definition::string('brand')->scopes('instance', 'user')->default('instance-brand')->inherits(),
        Definition::string('nickname')->scopes('instance', 'user')->default('none'),
        Definition::string('locale')->scopes('user')->default('en')->inherits(),
        Definition::string('api_token')->scopes('instance', 'organisation', 'user')->secret()->inherits(),
        Definition::json('layout')->scopes('user')->version(2, fn (mixed $value, int $storedVersion): array => ['columns' => $value]),
    ]));
    app()->tag('organisation-settings-schema', SettingsSchemaContract::class);
    $this->user = new GenericUser(['id' => '042', 'public_id' => 'e8c6c069-4527-41da-9483-c65bbdad5d6b']);
});

it('stores a user’s global settings and their settings in each organisation as separate groups', function (): void {
    $settings = app(SettingsContract::class);
    $global = ScopeRef::user($this->user);
    $inOrganisation = ScopeRef::userInOrganisation($this->user, strtoupper(SETTINGS_ORGANISATION));
    $inOther = ScopeRef::user($this->user)->inOrganisation(SETTINGS_OTHER_ORGANISATION);

    $settings->set(['nickname' => 'global'], $global);
    $settings->set(['nickname' => 'at work'], $inOrganisation);
    $settings->set(['nickname' => 'elsewhere'], $inOther);
    $globalRevision = $settings->revision('app', $global);
    $organisationRevision = $settings->revision('app', $inOrganisation);
    $otherRevision = $settings->revision('app', $inOther);
    $settings->set(['nickname' => 'at work again'], $inOrganisation);

    expect($inOrganisation->organisationId)->toBe(SETTINGS_ORGANISATION)
        ->and($settings->string('nickname', $global))->toBe('global')
        ->and($settings->string('nickname', $inOrganisation))->toBe('at work again')
        ->and($settings->string('nickname', $inOther))->toBe('elsewhere')
        ->and($settings->revision('app', $global))->toBe($globalRevision)
        ->and($settings->revision('app', $inOrganisation))->toBe($organisationRevision + 1)
        ->and($settings->revision('app', $inOther))->toBe($otherRevision)
        ->and(DB::table('settings')->orderBy('id')->pluck('revision')->all())->toEqual([1, 2, 1])
        ->and(DB::table('settings')->orderBy('id')->pluck('organisation_id')->all())->toBe([null, SETTINGS_ORGANISATION, SETTINGS_OTHER_ORGANISATION])
        ->and(DB::table('settings')->orderBy('id')->pluck('organisation_key')->all())->toBe(['', SETTINGS_ORGANISATION, SETTINGS_OTHER_ORGANISATION]);
});

it('stores an organisation scope under its own organisation', function (): void {
    app(SettingsContract::class)->set(['theme' => 'dark'], ScopeRef::organisation(SETTINGS_ORGANISATION));

    expect(DB::table('settings')->value('organisation_id'))->toBe(SETTINGS_ORGANISATION)
        ->and(ScopeRef::of('organisation', SETTINGS_ORGANISATION, strtoupper(SETTINGS_ORGANISATION)))->toEqual(ScopeRef::organisation(SETTINGS_ORGANISATION));
});

it('clears a value without deleting its row and purges organisation rows by immutable ID', function (): void {
    $settings = app(SettingsContract::class);
    $organisation = ScopeRef::organisation(SETTINGS_ORGANISATION);
    $settings->set(['theme' => 'dark'], $organisation);
    $settings->forget('theme', $organisation);
    $settings->set(['nickname' => 'work'], ScopeRef::userInOrganisation($this->user, SETTINGS_ORGANISATION));
    $settings->set(['nickname' => 'elsewhere'], ScopeRef::userInOrganisation($this->user, SETTINGS_OTHER_ORGANISATION));
    $settings->set(['nickname' => 'global'], ScopeRef::user($this->user));

    $clearedRow = DB::table('settings')->where('organisation_id', SETTINGS_ORGANISATION)->where('scope', 'organisation')->first();
    expect($clearedRow->value)->toBeNull()->and((int) $clearedRow->revision)->toBe(2);

    expect(DB::delete('DELETE FROM settings WHERE organisation_id = ?', [SETTINGS_ORGANISATION]))->toBe(2)
        ->and(DB::table('settings')->orderBy('id')->pluck('organisation_id')->all())->toBe([SETTINGS_OTHER_ORGANISATION, null]);
});

it('reads each organisation secret by the organisation UUID and never inherits it into another organisation', function (): void {
    $settings = app(SettingsContract::class);
    $first = ScopeRef::organisation(SETTINGS_ORGANISATION);
    $other = ScopeRef::organisation(SETTINGS_OTHER_ORGANISATION);
    $settings->set(['api_token' => 'synthetic first value'], $first);
    expect($settings->secret('api_token', $other))->toBeNull();

    $settings->set(['api_token' => 'synthetic other value'], $other);
    expect($settings->secret('api_token', $other)?->reveal())->toBe('synthetic other value')
        ->and($settings->secret('api_token', $first)?->reveal())->toBe('synthetic first value')
        ->and(fn () => ScopeRef::organisation('organisation-slug'))->toThrow(InvalidArgumentException::class);
    $this->artisan('settings:verify')->assertSuccessful();
});

it('refuses an organisation on scopes that cannot carry one', function (Closure $build): void {
    app(ScopeRegistry::class)->register('site', instanceLike: true);

    expect($build)->toThrow(InvalidArgumentException::class);
})->with([
    'instance' => fn () => ScopeRef::instance()->inOrganisation(SETTINGS_ORGANISATION),
    'organisation' => fn () => ScopeRef::organisation(SETTINGS_ORGANISATION)->inOrganisation(SETTINGS_OTHER_ORGANISATION),
    'custom instance-like' => fn () => ScopeRef::of('site', '', SETTINGS_ORGANISATION),
    'organisation that is not its own' => fn () => ScopeRef::of('organisation', SETTINGS_ORGANISATION, SETTINGS_OTHER_ORGANISATION),
    'non-UUID organisation' => fn () => ScopeRef::user(new GenericUser(['id' => '042', 'public_id' => 'e8c6c069-4527-41da-9483-c65bbdad5d6b']))->inOrganisation('not-a-uuid'),
]);

it('inherits from the organisation, then the instance, then the default, only when declared', function (): void {
    $settings = app(SettingsContract::class);
    $inOrganisation = ScopeRef::userInOrganisation($this->user, SETTINGS_ORGANISATION);
    $organisation = ScopeRef::organisation(SETTINGS_ORGANISATION);

    expect($settings->string('theme', $inOrganisation))->toBe('light');

    $settings->set(['theme' => 'instance blue']);
    expect($settings->string('theme', $inOrganisation))->toBe('instance blue')
        ->and($settings->string('theme', ScopeRef::user($this->user)))->toBe('instance blue');

    $settings->set(['theme' => 'organisation green'], $organisation);
    expect($settings->string('theme', $inOrganisation))->toBe('organisation green')
        ->and($settings->string('theme', ScopeRef::userInOrganisation($this->user, SETTINGS_OTHER_ORGANISATION)))->toBe('instance blue')
        ->and($settings->all('app', $inOrganisation)['theme'])->toBe('organisation green')
        ->and($settings->forEdit('app', $inOrganisation)['theme'])->toBe('light');

    $settings->set(['theme' => 'mine'], $inOrganisation);
    expect($settings->string('theme', $inOrganisation))->toBe('mine');

    $settings->forget('theme', $inOrganisation);
    expect($settings->string('theme', $inOrganisation))->toBe('organisation green');

    // Not inheriting: the instance value never reaches the user.
    $settings->set(['nickname' => 'instance nickname']);
    expect($settings->string('nickname', $inOrganisation))->toBe('none');

    // Inheriting, but no enclosing scope is declared: only the default remains.
    expect($settings->string('locale', $inOrganisation))->toBe('en');
});

it('skips an undeclared organisation and still inherits the instance value', function (): void {
    $settings = app(SettingsContract::class);
    $inOrganisation = ScopeRef::userInOrganisation($this->user, SETTINGS_ORGANISATION);

    $settings->set(['brand' => 'instance brand']);
    app()->forgetScopedInstances();
    $settings = app(SettingsContract::class);
    $groupScopes = [];
    DB::listen(function (QueryExecuted $query) use (&$groupScopes): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'settings')) {
            $groupScopes[] = $query->bindings[0] ?? null;
        }
    });

    expect($settings->string('brand', $inOrganisation))->toBe('instance brand')
        ->and($groupScopes)->toBe(['user', 'instance']);

    $settings->set(['brand' => 'user brand'], $inOrganisation);

    expect($settings->string('brand', $inOrganisation))->toBe('user brand');
});

it('inherits a secret from the organisation', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['api_token' => 'synthetic organisation token'], ScopeRef::organisation(SETTINGS_ORGANISATION));

    expect($settings->secret('api_token', ScopeRef::userInOrganisation($this->user, SETTINGS_ORGANISATION))?->reveal())->toBe('synthetic organisation token')
        ->and($settings->secret('api_token', ScopeRef::user($this->user)))->toBeNull()
        ->and($settings->forEdit('app', ScopeRef::userInOrganisation($this->user, SETTINGS_ORGANISATION))['has_api_token'])->toBeFalse();
});

it('stores the value version and upcasts older rows on read', function (): void {
    $settings = app(SettingsContract::class);
    $scope = ScopeRef::user($this->user);
    $settings->set(['layout' => ['columns' => 3]], $scope);

    expect(DB::table('settings')->value('value_version'))->toEqual(2)
        ->and($settings->array('layout', $scope))->toBe(['columns' => 3]);

    DB::table('settings')->update(['value' => '4', 'value_version' => 1]);
    app()->forgetScopedInstances();
    expect(app(SettingsContract::class)->array('layout', $scope))->toBe(['columns' => 4]);
});

it('writes the current value version again after an older row is rewritten', function (): void {
    $settings = app(SettingsContract::class);
    $scope = ScopeRef::user($this->user);
    $settings->set(['layout' => ['columns' => 3]], $scope);
    DB::table('settings')->update(['value_version' => 1]);
    $settings->set(['layout' => ['columns' => 5]], $scope);

    expect(DB::table('settings')->value('value_version'))->toEqual(2)
        ->and($settings->array('layout', $scope))->toBe(['columns' => 5]);
});

it('reads the default and reports a row newer than its definition', function (): void {
    $reported = [];
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->andReturnUsing(function (Throwable $exception) use (&$reported): void {
        $reported[] = $exception;
    });
    $scope = ScopeRef::user($this->user);
    app(SettingsContract::class)->set(['layout' => ['columns' => 3]], $scope);
    DB::table('settings')->update(['value_version' => 3]);
    app()->forgetScopedInstances();

    expect(app(SettingsContract::class)->array('layout', $scope))->toBeNull()
        ->and($reported)->toHaveCount(1)
        ->and($reported[0])->toBeInstanceOf(SettingTypeMismatchException::class)
        ->and($reported[0]->getMessage())->toBe('Stored setting layout has an unknown value version.');
});

it('uses the declared boolean default after a rollback to an older value definition', function (): void {
    app()->instance('security-settings-schema', new ArraySettingsSchema([Definition::bool('two_factor_required')->default(false)]));
    app()->tag('security-settings-schema', SettingsSchemaContract::class);
    $settings = app(SettingsContract::class);
    $settings->set(['two_factor_required' => true]);
    DB::table('settings')->where('key', 'two_factor_required')->update(['value_version' => 2]);
    app()->forgetScopedInstances();

    expect(app(SettingsContract::class)->bool('two_factor_required'))->toBeFalse();
});

it('refuses a value version on a secret or outside the column range', function (Closure $declare): void {
    expect($declare)->toThrow(InvalidArgumentException::class);
})->with([
    'secret' => fn () => Definition::string('token')->secret()->version(2, fn (mixed $value): mixed => $value),
    'version then secret' => fn () => Definition::string('token')->version(2, fn (mixed $value): mixed => $value)->secret(),
    'version one' => fn () => Definition::json('layout')->version(1, fn (mixed $value): mixed => $value),
    'above smallint' => fn () => Definition::json('layout')->version(32768, fn (mixed $value): mixed => $value),
]);

it('round-trips organisations and value versions through export and import', function (): void {
    $settings = app(SettingsContract::class);
    $inOrganisation = ScopeRef::userInOrganisation($this->user, SETTINGS_ORGANISATION);
    $settings->set(['nickname' => 'at work'], $inOrganisation);
    $settings->set(['theme' => 'organisation green'], ScopeRef::organisation(SETTINGS_ORGANISATION));
    $settings->set(['layout' => ['columns' => 2]], ScopeRef::user($this->user));
    expect(Artisan::call('settings:export'))->toBe(0);
    $document = Artisan::output();
    $file = tempnam(sys_get_temp_dir(), 'qiick-settings-');
    file_put_contents($file, $document);
    DB::table('settings')->delete();

    try {
        $this->artisan('settings:import', ['file' => $file])->assertSuccessful();
    } finally {
        unlink($file);
    }

    app()->forgetScopedInstances();
    $restored = app(SettingsContract::class);
    $rows = json_decode($document, true, flags: JSON_THROW_ON_ERROR)['settings'];

    expect(array_column($rows, 'organisation_id'))->toBe([SETTINGS_ORGANISATION, SETTINGS_ORGANISATION, null])
        ->and(array_column($rows, 'value_version'))->toBe([1, 1, 2])
        ->and($restored->string('nickname', $inOrganisation))->toBe('at work')
        ->and($restored->string('nickname', ScopeRef::user($this->user)))->toBe('none')
        ->and($restored->string('theme', ScopeRef::organisation(SETTINGS_ORGANISATION)))->toBe('organisation green')
        ->and($restored->array('layout', ScopeRef::user($this->user)))->toBe(['columns' => 2]);
});

it('fails verification for an organisation mismatch or a value version newer than the definition', function (array $changes): void {
    app(SettingsContract::class)->set(['theme' => 'organisation green'], ScopeRef::organisation(SETTINGS_ORGANISATION));
    app(SettingsContract::class)->set(['layout' => ['columns' => 2]], ScopeRef::user($this->user));
    $this->artisan('settings:verify')->expectsOutput('Verified 2 settings rows.')->assertSuccessful();

    DB::table('settings')->where('key', $changes['key'])->update($changes['update']);

    $this->artisan('settings:verify')->expectsOutput('1 settings rows failed verification.')->assertFailed();
})->with([
    'organisation scope without its organisation' => [['key' => 'theme', 'update' => ['organisation_id' => null]]],
    'organisation scope in another organisation' => [['key' => 'theme', 'update' => ['organisation_id' => SETTINGS_OTHER_ORGANISATION]]],
    'value version newer than the definition' => [['key' => 'layout', 'update' => ['value_version' => 3]]],
]);

it('accepts the largest value version the column holds and treats a stored version below 1 as unknown', function (): void {
    expect(Definition::json('layout')->version(32767, fn (mixed $value): mixed => $value)->valueVersion())->toBe(32767)
        ->and(fn () => Definition::json('layout')->version(2, fn (mixed $value): mixed => $value)->upcast([], 0))
        ->toThrow(SettingTypeMismatchException::class, 'Stored setting layout has an unknown value version.')
        ->and(Definition::json('layout')->version(2, fn (mixed $value): mixed => ['wrapped' => $value])->upcast(3, 1))->toBe(['wrapped' => 3])
        ->and(Definition::json('layout')->valueVersion())->toBe(1)
        ->and(Definition::json('layout')->shouldInherit())->toBeFalse();
});

it('keeps the groups of one scope apart in the request memo', function (): void {
    $settings = app(SettingsContract::class);
    $scope = ScopeRef::userInOrganisation($this->user, SETTINGS_ORGANISATION);
    app()->instance('memo-groups-schema', new ArraySettingsSchema([
        Definition::string('density')->in('display')->scopes('user')->default('normal'),
    ]));
    app()->tag('memo-groups-schema', SettingsSchemaContract::class);
    app()->forgetScopedInstances();
    $settings = app(SettingsContract::class);
    $settings->set(['nickname' => 'at work', 'density' => 'compact'], $scope);

    expect($settings->all('app', $scope)['nickname'])->toBe('at work')
        ->and($settings->all('display', $scope))->toBe(['density' => 'compact'])
        ->and($settings->string('nickname', $scope))->toBe('at work');
});

it('reads a row from before value_version as version 1', function (): void {
    $legacyRow = (new Setting)->setRawAttributes(['key' => 'layout', 'value' => '4'], sync: true);
    $currentRow = (new Setting)->setRawAttributes(['key' => 'layout', 'value' => '4', 'value_version' => '2'], sync: true);

    expect($legacyRow->storedValueVersion())->toBe(1)
        ->and($currentRow->storedValueVersion())->toBe(2);
});
