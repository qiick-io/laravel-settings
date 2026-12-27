<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\Erasure\SettingsEraser;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Testing\ArraySettingsSchema;
use Qiick\Standards\Erasure\Support\ErasureFixture;
use Qiick\Standards\Erasure\Support\ErasurePerson;

/** Seeds global user settings and their in-process request memo. The package uses no cache backend, disks or extra connections. */
return new class implements ErasureFixture
{
    public function packageName(): string
    {
        return 'qiick/laravel-settings';
    }

    public function eraserClass(): string
    {
        return SettingsEraser::class;
    }

    public function connectionName(): ?string
    {
        return null;
    }

    public function tables(): array
    {
        return [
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
    }

    public function retainedCleartextColumns(): array
    {
        return [];
    }

    public function diskPaths(ErasurePerson $person): array
    {
        return [];
    }

    public function additionalConnections(): array
    {
        return [];
    }

    public function makePerson(): ErasurePerson
    {
        return ErasurePerson::fresh('settings-user-'.Str::lower(Str::random(12)));
    }

    public function seed(ErasurePerson $person, ?string $organisationId): void
    {
        if (! app()->bound('fleet-erasure-settings-schema')) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.cipher' => 'AES-256-CBC']);
            app()->instance('fleet-erasure-settings-schema', new ArraySettingsSchema([
                Definition::json('profile')->scopes('user'),
                Definition::string('token')->in('credentials')->scopes('user')->secret(),
            ]));
            app()->tag('fleet-erasure-settings-schema', SettingsSchemaContract::class);
        }

        $settings = app(SettingsContract::class);
        $scope = ScopeRef::of('user', $person->userPublicId, $organisationId);
        // The person writes their own settings, so updated_by holds their public ID.
        auth()->guard()->setUser(new GenericUser(['id' => $person->userId, 'public_id' => $person->userPublicId]));
        $settings->set([
            'profile' => ['person' => $person->searchableValues()],
            'token' => $person->userPublicId,
        ], $scope);
        auth()->forgetGuards();
        DB::table('settings')->where('scope', 'user')->where('scope_id', $scope->id)->where('organisation_key', $scope->organisationKey())->update([
            'metadata' => json_encode(['person' => $person->userPublicId], JSON_THROW_ON_ERROR),
        ]);
        $settings->array('profile', $scope);
        $settings->secret('token', $scope);
    }

    public function supportsOrganisationScope(): bool
    {
        return true;
    }

    public function organisationScopedTables(): array
    {
        return ['settings', 'settings_group_revisions'];
    }

    public function cacheKeys(ErasurePerson $person): array
    {
        return [];
    }

    public function call(Closure $erase): object
    {
        return $erase();
    }
};
