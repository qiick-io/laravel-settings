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
use Qiick\Settings\Support\StorageIdentifier;
use SensitiveParameter;
use Throwable;

/** @internal Resolves stored values and defaults without exposing secret settings. */
readonly class SettingsReader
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

        return $this->typedValue($definition, $this->resolvedRow($scope, $definition)['row'] ?? null);
    }

    public function secret(string $key, ScopeRef $scope): ?Secret
    {
        $definition = $this->definition($key, $scope);

        if (! $definition->isSecret()) {
            throw new InvalidArgumentException("Setting {$key} cannot be read as a secret.");
        }

        $resolved = $this->resolvedRow($scope, $definition);

        if ($resolved === null) {
            return null;
        }

        $row = $resolved['row'];
        $storedValue = $row->decodedValue();

        try {
            if (! SecretEnvelope::isKnownMarker($row->encryption) || ! is_string($storedValue)) {
                throw new UndecryptableSettingException('The settings secret has invalid storage.');
            }

            $secret = Secret::fromCiphertext($storedValue, $row->encryption, SecretEnvelope::associatedData($resolved['scope'], $definition->group(), $key));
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
                    $flags['has_'.$definition->key] = $this->hasReadableSecret($row, $scope, $definition);
                }

                continue;
            }

            // An edit form edits this scope's own values; a plain read inherits when declared.
            $values[$definition->key] = $this->typedValue($definition, $shouldIncludeSecretFlags ? $row : ($this->resolvedRow($scope, $definition)['row'] ?? null));
        }

        return array_replace($values, $flags);
    }

    private function definition(string $key, ScopeRef $scope): Definition
    {
        $definition = $this->definitions->definitions()[$key] ?? null;

        if ($definition === null) {
            // The key can come from a request. Repeat it only when it cannot forge a log line or fill the log.
            throw new InvalidArgumentException(preg_match('/\A[^\p{C}\p{Zl}\p{Zp}]{1,'.StorageIdentifier::MAX_KEY_LENGTH.'}\z/u', $key) === 1
                ? "Setting {$key} is not declared."
                : 'The settings key is not declared.');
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

    /**
     * Preserve the row's scope for authentication when a definition inherits from an enclosing scope.
     *
     * @return array{row: Setting, scope: ScopeRef}|null
     */
    private function resolvedRow(ScopeRef $scope, Definition $definition): ?array
    {
        $candidateScopes = $definition->shouldInherit() ? $this->inheritanceChain($scope) : [$scope];

        foreach ($candidateScopes as $candidateScope) {
            if (! in_array($candidateScope->scope, $definition->scopeNames(), true)) {
                continue;
            }

            $row = $this->row($candidateScope, $definition);

            if ($row !== null && $row->decodedValue() !== null) {
                return ['row' => $row, 'scope' => $candidateScope];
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
        $storedValue = $row?->decodedValue();

        if ($row === null || $storedValue === null) {
            return $definition->defaultValue();
        }

        try {
            $value = $definition->fromStoredValue($definition->upcast($storedValue, $row->storedValueVersion()));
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

    /** A presence flag is true only when this scope's secret decrypts. */
    private function hasReadableSecret(#[SensitiveParameter] ?Setting $row, ScopeRef $scope, Definition $definition): bool
    {
        if ($row === null || ! SecretEnvelope::isKnownMarker($row->encryption)) {
            return false;
        }

        $storedValue = $row->decodedValue();

        if (! is_string($storedValue)) {
            return false;
        }

        try {
            SecretEnvelope::decrypt($row->encryption, $storedValue, SecretEnvelope::associatedData($scope, $definition->group(), $definition->key));

            return true;
        } catch (Throwable) {
            // A missing APP_KEY must not hide the rest of the edit payload.
            return false;
        }
    }
}
