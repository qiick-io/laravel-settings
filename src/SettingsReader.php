<?php

declare(strict_types=1);

namespace Qiick\Settings;

use Illuminate\Contracts\Debug\ExceptionHandler;
use InvalidArgumentException;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Support\SecretEnvelope;
use SensitiveParameter;

/** @internal Resolves stored values and defaults without exposing secret settings. */
final readonly class SettingsReader
{
    public function __construct(
        private DefinitionRegistry $definitions,
        private SettingsGroupMemo $memo,
        private SettingsConfig $config,
        private ExceptionHandler $reporter,
    ) {}

    public function value(string $key, ScopeRef $scope, string $type, ?string $enum = null): mixed
    {
        $definition = $this->definition($key, $scope);

        if ($definition->isSecret() || $definition->type !== $type || $definition->enumClass !== $enum) {
            throw new InvalidArgumentException("Setting {$key} cannot be read as {$type}.");
        }

        return $this->typedValue($definition, $this->resolvedRow($scope, $definition));
    }

    public function secret(string $key, ScopeRef $scope): ?Secret
    {
        $definition = $this->definition($key, $scope);

        if (! $definition->isSecret()) {
            throw new InvalidArgumentException("Setting {$key} cannot be read as a secret.");
        }

        $row = $this->resolvedRow($scope, $definition);

        if ($row === null || $row->value === null) {
            return null;
        }

        try {
            if (! SecretEnvelope::isKnownMarker($row->encryption) || ! is_string($row->value)) {
                throw new UndecryptableSettingException('The settings secret has invalid storage.');
            }

            $secret = Secret::fromCiphertext($row->value, $row->encryption);
            $secret->reveal();

            return $secret;
        } catch (UndecryptableSettingException $exception) {
            if ($this->config->shouldUseStrictEncryption()) {
                throw $exception;
            }

            return null;
        }
    }

    /** @return array<array-key, mixed> */
    public function group(string $group, ScopeRef $scope, bool $shouldIncludeSecretFlags): array
    {
        $rows = $this->memo->rows($scope, $group);
        $values = [];
        $flags = [];

        foreach ($this->definitions->definitions() as $definition) {
            if ($definition->group() !== $group || ! in_array($scope->scope, $definition->scopeNames(), true)) {
                continue;
            }

            $row = $rows->get($definition->key);

            if ($definition->isSecret()) {
                if ($shouldIncludeSecretFlags) {
                    $flags['has_'.$definition->key] = $row !== null
                        && SecretEnvelope::isKnownMarker($row->encryption)
                        && is_string($row->value);
                }

                continue;
            }

            // An edit form edits this scope's own values; a plain read inherits when declared.
            $values[$definition->key] = $this->typedValue($definition, $shouldIncludeSecretFlags ? $row : $this->resolvedRow($scope, $definition));
        }

        return array_replace($values, $flags);
    }

    private function definition(string $key, ScopeRef $scope): Definition
    {
        $definition = $this->definitions->definitions()[$key] ?? null;

        if ($definition === null) {
            throw new InvalidArgumentException("Setting {$key} is not declared.");
        }

        if (! in_array($scope->scope, $definition->scopeNames(), true)) {
            throw new InvalidArgumentException("Setting {$key} is not declared for scope {$scope->scope}.");
        }

        return $definition;
    }

    private function row(ScopeRef $scope, Definition $definition): ?Setting
    {
        return $this->memo->rows($scope, $definition->group())->get($definition->key);
    }

    /** The scope's own row, or for an inheriting definition the first enclosing scope that stores a value. */
    private function resolvedRow(ScopeRef $scope, Definition $definition): ?Setting
    {
        $candidateScopes = $definition->shouldInherit() ? $this->inheritanceChain($scope) : [$scope];

        foreach ($candidateScopes as $candidateScope) {
            if (! in_array($candidateScope->scope, $definition->scopeNames(), true)) {
                continue;
            }

            $row = $this->row($candidateScope, $definition);

            if ($row !== null && $row->value !== null) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The scope, then its organisation (for a per-organisation scope), then the instance.
     *
     * @return list<ScopeRef>
     */
    private function inheritanceChain(ScopeRef $scope): array
    {
        $chain = [$scope];

        if ($scope->organisationId !== null && $scope->scope !== 'organisation') {
            $chain[] = ScopeRef::organisation($scope->organisationId);
        }

        if ($scope->scope !== 'instance') {
            $chain[] = ScopeRef::instance();
        }

        return $chain;
    }

    private function typedValue(Definition $definition, #[SensitiveParameter] ?Setting $row): mixed
    {
        if ($row === null || $row->value === null) {
            return $definition->defaultValue();
        }

        try {
            $value = $definition->fromStoredValue($definition->upcast($row->value, $row->storedValueVersion()));
        } catch (SettingTypeMismatchException $exception) {
            $this->reporter->report($exception);

            return $definition->defaultValue();
        }

        if ($row->encryption !== null || ! $definition->accepts($value)) {
            $this->reporter->report(new SettingTypeMismatchException("Stored setting {$definition->key} does not match its declared type."));

            return $definition->defaultValue();
        }

        return $value;
    }
}
