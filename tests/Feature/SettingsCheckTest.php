<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Laravel\SettingsServiceProvider;

it('registers the settings deploy check in Artisan', function (): void {
    $this->artisan('migrate')->assertSuccessful();

    try {
        $this->artisan('settings:check')
            ->expectsOutput('Settings configuration and table are ready.')
            ->assertExitCode(0);
    } finally {
        $this->artisan('migrate:rollback')->assertSuccessful();
    }
});

it('reports when the settings table is missing', function (): void {
    $this->artisan('settings:check')
        ->expectsOutput('The settings table is missing.')
        ->expectsOutputToContain('https://github.com/qiick-io/laravel-settings/blob/develop/UPGRADING.md')
        ->doesntExpectOutputToContain('migrate:fresh')
        ->assertExitCode(1);
});

it('reports a beta settings table without the current columns', function (): void {
    Schema::create('settings', static fn (Blueprint $table) => $table->id());

    try {
        $this->artisan('settings:check')
            ->expectsOutputToContain('Column [settings.organisation_id] is missing')
            ->expectsOutputToContain('UPGRADING.md')
            ->assertExitCode(1);
    } finally {
        Schema::drop('settings');
    }
})->group('schema-validation');

it('reports when the write locks table is missing', function (): void {
    $this->artisan('migrate')->assertSuccessful();

    try {
        Schema::drop('settings_write_locks');

        $this->artisan('settings:check')
            ->expectsOutput('The settings write locks table is missing.')
            ->doesntExpectOutputToContain('has an ID outside')
            ->assertExitCode(1);
    } finally {
        $this->artisan('migrate:rollback')->assertSuccessful();
    }
});

it('rejects live schema drift after the migration was recorded', function (Closure $change, string $diagnostic): void {
    $this->artisan('migrate')->assertSuccessful();

    try {
        $change();

        $this->artisan('settings:check')
            ->expectsOutputToContain($diagnostic)
            ->expectsOutputToContain('UPGRADING.md')
            ->assertExitCode(1);
    } finally {
        $this->artisan('migrate:rollback')->assertSuccessful();
    }
})->with([
    'nullability' => [
        static fn () => Schema::table('settings', static fn (Blueprint $table) => $table->dateTime('created_at')->nullable()->change()),
        'Column [settings.created_at] must be NOT NULL',
    ],
    'nullable value' => [
        static fn () => Schema::table('settings', static fn (Blueprint $table) => $table->json('metadata')->nullable(false)->change()),
        'Column [settings.metadata] must allow NULL',
    ],
    'wrong date type' => [
        static fn () => Schema::table('settings', static fn (Blueprint $table) => $table->string('updated_at')->change()),
        'Column [settings.updated_at] must have type_name',
    ],
    'database date default' => [
        static fn () => Schema::table('settings', static fn (Blueprint $table) => $table->dateTime('created_at')->useCurrent()->change()),
        'Column [settings.created_at] must have no database default',
    ],
    'plain organisation key' => [
        static function (): void {
            Schema::table('settings', static fn (Blueprint $table) => $table->dropUnique('settings_scope_unique'));
            Schema::table('settings', static fn (Blueprint $table) => $table->dropColumn('organisation_key'));
            Schema::table('settings', static fn (Blueprint $table) => $table->string('organisation_key', 36)->nullable());
        },
        'Column [settings.organisation_key] must have generation [stored]',
    ],
    'narrow encryption marker' => [
        static function (): void {
            Schema::table('settings', static fn (Blueprint $table) => $table->dropColumn('encryption'));
            DB::statement('ALTER TABLE settings ADD COLUMN encryption VARCHAR(64) NULL');
        },
        'Column [settings.encryption] must hold at least 255 characters',
    ],
    'wrong encryption marker type' => [
        static function (): void {
            Schema::table('settings', static fn (Blueprint $table) => $table->dropColumn('encryption'));
            Schema::table('settings', static fn (Blueprint $table) => $table->integer('encryption')->nullable());
        },
        'Column [settings.encryption] must have type_name [varchar]',
    ],
    'narrow configured scope identifier' => [
        static function (): void {
            DB::statement("ALTER TABLE settings ADD COLUMN scope_ref VARCHAR(36) NOT NULL DEFAULT ''");
            config(['settings.columns.scope_id' => 'scope_ref', 'settings.migrations.load' => false]);
        },
        'Column [settings.scope_ref] must hold at least 64 characters',
    ],
    'unique key' => [
        static fn () => Schema::table('settings', static function (Blueprint $table): void {
            $table->dropUnique('settings_scope_unique');
            $table->index(['scope', 'scope_id', 'organisation_key', 'group', 'key']);
        }),
        'Missing unique index on [settings.scope, scope_id, organisation_key, group, key]',
    ],
    'index' => [
        static fn () => Schema::table('settings', static fn (Blueprint $table) => $table->dropIndex('settings_updated_by_index')),
        'Missing index on [settings.updated_by]',
    ],
    'missing group revisions table' => [
        static fn () => Schema::drop('settings_group_revisions'),
        'The settings group revisions table is missing. Run php artisan migrate.',
    ],
    'group revisions primary key' => [
        static function (): void {
            Schema::drop('settings_group_revisions');
            Schema::create('settings_group_revisions', static function (Blueprint $table): void {
                $table->string('scope', 32);
                $table->string('scope_id', 64);
                $table->string('organisation_key', 36)->index();
                $table->string('group', 64);
                $table->unsignedInteger('revision');
                $table->unsignedInteger('generation')->default(0);
            });
        },
        'Missing primary index on [settings_group_revisions.scope, scope_id, organisation_key, group]',
    ],
    'primary key' => [
        static function (): void {
            Schema::drop('settings_write_locks');
            Schema::create('settings_write_locks', static fn (Blueprint $table) => $table->unsignedTinyInteger('id'));
        },
        'Missing primary index on [settings_write_locks.id]',
    ],
])->group('schema-validation');

it('accepts a configured scope identifier and the minimum encryption width', function (): void {
    $this->artisan('migrate')->assertSuccessful();

    try {
        Schema::table('settings', static fn (Blueprint $table) => $table->renameColumn('scope_id', 'scope_ref'));
        config(['settings.columns.scope_id' => 'scope_ref', 'settings.migrations.load' => false]);
        Schema::table('settings', static fn (Blueprint $table) => $table->dropColumn('encryption'));
        DB::statement('ALTER TABLE settings ADD COLUMN encryption VARCHAR(255) NULL');

        $this->artisan('settings:check')->assertSuccessful();
    } finally {
        $this->artisan('migrate:rollback')->assertSuccessful();
    }
});

it('rejects a PAD SPACE collation on a MySQL-family natural key column', function (): void {
    $this->artisan('migrate')->assertSuccessful();

    try {
        Schema::table('settings', static fn (Blueprint $table) => $table->string('key', 191)->collation('utf8mb4_bin')->change());

        $this->artisan('settings:check')
            ->expectsOutputToContain('Column [settings.key] must have collation [utf8mb4_')
            ->assertFailed();
    } finally {
        $this->artisan('migrate:rollback')->assertSuccessful();
    }
})->group('schema-validation')->skip(
    fn () => ! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true),
    'NO PAD collations are specific to MySQL and MariaDB.',
);

it('allows missing write lock rows and rejects out-of-range IDs at deploy time', function (string $case): void {
    $this->artisan('migrate')->assertSuccessful();

    try {
        $locks = DB::table('settings_write_locks');

        if ($case !== 'extra row') {
            $locks->where('id', 12)->delete();
        }

        if ($case !== 'missing row') {
            $locks->insert(['id' => 64]);
        }

        if ($case === 'missing row') {
            $this->artisan('settings:check')->assertSuccessful();
        } else {
            $this->artisan('settings:check')
                ->expectsOutputToContain('The settings write locks table has an ID outside 0 through 63.')
                ->assertExitCode(1);
        }
    } finally {
        $this->artisan('migrate:rollback')->assertSuccessful();
    }
})->with(['missing row', 'wrong ID', 'extra row']);

it('reports a database failure without printing connection details', function (): void {
    Schema::shouldReceive('getConnection')->once()
        ->andThrow(new PDOException('synthetic connection details'));

    $this->artisan('settings:check')
        ->expectsOutput('Could not inspect the settings table.')
        ->doesntExpectOutput('synthetic connection details')
        ->assertExitCode(1);
});

it('loads the shipped migration option before boot', function (): void {
    expect(config('settings.migrations.load'))->toBeTrue();
});

it('reads the migration option from SETTINGS_MIGRATIONS_LOAD', function (): void {
    putenv('SETTINGS_MIGRATIONS_LOAD=false');

    try {
        $shippedConfig = require dirname(__DIR__, 2).'/config/settings.php';
    } finally {
        putenv('SETTINGS_MIGRATIONS_LOAD');
    }

    expect($shippedConfig['migrations']['load'])->toBeFalse();
});

it('treats SETTINGS_MIGRATIONS_LOAD 0 and 1 as booleans', function (string $environmentValue, bool $shouldLoadMigrations): void {
    putenv('SETTINGS_MIGRATIONS_LOAD='.$environmentValue);

    try {
        $shippedConfig = require dirname(__DIR__, 2).'/config/settings.php';
    } finally {
        putenv('SETTINGS_MIGRATIONS_LOAD');
    }

    config(['settings.migrations.load' => $shippedConfig['migrations']['load']]);

    expect($shippedConfig['migrations']['load'])->toBe($environmentValue)
        ->and($this->app->make(SettingsConfig::class)->shouldLoadMigrations())->toBe($shouldLoadMigrations);
})->with([
    'zero' => ['0', false],
    'one' => ['1', true],
]);

it('applies SETTINGS_MIGRATIONS_LOAD to an older published config with an empty migrations section', function (): void {
    putenv('SETTINGS_MIGRATIONS_LOAD=false');
    config(['settings' => ['migrations' => [], 'columns' => 'not an array']]);

    try {
        (new SettingsServiceProvider($this->app))->register();
    } finally {
        putenv('SETTINGS_MIGRATIONS_LOAD');
    }

    expect($this->app->make(SettingsConfig::class)->shouldLoadMigrations())->toBeFalse()
        ->and(config('settings.encryption.strict'))->toBeTrue()
        // A published section that is not an array stays for validation to report.
        ->and(config('settings.columns'))->toBe('not an array');
});

it('reports the invalid configuration key without printing its value', function (): void {
    config(['settings.migrations.load' => 'sensitive typo']);

    $this->artisan('settings:check')
        ->expectsOutput('settings.migrations.load must be a boolean.')
        ->assertExitCode(1);
});

it('publishes the package configuration under its own tag', function (): void {
    expect(ServiceProvider::pathsToPublish(SettingsServiceProvider::class, 'settings-config'))->toBe([
        dirname(__DIR__, 2).'/config/settings.php' => config_path('settings.php'),
    ]);
});

it('keeps the migration default for an older published config', function (): void {
    config(['settings.migrations' => []]);

    expect(config('settings.migrations.load'))->toBeNull()
        ->and($this->app->make(SettingsConfig::class)->shouldLoadMigrations())->toBeTrue();
});

it('adds the package migration path at boot', function (): void {
    expect($this->app->make(Migrator::class)->paths())
        ->toContain(dirname(__DIR__, 2).'/database/migrations');
});

it('skips the package migration path when disabled', function (): void {
    config(['settings.migrations.load' => false]);
    $migrator = Mockery::mock(Migrator::class);
    $migrator->shouldNotReceive('path');
    $this->app->instance('migrator', $migrator);

    $this->app->call([new SettingsServiceProvider($this->app), 'boot']);
});

it('fails boot when the published option is invalid', function (): void {
    config(['settings.migrations.load' => null]);

    expect(fn () => $this->app->call([new SettingsServiceProvider($this->app), 'boot']))
        ->toThrow(InvalidArgumentException::class, 'settings.migrations.load must be a boolean.');
});
