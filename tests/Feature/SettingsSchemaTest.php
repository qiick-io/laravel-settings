<?php

declare(strict_types=1);

use Qiick\Settings\Contracts\SettingsContract;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\ScopeRegistry;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Testing\ArraySettingsSchema;

it('collects definitions from every tagged schema in the application', function (): void {
    $this->app->make(ScopeRegistry::class)->register('project', instanceLike: true);
    $enabled = Definition::bool('enabled');
    $modules = Definition::json('modules')->scopes('project');
    $this->app->instance('first-schema', new ArraySettingsSchema([$enabled]));
    $this->app->instance('second-schema', new ArraySettingsSchema([$modules]));
    $this->app->tag(['first-schema', 'second-schema'], SettingsSchemaContract::class);

    expect($this->app->make(DefinitionRegistry::class)->definitions())->toBe([
        'enabled' => $enabled,
        'modules' => $modules,
    ]);
});

it('resolves tagged schemas once per scope and refreshes them for the next request or job', function (): void {
    $builds = 0;
    $this->app->bind('transient-schema', function () use (&$builds): ArraySettingsSchema {
        $builds++;

        return new ArraySettingsSchema([Definition::int('limit')->default($builds)]);
    });
    $this->app->tag('transient-schema', SettingsSchemaContract::class);

    $registry = $this->app->make(DefinitionRegistry::class);
    expect($registry->definitions()['limit']->defaultValue())->toBe(1)
        ->and($registry->definitions()['limit']->defaultValue())->toBe(1)
        ->and($this->app->make(DefinitionRegistry::class))->toBe($registry)
        ->and($builds)->toBe(1);

    $this->app->forgetScopedInstances();
    $nextRegistry = $this->app->make(DefinitionRegistry::class);
    expect($nextRegistry)->not->toBe($registry)
        ->and($nextRegistry->definitions()['limit']->defaultValue())->toBe(2)
        ->and($builds)->toBe(2);
});

it('rejects duplicate setting keys across groups and schemas', function (): void {
    $first = Mockery::mock(SettingsSchemaContract::class);
    $second = Mockery::mock(SettingsSchemaContract::class);
    $first->shouldReceive('definitions')->once()->andReturn([Definition::bool('enabled')]);
    $second->shouldReceive('definitions')->once()->andReturn([Definition::bool('enabled')->in('security')]);
    $this->app->instance('first-schema', $first);
    $this->app->instance('second-schema', $second);
    $this->app->tag(['first-schema', 'second-schema'], SettingsSchemaContract::class);

    expect(fn () => $this->app->make(DefinitionRegistry::class)->definitions())
        ->toThrow(InvalidArgumentException::class, 'Settings key enabled is declared more than once.');
});

it('detects an unknown scope in a tagged definition during the deploy check', function (): void {
    $schema = Mockery::mock(SettingsSchemaContract::class);
    $schema->shouldReceive('definitions')->once()->andReturn([Definition::bool('enabled')->scopes('unknown')]);
    $this->app->instance('product-schema', $schema);
    $this->app->tag('product-schema', SettingsSchemaContract::class);

    $this->artisan('settings:check')
        ->expectsOutput('The settings scope is not registered.')
        ->assertExitCode(1);
});

it('rejects a setting that would be replaced by a secret presence flag', function (): void {
    $this->app->instance('editable-schema', new ArraySettingsSchema([Definition::string('has_token')->default('real value')]));
    $this->app->instance('secret-schema', new ArraySettingsSchema([Definition::string('token')->secret()]));
    $this->app->tag(['editable-schema', 'secret-schema'], SettingsSchemaContract::class);
    $message = 'Setting has_token collides with the presence flag for secret token.';

    $this->artisan('settings:check')->expectsOutput($message)->assertFailed();
    expect(fn () => app(SettingsContract::class)->set(['has_token' => 'stored value']))
        ->toThrow(InvalidArgumentException::class, $message);
});

it('allows similarly named definitions when they cannot appear together in an edit payload', function (Definition $editableDefinition): void {
    $this->app->instance('product-schema', new ArraySettingsSchema([
        Definition::string('token')->secret(),
        $editableDefinition,
    ]));
    $this->app->tag('product-schema', SettingsSchemaContract::class);

    expect(app(DefinitionRegistry::class)->definitions())->toHaveKeys(['token', 'has_token']);
})->with([
    'different group' => fn () => Definition::string('has_token')->in('other'),
    'different scope' => fn () => Definition::string('has_token')->scopes('user'),
    'another secret' => fn () => Definition::string('has_token')->secret(),
]);

it('does not expose a product exception message in the deploy check output', function (): void {
    $schema = Mockery::mock(SettingsSchemaContract::class);
    $schema->shouldReceive('definitions')->once()->andThrow(new RuntimeException('synthetic private configuration'));
    $this->app->instance('product-schema', $schema);
    $this->app->tag('product-schema', SettingsSchemaContract::class);

    $this->artisan('settings:check')
        ->expectsOutput('A settings schema failed to declare its definitions.')
        ->doesntExpectOutput('synthetic private configuration')
        ->assertExitCode(1);
});

it('preserves a failed schema’s cause and retries the schema on the next resolution', function (): void {
    $cause = new RuntimeException('synthetic schema error');
    $schema = Mockery::mock(SettingsSchemaContract::class);
    $schema->shouldReceive('definitions')->once()->andThrow($cause);
    $schema->shouldReceive('definitions')->once()->andReturn([Definition::string('available')]);
    $this->app->instance('recoverable-schema', $schema);
    $this->app->tag('recoverable-schema', SettingsSchemaContract::class);
    $registry = $this->app->make(DefinitionRegistry::class);

    try {
        $registry->definitions();
        test()->fail('Schema resolution must throw the typed error.');
    } catch (InvalidArgumentException $exception) {
        expect($exception->getMessage())->toBe('A settings schema failed to declare its definitions.')
            ->and($exception->getPrevious())->toBe($cause);
    }

    expect($registry->definitions())->toHaveKey('available');
});

it('rejects services and definitions that do not implement the schema contract', function (mixed $service, string $message): void {
    $this->app->instance('product-schema', $service);
    $this->app->tag('product-schema', SettingsSchemaContract::class);

    expect(fn () => $this->app->make(DefinitionRegistry::class)->definitions())
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'tagged service' => [new stdClass, 'A tagged settings schema must implement SettingsSchemaContract.'],
    'definition' => [new class implements SettingsSchemaContract
    {
        public function definitions(): array
        {
            return ['invalid'];
        }
    }, 'A settings schema must return Definition instances.'],
]);
