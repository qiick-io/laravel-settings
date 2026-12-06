<?php

declare(strict_types=1);

namespace Qiick\Settings\Support;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;
use Qiick\Settings\ScopeRegistry;
use Throwable;

/** @internal Combines application schemas after providers have registered their scopes. */
final class DefinitionRegistry
{
    /** @var array<array-key, Definition>|null */
    private ?array $resolved = null;

    public function __construct(
        private readonly Container $container,
        private readonly ScopeRegistry $scopes,
    ) {}

    /** @return array<array-key, Definition> */
    public function definitions(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $definitions = [];

        foreach ($this->container->tagged(SettingsSchemaContract::class) as $schema) {
            if (! $schema instanceof SettingsSchemaContract) {
                throw new InvalidArgumentException('A tagged settings schema must implement SettingsSchemaContract.');
            }

            try {
                $declared = $schema->definitions();
            } catch (Throwable $exception) {
                throw new InvalidArgumentException('A settings schema failed to declare its definitions.', previous: $exception);
            }

            foreach ($declared as $definition) {
                if (! $definition instanceof Definition) {
                    throw new InvalidArgumentException('A settings schema must return Definition instances.');
                }

                if (isset($definitions[$definition->key])) {
                    throw new InvalidArgumentException("Settings key {$definition->key} is declared more than once.");
                }

                foreach ($definition->scopeNames() as $scope) {
                    $this->scopes->isInstanceLike($scope);
                }

                $definitions[$definition->key] = $definition;
            }
        }

        foreach ($definitions as $definition) {
            if (! $definition->isSecret()) {
                continue;
            }

            $presenceKey = 'has_'.$definition->key;
            $editableDefinition = $definitions[$presenceKey] ?? null;

            if ($editableDefinition !== null && ! $editableDefinition->isSecret()
                && $editableDefinition->group() === $definition->group()
                && array_intersect($editableDefinition->scopeNames(), $definition->scopeNames()) !== []) {
                throw new InvalidArgumentException("Setting {$presenceKey} collides with the presence flag for secret {$definition->key}.");
            }
        }

        return $this->resolved = $definitions;
    }
}
