<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Erasure\ErasureReport;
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
    $scope = ScopeRef::of('user', exporterPublicId());

    auth()->guard()->setUser(new GenericUser([
        'id' => exporterUserId(),
        'public_id' => exporterPublicId(),
    ]));

    app(SettingsContract::class)->set([
        'profile' => ['person' => ['Ada']],
        'token' => exporterPublicId(),
    ], $scope);

    auth()->forgetGuards();

    DB::table('settings')->where('scope', 'user')->where('scope_id', exporterPublicId())->update([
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

it('reads settings and revisions from the primary database for a person export', function (): void {
    $scope = ScopeRef::of('user', exporterPublicId());
    app(SettingsContract::class)->set(['profile' => ['theme' => 'dark']], $scope);
    $connection = DB::connection();
    $readPdo = $connection->getRawReadPdo();
    $connection->forgetRecordModificationState();
    $connection->setReadPdo(static fn () => throw new LogicException('Person exports must use the primary database.'));

    try {
        $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    } finally {
        $connection->setReadPdo($readPdo);
    }

    expect($export['settings']['rows'])->toHaveCount(1)
        ->and(json_decode($export['settings']['rows'][0]['value'], true))->toBe(['theme' => 'dark'])
        ->and($export['settings_group_revisions']['rows'])->toHaveCount(1)
        ->and($export['settings_group_revisions']['rows'][0]['revision'])->toBe(1);
});

it('X2: exports the person\'s own rows with a public scope ID and no internal IDs', function (): void {
    Date::setTestNow('2026-11-30 18:00:00 Asia/Tokyo');

    try {
        seedExporterSettings();
    } finally {
        Date::setTestNow();
    }

    DB::table('settings')->where('key', 'profile')->update(['updated_at' => '2026-11-30 09:30:00']);

    $rows = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId())['settings']['rows'];
    $profile = collect($rows)->firstWhere('key', 'profile');

    expect($rows)->toHaveCount(2)
        ->and($profile)->not->toBeNull()
        ->and($profile['scope'])->toBe('user')
        ->and($profile['scope_id'])->toBe(exporterPublicId())
        ->and($profile['group'])->toBe('app')
        ->and($profile['is_secret'])->toBeFalse()
        ->and(json_decode($profile['value'], true))->toBe(['person' => ['Ada']])
        ->and(json_decode($profile['metadata'], true))->toBe(['person' => exporterPublicId()])
        ->and($profile['revision'])->toBe(1)
        ->and($profile['created_at'])->toBe('2026-11-30T09:00:00Z')
        ->and($profile['updated_at'])->toBe('2026-11-30T09:30:00Z')
        ->and($profile['updated_by'])->toBe(exporterPublicId())
        ->and($profile)->not->toHaveKey('id');
});

it('exports the revision of each of the person\'s groups, narrowed to an organisation', function (): void {
    seedExporterSettings();
    $organisationId = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    $settings = app(SettingsContract::class);
    $settings->set(['profile' => ['second']], ScopeRef::of('user', exporterPublicId()));
    $settings->set(['profile' => ['member']], ScopeRef::of('user', exporterPublicId(), $organisationId));
    $settings->set(['profile' => ['other']], ScopeRef::of('user', 'f8c6c069-4527-41da-9483-c65bbdad5d6b'));
    $own = ['scope' => 'user', 'scope_id' => exporterPublicId()];
    $inOrganisation = [...$own, 'organisation_id' => $organisationId, 'group' => 'app', 'revision' => 1];

    $exporter = app(SettingsExporter::class);
    expect($exporter->export(exporterUserId(), strtoupper(exporterPublicId()))['settings_group_revisions'])->toBe(['basis' => 'observed', 'rows' => [
        [...$own, 'organisation_id' => null, 'group' => 'app', 'revision' => 2],
        [...$own, 'organisation_id' => null, 'group' => 'credentials', 'revision' => 1],
        $inOrganisation,
    ]])
        ->and($exporter->export(exporterUserId(), exporterPublicId(), organisationId: strtoupper($organisationId))['settings_group_revisions']['rows'])
        ->toBe([$inOrganisation]);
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
    DB::table('settings')->where('key', 'authored_by_subject_org')->update(['organisation_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee']);

    $rows = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId())['settings']['rows'];
    $keys = array_column($rows, 'key');
    $authored = collect($rows)->firstWhere('key', 'authored_by_subject');
    $organisationAuthored = collect($rows)->firstWhere('key', 'authored_by_subject_org');

    expect($keys)->toContain('profile', 'token', 'authored_by_subject', 'authored_by_subject_org')
        ->and($keys)->not->toContain('authored_by_other')
        ->and($authored)->toBe([
            'scope' => 'instance',
            'scope_id' => '',

            'organisation_id' => null,

            'group' => 'app',

            'key' => 'authored_by_subject',
            'updated_at' => '2026-11-30T00:00:00Z',
        ])
        ->and($organisationAuthored)->toBe([
            'scope' => 'organisation',
            'scope_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',

            'organisation_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee',

            'group' => 'app',

            'key' => 'authored_by_subject_org',
            'updated_at' => '2026-11-30T00:00:00Z',
        ]);
});

it('X4: lists the memo store empty without reading it and changes nothing', function (): void {
    seedExporterSettings();

    $memo = app(SettingsGroupMemo::class);
    $memoCount = $memo->countScope('user', exporterPublicId());
    $before = DB::table('settings')->orderBy('id')->get()->toArray();
    Event::fake([SubjectErasedEvent::class]);

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());

    // The memo holds a copy of the profile row, but durable data comes from the table only.
    expect($memoCount)->toBeGreaterThan(0)
        ->and($export['cache:settings'])->toBe(['basis' => 'observed', 'rows' => []])
        ->and(DB::table('settings')->orderBy('id')->get()->toArray())->toEqual($before)
        ->and($memo->countScope('user', exporterPublicId()))->toBe($memoCount);

    Event::assertNotDispatched(SubjectErasedEvent::class);
});

it('X5: emits only scalar or null cells, with values and metadata as JSON text', function (): void {
    seedExporterSettings();
    $scope = ScopeRef::of('user', exporterPublicId());
    app(SettingsContract::class)->set(['alpha' => ['Zoë/first', 1.0], 'zulu' => null], $scope);
    DB::table('settings')->where('key', 'alpha')->update(['metadata' => '{"emptyObject":{}}']);
    DB::table('settings')->where('key', 'zulu')->update(['metadata' => '[]']);
    DB::table('settings')->insert([
        'scope' => 'instance', 'scope_id' => '', 'group' => 'app', 'key' => 'authored_by_subject',
        'value' => '"subject"', 'revision' => 1, 'updated_by' => exporterPublicId(),
        'created_at' => '2026-11-30 00:00:00', 'updated_at' => '2026-11-30 00:00:00',
    ]);

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    $rows = collect($export['settings']['rows'])->keyBy('key');
    $cells = collect($export['settings']['rows'])->flatten(1);

    expect($rows)->toHaveCount(5)
        ->and($cells->every(static fn (mixed $cell): bool => $cell === null || is_scalar($cell)))->toBeTrue()
        // Spacing is the database engine's, so compare the decoded documents.
        ->and(json_decode($rows['alpha']['value']))->toBe(['Zoë/first', 1.0])
        ->and(json_decode($rows['alpha']['metadata'])->emptyObject)->toBeInstanceOf(stdClass::class)
        // A null setting is stored as SQL NULL; `is_secret` tells it apart from a withheld secret.
        ->and($rows['zulu']['value'])->toBeNull()
        ->and($rows['zulu']['is_secret'])->toBeFalse()
        ->and($rows['zulu']['metadata'])->toBe('[]')
        ->and($rows['token']['value'])->toBeNull()
        ->and($rows['token']['is_secret'])->toBeTrue();
});

it('X13: keeps stored numbers beyond PHP\'s integer and float range as they are stored', function (string $number): void {
    seedExporterSettings();
    DB::table('settings')->where('key', 'profile')->update(['value' => '{"count":'.$number.'}', 'metadata' => $number]);

    $profile = collect(app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId())['settings']['rows'])
        ->firstWhere('key', 'profile');

    expect($profile['value'])->toBe('{"count":'.$number.'}')
        ->and($profile['metadata'])->toBe($number);
})->with(['integer above PHP_INT_MAX' => ['9223372036854775809'], 'number above the float range' => ['1e400']])->skip(
    // MySQL stores such numbers as doubles or refuses them; SQLite keeps the text.
    fn (): bool => DB::connection()->getDriverName() !== 'sqlite',
    'Only SQLite stores these numbers verbatim in a JSON column.',
);

it('X14: withholds stored text that is not valid JSON, so the export still serialises', function (string $stored): void {
    seedExporterSettings();
    DB::table('settings')->where('key', 'profile')->update(['value' => $stored, 'metadata' => $stored]);

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    $profile = collect($export['settings']['rows'])->firstWhere('key', 'profile');

    expect($profile['value'])->toBeNull()
        ->and($profile['metadata'])->toBeNull()
        ->and($profile['is_secret'])->toBeFalse()
        ->and(json_encode($export))->toBeString();
})->with(['malformed JSON' => ['{"person":'], 'invalid UTF-8 in a JSON string' => ["\"\xB1\x31\""]])->skip(
    fn (): bool => DB::connection()->getDriverName() !== 'sqlite',
    'Only SQLite accepts invalid JSON in a JSON column.',
);

it('X6: narrows to one organisation and refuses invalid identifiers', function (): void {
    seedExporterSettings();
    $organisation = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
    app(SettingsContract::class)->set(['profile' => ['person' => ['Ada at work']]], ScopeRef::of('user', exporterPublicId(), $organisation));
    $exporter = app(SettingsExporter::class);
    $organisationRows = $exporter->export(exporterUserId(), exporterPublicId(), organisationId: strtoupper($organisation))['settings']['rows'];
    $allRows = $exporter->export(exporterUserId(), exporterPublicId())['settings']['rows'];

    expect(array_column($organisationRows, 'organisation_id'))->toBe([$organisation])
        ->and(json_decode($organisationRows[0]['value'], true))->toBe(['person' => ['Ada at work']])
        ->and(count($allRows))->toBe(count($organisationRows) + 2)
        ->and(fn () => $exporter->export(exporterUserId(), exporterPublicId(), organisationId: 'not-a-uuid'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $exporter->export(exporterUserId(), 'not-a-uuid'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $exporter->export(exporterUserId(), exporterPublicId(), [123]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $exporter->export(exporterUserId(), exporterPublicId(), ['not-a-uuid']))
        ->toThrow(InvalidArgumentException::class);
});

it('X7: normalises an uppercase public UUID before matching authors', function (): void {
    seedExporterSettings();

    $rows = app(SettingsExporter::class)->export(exporterUserId(), strtoupper(exporterPublicId()))['settings']['rows'];

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['scope_id'])->toBe(exporterPublicId())
        ->and($rows[0]['updated_by'])->toBe(exporterPublicId());
});

it('X8: discloses own secrets without ciphertext and never emits another person\'s authorship', function (): void {
    $scope = ScopeRef::of('user', exporterPublicId());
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
        'scope' => 'user', 'scope_id' => exporterPublicId(), 'group' => 'app', 'key' => 'other_author',
        'value' => '"third-party"', 'revision' => 1, 'updated_by' => $otherPublicId,
        'created_at' => $timestamp, 'updated_at' => $timestamp,
    ]);

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    $rows = $export['settings']['rows'];
    $token = collect($rows)->firstWhere('key', 'token');
    $otherAuthor = collect($rows)->firstWhere('key', 'other_author');

    expect(array_column($rows, 'key'))->toBe(['aaa_secret', 'other_author', 'profile', 'token'])
        ->and($token['value'])->toBeNull()
        ->and($token['is_secret'])->toBeTrue()
        ->and($token['metadata'])->toBeNull()
        ->and($token)->not->toHaveKey('encryption')
        ->and($otherAuthor['value'])->toBe('"third-party"')
        ->and($otherAuthor['is_secret'])->toBeFalse()
        ->and($otherAuthor['updated_by'])->toBeNull()
        ->and($otherAuthor['scope_id'])->toBe(exporterPublicId());
});

it('X11: exports a declared secret stored without its marker as a secret, never in plaintext', function (): void {
    $timestamp = '2026-12-01 00:00:00';
    DB::table('settings')->insert([
        'scope' => 'user', 'scope_id' => exporterPublicId(), 'group' => 'credentials', 'key' => 'token',
        'value' => '"legacy-plaintext-secret"', 'encryption' => null, 'revision' => 1,
        'metadata' => '{"token_digest":"synthetic-digest"}',
        'created_at' => $timestamp, 'updated_at' => $timestamp,
    ]);

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    $json = json_encode($export, JSON_THROW_ON_ERROR);
    $token = collect($export['settings']['rows'])->firstWhere('key', 'token');

    expect($token['value'])->toBeNull()
        ->and($token['is_secret'])->toBeTrue()
        ->and($token['metadata'])->toBeNull()
        ->and($json)->not->toContain('legacy-plaintext-secret')
        ->and($json)->not->toContain('synthetic-digest');
});

it('X12: omits product metadata from a marked secret row, so a digest cannot leak', function (): void {
    seedExporterSettings();
    DB::table('settings')->where('key', 'token')->update(['metadata' => '{"token_digest":"synthetic-digest"}']);

    $export = app(SettingsExporter::class)->export(exporterUserId(), exporterPublicId());
    $profile = collect($export['settings']['rows'])->firstWhere('key', 'profile');

    expect(json_encode($export, JSON_THROW_ON_ERROR))->not->toContain('synthetic-digest')
        ->and(json_decode($profile['metadata'], true))->toBe(['person' => exporterPublicId()]);
});

it('X9: accepts other validated public IDs without exporting another person\'s scope', function (): void {
    seedExporterSettings();

    DB::table('settings')->insert([
        'scope' => 'user', 'scope_id' => 'a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d', 'group' => 'app', 'key' => 'unrelated',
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

it('X10: reduces rows authored by the person outside their own scope to public fields', function (): void {
    seedExporterSettings();
    $timestamp = '2026-11-30 00:00:00';
    $customScopeId = 'bbbbbbbb-cccc-4ddd-8eee-ffffffffffff';

    DB::table('settings')->insert([
        [
            'scope' => 'user', 'scope_id' => 'a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d', 'group' => 'app', 'key' => 'private_setting',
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

        'organisation_id' => null,

        'group' => 'app',

        'key' => 'private_setting',
        'updated_at' => '2026-11-30T00:00:00Z',
    ])
        ->and($customScope)->toBe([
            'scope' => 'team',
            'scope_id' => null,

            'organisation_id' => null,

            'group' => 'app',

            'key' => 'custom_scope_setting',
            'updated_at' => '2026-11-30T00:00:00Z',
        ])
        ->and($internalScope)->toBe([
            'scope' => 'team',
            'scope_id' => null,

            'organisation_id' => null,

            'group' => 'app',

            'key' => 'internal_scope_setting',
            'updated_at' => '2026-11-30T00:00:00Z',
        ])
        ->and($json)->not->toContain('another-user')
        ->and($json)->not->toContain('a6b5c4d3-e2f1-4a0b-9c8d-7e6f5a4b3c2d')
        ->and($json)->not->toContain(exporterUserId())
        ->and($json)->not->toContain($customScopeId)
        ->and($json)->not->toContain('third-party-secret')
        ->and($json)->not->toContain('custom-secret')
        ->and($json)->not->toContain('internal-secret');
});
