<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use InvalidArgumentException;
use JsonException;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Definition;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\SettingTypeMismatchException;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Support\SecretEnvelope;
use SensitiveParameter;
use Throwable;

/** @internal Verifies storage against declared scopes, keys and encryption. */
final readonly class SettingsVerification
{
    // Rows held in memory at once by a command that walks the whole table.
    public const int READ_CHUNK_SIZE = 200; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function __construct(private SettingsConfig $config, private DefinitionRegistry $registry) {}

    /** @return array{total: int, invalid: int, unbound: int, refused: int} */
    public function inspect(): array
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

                continue;
            }

            if (! $this->isValid($row, $definitions)) {
                $invalid++;

                continue;
            }

            if ($isLegacy) {
                $unbound++;
            }
        }

        return ['total' => $total, 'invalid' => $invalid, 'unbound' => $unbound, 'refused' => $refused];
    }

    /**
     * @param  array<array-key, Definition>  $definitions
     * @param  bool  $mustUseCurrentKey  a secret must decrypt with the current `APP_KEY`
     *                                   alone, as an archive bound to that key requires
     */
    public function isValid(#[SensitiveParameter] Setting $row, array $definitions, bool $mustUseCurrentKey = false): bool
    {
        $definition = $definitions[$row->key] ?? null;

        if ($definition === null || $definition->group() !== $row->group) {
            return false;
        }

        try {
            $scope = $this->scopeOf($row);
            $value = $this->json($row, 'value');
        } catch (InvalidArgumentException|JsonException) {
            return false;
        }

        if (! in_array($scope->scope, $definition->scopeNames(), true)) {
            return false;
        }

        if ($row->encryption === null) {
            if ($value === null) {
                return true;
            }

            try {
                // A row newer than its definition, or one the upcaster cannot read, is invalid.
                $currentValue = $definition->upcast($row->decodedValue(), $row->storedValueVersion());
            } catch (SettingTypeMismatchException) {
                return false;
            }

            return ! $definition->isSecret() && $definition->accepts($definition->fromStoredValue($currentValue));
        }

        if (! $definition->isSecret() || ! SecretEnvelope::isKnownMarker($row->encryption) || ! is_string($value)) {
            return false;
        }

        try {
            SecretEnvelope::decrypt($row->encryption, $value, SecretEnvelope::associatedData($scope, $row->group, $row->key), $mustUseCurrentKey);

            return true;
        } catch (Throwable) {
            return false;
        }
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
