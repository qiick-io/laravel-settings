<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Encryption\StringEncrypter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\ScopeRegistry;
use Qiick\Settings\SettingsReadCache;
use Qiick\Settings\Testing\ArraySettingsSchema;
use Qiick\Settings\UndecryptableSettingException;

uses(DatabaseMigrations::class);

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC', 'settings.encryption.accept_legacy' => true]);
    app(ScopeRegistry::class)->register('tenant');
    app()->instance('request-settings-schema', new ArraySettingsSchema([
        Definition::string('name')->scopes('instance', 'user', 'tenant'),
        Definition::string('token')->secret(),
        Definition::string('footer')->in('design'),
    ]));
    app()->tag('request-settings-schema', SettingsSchemaContract::class);
});

it('loads each group once per request without accessing the Laravel cache', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'from database']);
    Event::fake([CacheHit::class, CacheMissed::class, KeyWritten::class]);
    DB::enableQueryLog();

    try {
        expect($settings->string('name'))->toBe('from database')
            ->and($settings->all('app'))->toBe(['name' => 'from database']);
        Event::assertNotDispatched(CacheHit::class);
        Event::assertNotDispatched(CacheMissed::class);
        Event::assertNotDispatched(KeyWritten::class);
        expect(DB::getQueryLog())->toHaveCount(1);

        app()->forgetScopedInstances();
        expect(app(SettingsContract::class)->string('name'))->toBe('from database')
            ->and(DB::getQueryLog())->toHaveCount(2);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('refreshes a long-lived instance after five seconds', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'first', 'token' => 'first secret']);
    $this->travelTo('2026-12-01 10:00:00');
    expect($settings->string('name'))->toBe('first');
    // Another process writes, so nothing invalidates the memo of this instance.
    DB::table('settings')->where('key', 'name')->update(['value' => '"second"']);

    $this->travelTo('2026-12-01 10:00:04');
    expect($settings->string('name'))->toBe('first');

    $this->travelTo('2026-12-01 10:00:05');
    expect($settings->string('name'))->toBe('second');

    // The refreshed entry starts a new lifetime.
    DB::table('settings')->where('key', 'name')->update(['value' => '"third"']);
    $this->travelTo('2026-12-01 10:00:09');
    expect($settings->string('name'))->toBe('second');

    // A clock that is set back expires the entry too.
    $this->travelTo('2026-12-01 09:00:00');
    expect($settings->string('name'))->toBe('third');
});

it('refreshes a group at once when a long-lived instance asks for its revision', function (): void {
    $this->freezeTime();
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'first']);
    expect($settings->string('name'))->toBe('first');
    DB::table('settings')->update(['value' => '"second"', 'revision' => 2]);

    expect($settings->revision('app'))->toBe(2)
        ->and($settings->string('name'))->toBe('second');
});

it('invalidates only the requested read cache group and scope', function (): void {
    $this->freezeTime();
    $settings = app(SettingsContract::class);
    $tenant = ScopeRef::of('tenant', 'tenant-1');
    $settings->set(['name' => 'first', 'footer' => 'first']);
    $settings->set(['name' => 'first'], $tenant);

    expect($settings->string('name'))->toBe('first')
        ->and($settings->string('name', $tenant))->toBe('first')
        ->and($settings->string('footer'))->toBe('first');

    // Simulate a committed change from a separate process with its own memo.
    DB::table('settings')->update(['value' => '"second"']);

    SettingsReadCache::invalidateGroup('app');

    expect($settings->string('name'))->toBe('second')
        ->and($settings->string('name', $tenant))->toBe('first')
        ->and($settings->string('footer'))->toBe('first');

    SettingsReadCache::invalidateGroup('app', $tenant);

    expect($settings->string('name', $tenant))->toBe('second')
        ->and($settings->string('footer'))->toBe('first');
});

it('uses an existing value as soon as a new request starts with its key declared', function (): void {
    DB::table('settings')->insert(['scope' => 'instance', 'group' => 'app', 'key' => 'banner', 'value' => '"stored"', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00']);
    expect(app(SettingsContract::class)->all('app'))->toBe(['name' => null]);

    app()->forgetScopedInstances();
    app()->instance('request-settings-schema', new ArraySettingsSchema([
        Definition::string('name'),
        Definition::string('banner')->default('default'),
    ]));

    expect(app(SettingsContract::class)->string('banner'))->toBe('stored');
});

it('reuses a memo through rollback and refreshes it after the outer commit', function (): void {
    $settings = app(SettingsContract::class);
    $memo = app(SettingsGroupMemo::class);
    $scope = ScopeRef::instance();
    $settings->set(['name' => 'before']);
    $committed = $memo->rows($scope, 'app');
    DB::beginTransaction();

    try {
        $settings->set(['name' => 'aborted']);
        expect($settings->string('name'))->toBe('aborted')
            ->and($memo->rows($scope, 'app'))->not->toBe($committed);
    } finally {
        DB::rollBack();
    }

    expect($memo->rows($scope, 'app'))->toBe($committed)
        ->and($settings->string('name'))->toBe('before');

    DB::beginTransaction();

    try {
        $settings->set(['name' => 'after']);
        expect($settings->string('name'))->toBe('after');
        DB::commit();
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }

    expect($memo->rows($scope, 'app'))->not->toBe($committed)
        ->and($settings->string('name'))->toBe('after');
});

it('refreshes memoized values when reading the revision before an edit', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'initial memo']);
    expect($settings->string('name'))->toBe('initial memo');
    DB::table('settings')->where('key', 'name')->update(['value' => '"latest value"', 'revision' => 2]);

    expect($settings->revision('app'))->toBe(2)
        ->and($settings->forEdit('app')['name'])->toBe('latest value');
});

it('keeps the memo for one request and reads a direct update in the next request', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'previous request value']);
    expect($settings->string('name'))->toBe('previous request value');

    DB::table('settings')->where('key', 'name')->update(['value' => '"new request value"']);
    expect($settings->string('name'))->toBe('previous request value');

    app()->forgetScopedInstances();
    expect(app(SettingsContract::class)->string('name'))->toBe('new request value');
});

it('isolates groups by scope name, owner ID and group name', function (): void {
    $settings = app(SettingsContract::class);
    $user = ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b');
    $otherUser = ScopeRef::of('user', 'a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d');
    $tenant = ScopeRef::of('tenant', '42');
    $settings->set(['name' => 'user one'], $user);
    $settings->set(['name' => 'user two'], $otherUser);
    $settings->set(['name' => 'tenant one'], $tenant);
    $settings->set(['name' => 'instance', 'footer' => 'design']);

    expect($settings->string('name', $user))->toBe('user one')
        ->and($settings->string('name', $otherUser))->toBe('user two')
        ->and($settings->string('name', $tenant))->toBe('tenant one')
        ->and($settings->string('name'))->toBe('instance')
        ->and($settings->string('footer'))->toBe('design');
});

it('memoizes only ciphertext for secrets and clears encrypted values after commit', function (): void {
    $settings = app(SettingsContract::class);
    $settings->set(['token' => 'synthetic plaintext']);
    $ciphertext = DB::table('settings')->where('key', 'token')->value('value');
    $memo = app(SettingsGroupMemo::class);
    $scope = ScopeRef::instance();
    $rows = $memo->rows($scope, 'app');

    expect($settings->secret('token')->reveal())->toBe('synthetic plaintext')
        ->and($memo->rows($scope, 'app'))->toBe($rows)
        ->and($rows->get('token')->getRawOriginal('value'))->toBe($ciphertext)
        ->and(serialize($rows))->not->toContain('synthetic plaintext');

    $settings->forget('token');
    $tombstones = $memo->rows($scope, 'app');
    expect($settings->secret('token'))->toBeNull()
        ->and($memo->rows($scope, 'app'))->toBe($tombstones)
        ->and($tombstones->get('token')->getRawOriginal('value'))->toBeNull();
});

it('keeps invalid secret rows out of the memo', function (?string $encryption, string $value): void {
    app(SettingsContract::class)->set(['name' => 'public row before the invalid secret']);
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token', 'value' => $value, 'encryption' => $encryption,
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    $memo = app(SettingsGroupMemo::class);
    $scope = ScopeRef::instance();
    expect($memo->rows($scope, 'app'))->not->toBe($memo->rows($scope, 'app'))
        ->and(fn () => app(SettingsContract::class)->secret('token'))->toThrow(UndecryptableSettingException::class);
})->with([
    'unmarked plaintext' => [null, '"synthetic plaintext"'],
    'mislabeled plaintext' => ['laravel-v1', '"synthetic plaintext"'],
    'nonstring encrypted value' => ['laravel-v1', 'false'],
]);

it('keeps encrypted strings missing their encryption marker out of the memo', function (): void {
    $ciphertext = app(StringEncrypter::class)->encryptString('synthetic unmarked secret');
    DB::table('settings')->insert([
        'scope' => 'instance', 'group' => 'app', 'key' => 'token', 'value' => json_encode($ciphertext, JSON_THROW_ON_ERROR),
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);

    $memo = app(SettingsGroupMemo::class);
    $scope = ScopeRef::instance();
    expect($memo->rows($scope, 'app'))->not->toBe($memo->rows($scope, 'app'))
        ->and(fn () => app(SettingsContract::class)->secret('token'))->toThrow(UndecryptableSettingException::class);
});

it('memoizes declared values once despite undeclared, misgrouped or mis-scoped rows', function (string $key): void {
    $scope = ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b');
    $settings = app(SettingsContract::class);
    $settings->set(['name' => 'kept'], $scope);
    DB::table('settings')->insert([
        'scope' => 'user', 'scope_id' => $scope->id, 'group' => 'app', 'key' => $key, 'value' => '"synthetic ignored value"',
        'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
    ]);
    DB::enableQueryLog();

    try {
        for ($index = 0; $index < 5; $index++) {
            expect($settings->string('name', $scope))->toBe('kept');
        }

        expect(DB::getQueryLog())->toHaveCount(1)
            ->and($settings->all('app', $scope))->toBe(['name' => 'kept']);
        $memo = app(SettingsGroupMemo::class);
        $rows = $memo->rows($scope, 'app');
        expect($rows->keys()->all())->toBe(['name'])
            ->and(serialize($rows))->not->toContain('synthetic ignored value');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
})->with(['undeclared', 'footer', 'token']);
