<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Qiick\Settings\Database\SettingsWriteLock;
use Qiick\Settings\ScopeRef;

it('takes server write locks in ascending order and touches each row once', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->once()->andReturn('pgsql');
    $first = Mockery::mock(Builder::class);
    $second = Mockery::mock(Builder::class);
    $third = Mockery::mock(Builder::class);
    $connection->shouldReceive('table')->with('settings_write_locks')->times(3)->andReturn($first, $second, $third);

    foreach ([[$first, 3], [$second, 22], [$third, 36]] as [$query, $bucket]) {
        $query->shouldReceive('useWritePdo')->once()->andReturnSelf();
        $query->shouldReceive('where')->with('id', $bucket)->once()->andReturnSelf();
        $query->shouldReceive('exists')->once()->andReturnTrue();
        $query->shouldReceive('lockForUpdate')->once()->andReturnSelf();
        $query->shouldReceive('value')->with('id')->once()->andReturn($bucket);
        $query->shouldReceive('update')->with(['id' => $bucket])->once()->andReturn(1);
    }

    (new SettingsWriteLock)->acquire($connection, ScopeRef::instance(), ['app', 'design', 'x', 'app']);
});

it('fails closed if a server write lock row is missing after the insert attempt', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->once()->andReturn('mariadb');
    $query = Mockery::mock(Builder::class);
    $connection->shouldReceive('table')->with('settings_write_locks')->once()->andReturn($query);
    $query->shouldReceive('useWritePdo')->once()->andReturnSelf();
    $query->shouldReceive('where')->with('id', 36)->once()->andReturnSelf();
    $query->shouldReceive('exists')->once()->ordered()->andReturnFalse();
    $query->shouldReceive('insertOrIgnore')->with(['id' => 36])->once()->ordered()->andReturn(0);
    $query->shouldReceive('lockForUpdate')->once()->ordered()->andReturnSelf();
    $query->shouldReceive('value')->with('id')->once()->andReturnNull();
    $query->shouldNotReceive('update');

    expect(fn () => (new SettingsWriteLock)->acquire($connection, ScopeRef::instance(), ['app']))
        ->toThrow(RuntimeException::class, 'Ensure the settings write locks table is writable and its id column is the primary key.');
});

it('locks every bucket including bucket zero when acquiring all locks', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->twice()->andReturn('sqlite');
    $rawIdentifier = new stdClass;
    $connection->shouldReceive('raw')->with('id')->once()->andReturn($rawIdentifier);
    $query = Mockery::mock(Builder::class);
    $connection->shouldReceive('table')->with(SettingsWriteLock::TABLE)->once()->andReturn($query);
    $query->shouldReceive('insertOrIgnore')->with(array_map(static fn (int $bucket): array => ['id' => $bucket], range(0, 63)))->once()->andReturn(64);
    $query->shouldReceive('whereIn')->with('id', range(0, 63))->once()->andReturnSelf();
    $query->shouldReceive('update')->with(['id' => $rawIdentifier])->once()->andReturn(64);

    (new SettingsWriteLock)->acquireAll($connection);
});

it('locks the PostgreSQL bucket table before any other statement can take a snapshot', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('pgsql');
    $connection->shouldReceive('getQueryGrammar->wrapTable')->with('settings_write_locks')->andReturn('"prefix_settings_write_locks"');
    $connection->shouldReceive('statement')->with('LOCK TABLE "prefix_settings_write_locks" IN EXCLUSIVE MODE')->once()
        ->andThrow(new RuntimeException('Synthetic lock failure.'));
    $connection->shouldNotReceive('table');

    expect(fn () => (new SettingsWriteLock)->acquireAll($connection))->toThrow(RuntimeException::class, 'Synthetic lock failure.');
});

it('hashes the organisation into the bucket of a per-organisation group', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->once()->andReturn('pgsql');
    $query = Mockery::mock(Builder::class);
    $connection->shouldReceive('table')->with('settings_write_locks')->once()->andReturn($query);
    $query->shouldReceive('useWritePdo')->once()->andReturnSelf();
    // The global group of the same user hashes to bucket 43.
    $query->shouldReceive('where')->with('id', 15)->once()->andReturnSelf();
    $query->shouldReceive('exists')->once()->andReturnTrue();
    $query->shouldReceive('lockForUpdate')->once()->andReturnSelf();
    $query->shouldReceive('value')->with('id')->once()->andReturn(15);
    $query->shouldReceive('update')->with(['id' => 15])->once()->andReturn(1);

    (new SettingsWriteLock)->acquire($connection, ScopeRef::of('user', 'e8c6c069-4527-41da-9483-c65bbdad5d6b', 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'), ['app']);
});
