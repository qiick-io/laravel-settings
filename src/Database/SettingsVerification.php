<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use Closure;
use InvalidArgumentException;
use JsonException;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Definition;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\SettingTypeMismatchException;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Support\SecretEnvelope;
use Qiick\Settings\UndecryptableSettingException;
use SensitiveParameter;
use Throwable;

/** @internal Verifies storage against declared scopes, keys and encryption. */
final readonly class SettingsVerification
{
    // Rows held in memory at once by a command that walks the whole table. A mutant only changes the chunk
    // size, never the rows a walk returns.
    public const int READ_CHUNK_SIZE = 200; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function __construct(private SettingsConfig $config, private DefinitionRegistry $registry) {}

    /**
     * @param  Closure(Setting, string): void  $reportFailure  receives each failing row and the reason, which never
     *                                                         quotes a value
     * @return array{total: int, invalid: int, unbound: int, refused: int}
     */
    public function inspect(Closure $reportFailure): array
    {
        $definitions = $this->registry->definitions();
        $total = 0;
        $invalid = 0;
        $unbound = 0;
        $refused = 0;

        foreach (Setting::query()->useWritePdo()->lazyById(self::READ_CHUNK_SIZE) as $row) {
            $total++;
            $isLegacy = SecretEnvelope::isLegacyMarker($row->encryption);

            if ($isLegacy && ! $this->config->shouldAcceptLegacySecrets()) {
                $refused++;
                $reportFailure($row, 'The secret uses a refused legacy encryption format.');

                continue;
            }

            $failure = $this->failureReason($row, $definitions);

            if ($failure !== null) {
                $invalid++;
                $reportFailure($row, $failure);

                continue;
            }

            if ($isLegacy) {
                $unbound++;
                $reportFailure($row, 'The secret uses legacy encryption without row binding.');
            }
        }

        return ['total' => $total, 'invalid' => $invalid, 'unbound' => $unbound, 'refused' => $refused];
    }

    /**
     * Why a row fails verification, or null when it is valid. Every reason is safe to print: the package
     * exceptions quoted here never contain a stored value.
     *
     * @param  array<array-key, Definition>  $definitions
     * @param  bool  $mustUseCurrentKey  a secret must decrypt with the current `APP_KEY`
     *                                   alone, as an archive bound to that key requires
     */
    public function failureReason(#[SensitiveParameter] Setting $row, array $definitions, bool $mustUseCurrentKey = false): ?string
    {
        $definition = $definitions[$row->key] ?? null;

        if ($definition === null) {
            return 'The key is not declared.';
        }

        if ($definition->group() !== $row->group) {
            return 'The key is declared in another group.';
        }

        try {
            $scope = $this->scopeOf($row);
            $value = $this->json($row, 'value');
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        } catch (JsonException) {
            return 'The stored value is not valid JSON.';
        }

        if (! in_array($scope->scope, $definition->scopeNames(), true)) {
            return 'The key is not declared for this scope.';
        }

        if ($row->encryption === null) {
            return $value === null ? null : $this->plaintextFailureReason($row, $definition);
        }

        if (! $definition->isSecret()) {
            return 'The value is encrypted but the key is not declared as a secret.';
        }

        if (! SecretEnvelope::isKnownMarker($row->encryption)) {
            return 'The encryption format is unknown.';
        }

        if (! is_string($value)) {
            return 'The secret has no ciphertext.';
        }

        try {
            SecretEnvelope::decrypt($row->encryption, $value, SecretEnvelope::associatedData($scope, $row->group, $row->key), $mustUseCurrentKey);

            return null;
        } catch (UndecryptableSettingException $exception) {
            return $exception->getMessage();
        } catch (Throwable) {
            return 'The application encryption key or cipher is not usable.';
        }
    }

    private function plaintextFailureReason(#[SensitiveParameter] Setting $row, Definition $definition): ?string
    {
        if ($definition->isSecret()) {
            return 'The secret is stored without encryption.';
        }

        try {
            // A row newer than its definition, or one the upcaster cannot read, is invalid.
            $currentValue = $definition->upcast($row->decodedValue(), $row->storedValueVersion());
        } catch (SettingTypeMismatchException $exception) {
            return $exception->getMessage();
        }

        return $definition->accepts($definition->fromStoredValue($currentValue)) ? null : 'The stored value does not match the declared type.';
    }

    public function scopeOf(#[SensitiveParameter] Setting $row): ScopeRef
    {
        $identity = $row->getRawOriginal($this->config->scopeIdColumn());

        if (! is_string($identity)) {
            throw new InvalidArgumentException('A settings row has an invalid scope identifier.');
        }

        $organisationId = $row->getRawOriginal('organisation_id');

        if ($organisationId !== null && ! is_string($organisationId)) {
            throw new InvalidArgumentException('A settings row has an invalid organisation identifier.');
        }

        $scope = ScopeRef::of($row->scope, $identity, $organisationId);

        // An organisation scope implies its own organisation, so the stored column must say so too.
        if ($scope->id !== $identity || $scope->organisationId !== $organisationId) {
            throw new InvalidArgumentException('A settings row has a noncanonical scope identifier.');
        }

        return $scope;
    }

    public function json(#[SensitiveParameter] Setting $row, string $attribute): mixed
    {
        $raw = $row->getRawOriginal($attribute);

        if ($raw === null) {
            return null;
        }

        if (! is_string($raw)) {
            throw new InvalidArgumentException('A settings JSON column has an invalid storage value.');
        }

        // Keep integers beyond PHP_INT_MAX as digit strings instead of rounding them to floats.
        return json_decode($raw, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
}
