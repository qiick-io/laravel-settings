<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Erasure\ErasureReport;
use Qiick\Settings\Erasure\OrganisationScopeUnsupportedException;
use Qiick\Settings\Erasure\SettingsEraser;
use Qiick\Settings\Events\SubjectErasedEvent;
use Qiick\Settings\Export\SettingsExporter;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Testing\ArraySettingsSchema;

uses(DatabaseMigrations::class);

function exporterUserId(): string
{
    return 'settings-user-1234';
}

function exporterPublicId(): string
{
    return 'e8c6c069-4527-41da-9483-c65bbdad5d6b';
}

/**
 * Seeds a person's settings through the public API. Reading `profile` and `token` fills
 * the in-process memo, and the direct metadata update stands in for product metadata.
 */
function seedExporterSettings(): void
{
    $scope = ScopeRef::of('user', exporterUserId());

    auth()->guard()->setUser(new GenericUser([
        'id' => exporterUserId(),
        'public_id' => exporterPublicId(),
    ]));

    app(SettingsContract::class)->set([
        'profile' => ['person' => ['Ada']],
        'token' => exporterPublicId(),
    ], $scope);

    auth()->forgetGuards();

    DB::table('settings')->where('scope', 'user')->where('scope_id', exporterUserId())->update([
        'metadata' => json_encode(['person' => exporterPublicId()], JSON_THROW_ON_ERROR),
    ]);

    app(SettingsContract::class)->array('profile', $scope);
    app(SettingsContract::class)->secret('token', $scope);
}

beforeEach(function (): void {
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
    app()->instance('f37-settings-schema', new ArraySettingsSchema([
        Definition::json('profile')->scopes('user'),
        Definition::string('token')->in('credentials')->scopes('user')->secret(),
        Definition::json('alpha')->in('alpha')->scopes('user'),
        Definition::string('aaa_secret')->in('alpha')->scopes('user')->secret(),
        Definition::json('zulu')->in('zeta')->scopes('user'),
        Definition::json('0')->in('0')->scopes('user'),
    ]));
    app()->tag('f37-settings-schema', SettingsSchemaContract::class);
});

it('X1: exports exactly the stores the eraser covers', function (): void {
    seedExporterSettings();

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    $report = app(SettingsEraser::class)->erase(
        exporterUserId(),
        exporterPublicId(),
        SettingsEraser::DELETE,
        dryRun: true,
    );

    expect($report)->toBeInstanceOf(ErasureReport::class)
        ->and(array_keys($export))->toBe(array_keys($report->stores))
        ->and($export['settings']['basis'])->toBe('observed')
        ->and($export['cache:settings']['basis'])->toBe('observed');
});

it('X2: exports the person\'s own rows with a public scope ID and no internal IDs', function (): void {
    seedExporterSettings();

    $rows = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId())['settings']['rows'];
    $profile = collect($rows)->firstWhere('key', 'profile');

    expect($rows)->toHaveCount(2)
        ->and($profile)->not->toBeNull()
        ->and($profile['scope'])->toBe('user')
        ->and($profile['scope_id'])->toBe(exporterPublicId())
        ->and($profile['group'])->toBe('app')
        ->and($profile['secret'])->toBeFalse()
        ->and(json_decode((string) $profile['value'], true, 512, JSON_THROW_ON_ERROR))->toBe(['person' => ['Ada']])
        ->and(json_decode((string) $profile['metadata'], true, 512, JSON_THROW_ON_ERROR))->toBe(['person' => exporterPublicId()])
        ->and($profile['revision'])->toBe(1)
        ->and($profile['created_at'])->toBeString()
        ->and($profile['updated_at'])->toBeString()
        ->and($profile['updated_by'])->toBe(exporterPublicId())
        ->and($profile)->not->toHaveKey('id');
});

it('X3: reduces rows the person authored elsewhere without exporting their values', function (): void {
    seedExporterSettings();
    $timestamp = '2026-11-30 00:00:00';
    DB::table('settings')->insert([
        [
            'scope' => 'instance', 'scope_id' => '', 'group' => 'app', 'key' => 'authored_by_subject',
            'value' => '"subject"', 'metadata' => '{"owner":"instance"}', 'revision' => 7,
            'updated_by' => exporterPublicId(), 'created_at' => $timestamp, 'updated_at' => $timestamp,
        ],
        [
            'scope' => 'instance', 'scope_id' => '', 'group' => 'app', 'key' => 'authored_by_other',
            'value' => '"other"', 'metadata' => null, 'revision' => 1, 'updated_by' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'created_at' => $timestamp, 'updated_at' => $timestamp,
        ],
        [
            'scope' => 'organisation', 'scope_id' => 'AAAAAAAA-BBBB-4CCC-8DDD-EEEEEEEEEEEE', 'group' => 'app', 'key' => 'authored_by_subject_org',
            'value' => '"organisation"', 'metadata' => null, 'revision' => 2, 'updated_by' => exporterPublicId(),
            'created_at' => $timestamp, 'updated_at' => $timestamp,
        ],
    ]);

    $rows = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId())['settings']['rows'];
    $keys = array_column($rows, 'key');
    $authored = collect($rows)->firstWhere('key', 'authored_by_subject');
    $organisationAuthored = collect($rows)->firstWhere('key', 'authored_by_subject_org');

    expect($keys)->toContain('profile', 'token', 'authored_by_subject', 'authored_by_subject_org')
        ->and($keys)->not->toContain('authored_by_other')
        ->and($authored)->toBe([
            'scope' => 'instance',
            'scope_id' => '',
            'group' => 'app',
            'key' => 'authored_by_subject',
            'updated_at' => $timestamp,
        ])
        ->and($organisationAuthored)->toBe([
            'scope' => 'organisation',
            'scope_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',
            'group' => 'app',
            'key' => 'authored_by_subject_org',
            'updated_at' => $timestamp,
        ]);
});

it('X4: reads the memo and changes neither the table nor the memo', function (): void {
    seedExporterSettings();

    $memo = app(SettingsGroupMemo::class);
    $memoCount = $memo->countScope('user', exporterUserId());
    $before = DB::table('settings')->orderBy('id')->get()->toArray();
    Event::fake([SubjectErasedEvent::class]);

    $rows = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId())['cache:settings']['rows'];

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['group'])->toBe('app')
        ->and($rows[0]['key'])->toBe('profile')
        // MySQL's JSON column returns whitespace-normalised text; compare the value, not its bytes.
        ->and(json_decode((string) $rows[0]['value'], true, 512, JSON_THROW_ON_ERROR))->toBe(['person' => ['Ada']])
        ->and(DB::table('settings')->orderBy('id')->get()->toArray())->toEqual($before)
        ->and($memo->countScope('user', exporterUserId()))->toBe($memoCount);

    Event::assertNotDispatched(SubjectErasedEvent::class);
});

it('X5: returns JSON-encodable rows of scalar values', function (): void {
    seedExporterSettings();

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    $json = json_encode($export, JSON_THROW_ON_ERROR);

    expect(json_decode($json, true, 512, JSON_THROW_ON_ERROR))->toBe($export);

    foreach ($export as $store) {
        foreach ($store['rows'] as $row) {
            foreach ($row as $value) {
                expect(is_scalar($value) || $value === null)->toBeTrue();
            }
        }
    }
});

it('X6: refuses unsupported scopes and invalid public identifiers', function (): void {
    $exporter = app(SettingsExporter::class);

    expect(fn () => $exporter->export(exporterUserId(), exporterPublicId(), organisationId: 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'))
        ->toThrow(OrganisationScopeUnsupportedException::class)
        ->and(fn () => $exporter->export(exporterUserId(), 'not-a-uuid'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $exporter->export(exporterUserId(), exporterPublicId(), [123]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $exporter->export(exporterUserId(), exporterPublicId(), ['not-a-uuid']))
        ->toThrow(InvalidArgumentException::class);
});

it('X7: memo export sorts groups and keys, skips secrets and keeps numeric identifiers as strings', function (): void {
    $scope = ScopeRef::of('user', exporterUserId());

    auth()->guard()->setUser(new GenericUser([
        'id' => exporterUserId(),
        'public_id' => exporterPublicId(),
    ]));

    $settings = app(SettingsContract::class);
    $settings->set([
        'alpha' => ['a' => 1],
        'zulu' => ['z' => 2],
        '0' => ['zero' => true],
        'aaa_secret' => 'top-secret',
    ], $scope);
    $settings->array('alpha', $scope);
    $settings->array('zulu', $scope);
    $settings->array('0', $scope);
    $settings->secret('aaa_secret', $scope);

    auth()->forgetGuards();

    // MySQL's JSON column returns whitespace-normalised text; compare the values, not their bytes.
    $exportedRows = array_map(
        static fn (array $row): array => [
            ...$row,
            'value' => json_decode((string) $row['value'], true, 512, JSON_THROW_ON_ERROR),
        ],
        app(SettingsGroupMemo::class)->exportScope('user', exporterUserId()),
    );

    expect($exportedRows)->toBe([
        ['group' => '0', 'key' => '0', 'value' => ['zero' => true]],
        ['group' => 'alpha', 'key' => 'alpha', 'value' => ['a' => 1]],
        ['group' => 'zeta', 'key' => 'zulu', 'value' => ['z' => 2]],
    ]);
});

it('X8: normalises an uppercase public UUID before matching authors', function (): void {
    seedExporterSettings();

    $rows = app(SettingsExporter::class)->export(exporterUserId(), strtoupper(exporterPublicId()))['settings']['rows'];

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['scope_id'])->toBe(exporterPublicId())
        ->and($rows[0]['updated_by'])->toBe(exporterPublicId());
});

it('X9: discloses own secrets without ciphertext and never emits another person\'s authorship', function (): void {
    $scope = ScopeRef::of('user', exporterUserId());
    $otherPublicId = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    $timestamp = '2026-11-30 00:00:00';

    auth()->guard()->setUser(new GenericUser([
        'id' => exporterUserId(),
        'public_id' => exporterPublicId(),
    ]));

    $settings = app(SettingsContract::class);
    $settings->set(['aaa_secret' => 'top-secret'], $scope);
    $settings->secret('aaa_secret', $scope);

    auth()->forgetGuards();
    seedExporterSettings();

    DB::table('settings')->insert([
        'scope' => 'user', 'scope_id' => exporterUserId(), 'group' => 'app', 'key' => 'other_author',
        'value' => '"third-party"', 'revision' => 1, 'updated_by' => $otherPublicId,
        'created_at' => $timestamp, 'updated_at' => $timestamp,
    ]);

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    $rows = $export['settings']['rows'];
    $token = collect($rows)->firstWhere('key', 'token');
    $otherAuthor = collect($rows)->firstWhere('key', 'other_author');

    expect(array_column($rows, 'key'))->toBe(['aaa_secret', 'other_author', 'profile', 'token'])
        ->and($token['secret'])->toBeTrue()
        ->and($token['value'])->toBeNull()
        ->and($token['metadata'])->toBeString()
        ->and($token)->not->toHaveKey('encryption')
        ->and($otherAuthor['updated_by'])->toBeNull()
        ->and($otherAuthor['scope_id'])->toBe(exporterPublicId());
});

it('X10: accepts other validated public IDs without exporting another person\'s scope', function (): void {
    seedExporterSettings();

    DB::table('settings')->insert([
        'scope' => 'user', 'scope_id' => 'another-user', 'group' => 'app', 'key' => 'unrelated',
        'value' => '"private"', 'revision' => 1,
        'created_at' => '2026-11-30 00:00:00', 'updated_at' => '2026-11-30 00:00:00',
    ]);

    $rows = app(SettingsExporter::class)->export(
        exporterUserId(),
        exporterPublicId(),
        [exporterPublicId(), 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'],
    )['settings']['rows'];

    expect(array_column($rows, 'key'))->toBe(['profile', 'token']);
});

it('X11: reduces rows authored by the person outside their own scope to public fields', function (): void {
    seedExporterSettings();
    $timestamp = '2026-11-30 00:00:00';
    $customScopeId = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';

    DB::table('settings')->insert([
        [
            'scope' => 'user', 'scope_id' => 'another-user', 'group' => 'app', 'key' => 'private_setting',
            'value' => '"third-party-secret"', 'metadata' => '{"owner":"another-user"}', 'revision' => 9,
            'updated_by' => exporterPublicId(), 'created_at' => $timestamp, 'updated_at' => $timestamp,
        ],
        [
            'scope' => 'team', 'scope_id' => $customScopeId, 'group' => 'app', 'key' => 'custom_scope_setting',
            'value' => '"custom-secret"', 'metadata' => null, 'revision' => 4,
            'updated_by' => exporterPublicId(), 'created_at' => $timestamp, 'updated_at' => $timestamp,
        ],
        [
            'scope' => 'team', 'scope_id' => exporterUserId(), 'group' => 'app', 'key' => 'internal_scope_setting',
            'value' => '"internal-secret"', 'metadata' => null, 'revision' => 5,
            'updated_by' => exporterPublicId(), 'created_at' => $timestamp, 'updated_at' => $timestamp,
        ],
    ]);

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    $rows = $export['settings']['rows'];
    $authored = collect($rows)->firstWhere('key', 'private_setting');
    $customScope = collect($rows)->firstWhere('key', 'custom_scope_setting');
    $internalScope = collect($rows)->firstWhere('key', 'internal_scope_setting');
    $json = json_encode($export, JSON_THROW_ON_ERROR);

    expect($authored)->toBe([
        'scope' => 'user',
        'scope_id' => null,
        'group' => 'app',
        'key' => 'private_setting',
        'updated_at' => $timestamp,
    ])
        ->and($customScope)->toBe([
            'scope' => 'team',
            'scope_id' => null,
            'group' => 'app',
            'key' => 'custom_scope_setting',
            'updated_at' => $timestamp,
        ])
        ->and($internalScope)->toBe([
            'scope' => 'team',
            'scope_id' => null,
            'group' => 'app',
            'key' => 'internal_scope_setting',
            'updated_at' => $timestamp,
        ])
        ->and($json)->not->toContain('another-user')
        ->and($json)->not->toContain(exporterUserId())
        ->and($json)->not->toContain($customScopeId)
        ->and($json)->not->toContain('third-party-secret')
        ->and($json)->not->toContain('custom-secret')
        ->and($json)->not->toContain('internal-secret');
});
