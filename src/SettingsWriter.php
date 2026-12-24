<?php

declare(strict_types=1);

namespace Qiick\Settings;

use BackedEnum;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Contracts\SettingsActorResolverContract;
use Qiick\Settings\Contracts\SettingsChangeRecorderContract;
use Qiick\Settings\Data\SettingChangeData;
use Qiick\Settings\Database\SettingsTable;
use Qiick\Settings\Database\SettingsWriteLock;
use Qiick\Settings\Events\SettingsUpdatedEvent;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Support\SecretEnvelope;
use RuntimeException;
use SensitiveParameter;

/** @internal Validates and stores a batch with one new revision per changed group. */
final readonly class SettingsWriter
{
    // MariaDB refuses JSON with 32 levels, the smallest limit of the supported engines. Reads accept deeper stored values.
    private const int MAX_JSON_DEPTH = 31; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    private const int INNODB_LOCK_WAIT_TIMEOUT = 1205; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function __construct(
        private SettingsConfig $config,
        private SettingsTable $table,
        private SettingsWriteLock $locks,
        private DefinitionRegistry $definitions,
        private SettingsGroupMemo $memo,
        private Dispatcher $events,
        private SettingsActorResolverContract $actors,
        private SettingsChangeRecorderContract $recorder,
    ) {}

    /** @param array<array-key, mixed> $values */
    public function set(#[SensitiveParameter] array $values, ScopeRef $scope, ?int $expectedRevision): void
    {
        $prepared = $this->prepare($values, $scope);

        if ($expectedRevision !== null && count($prepared) !== 1) {
            throw new InvalidArgumentException('An expected revision requires exactly one settings group.');
        }

        if ($prepared === []) {
            return;
        }

        $groups = array_map(strval(...), array_keys($prepared));
        $connection = $this->table->connection();
        $connection->transaction(function () use ($connection, $scope, $groups, $prepared, $expectedRevision): void {
            $this->lock($connection, $scope, $groups);
            $updates = [];

            foreach ($groups as $group) {
                $current = $this->table->lockedRevision($scope, $group);

                if ($expectedRevision !== null && $expectedRevision !== $current) {
                    throw new StaleSettingException('The settings group revision changed.');
                }

                $this->write($connection, $scope, $group, $prepared[$group], SettingsTable::nextRevision($current));
                $updates[] = new SettingsUpdatedEvent($scope, $group, array_column($prepared[$group], 'key'));
            }

            $connection->afterCommit(function () use ($updates): void {
                foreach ($updates as $update) {
                    $this->memo->forget($update->scope, $update->group);
                }

                foreach ($updates as $update) {
                    $this->events->dispatch($update);
                }
            });
        }, attempts: 3);
    }

    /**
     * Laravel also retries a lock wait timeout, which would make the caller wait three full timeouts.
     *
     * @param  list<string>  $groups
     */
    private function lock(Connection $connection, ScopeRef $scope, array $groups): void
    {
        try {
            $this->locks->acquire($connection, $scope, $groups);
        } catch (QueryException $exception) {
            if (($exception->errorInfo[1] ?? null) === self::INNODB_LOCK_WAIT_TIMEOUT) {
                throw new RuntimeException('Another transaction holds the settings write lock. Try the write again.', previous: $exception);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, list<array{key: string, value: ?string, encryption: ?string, value_version: int, is_secret: bool}>>
     */
    private function prepare(#[SensitiveParameter] array $values, ScopeRef $scope): array
    {
        $definitions = $this->definitions->definitions();
        $prepared = [];

        foreach ($values as $key => $value) {
            $definition = $definitions[$key] ?? null;

            if ($definition === null || ! in_array($scope->scope, $definition->scopeNames(), true)) {
                throw new InvalidArgumentException('A settings key is undeclared or disallowed in this scope.');
            }

            $prepared[$definition->group()][] = [
                'key' => $definition->key,
                ...$this->encode($definition, $scope, $value),
                'value_version' => $definition->valueVersion(),
                'is_secret' => $definition->isSecret(),
            ];
        }

        return $prepared;
    }

    /** @return array{value: ?string, encryption: ?string} */
    private function encode(Definition $definition, ScopeRef $scope, #[SensitiveParameter] mixed $value): array
    {
        if ($value === null) {
            return ['value' => null, 'encryption' => null];
        }

        if (! $definition->accepts($value)) {
            throw new InvalidArgumentException("Setting {$definition->key} does not match its declared type.");
        }

        $encryption = null;

        if ($definition->isSecret() && is_string($value)) {
            ['encryption' => $encryption, 'ciphertext' => $value] = SecretEnvelope::encrypt($value, SecretEnvelope::associatedData($scope, $definition->group(), $definition->key));
        } elseif ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        try {
            return [
                'value' => json_encode($value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR, self::MAX_JSON_DEPTH),
                'encryption' => $encryption,
            ];
        } catch (JsonException) {
            throw new InvalidArgumentException("Setting {$definition->key} cannot be encoded as JSON or is nested deeper than ".self::MAX_JSON_DEPTH.' levels.');
        }
    }

    /**
     * Upserts the group's values and hands each change to the recorder, inside the caller's transaction.
     *
     * @param  list<array{key: string, value: ?string, encryption: ?string, value_version: int, is_secret: bool}>  $values
     */
    private function write(Connection $connection, ScopeRef $scope, string $group, array $values, int $revision): void
    {
        // A locking read sees the rows being replaced even if the caller already established an InnoDB snapshot.
        $previousRowsByKey = $this->table->group($scope, $group)
            ->whereIn('key', array_column($values, 'key'))
            ->toBase()
            ->lockForUpdate()
            ->get(['key', 'value', 'encryption'])
            ->keyBy('key')
            ->all();
        $scopeColumn = $this->config->scopeIdColumn();
        $timestamp = Date::now('UTC')->toDateTimeString();
        $actorPublicId = $this->actorPublicId();
        $rows = [];
        $updatedColumns = ['value', 'encryption', 'value_version', 'revision', 'updated_by', 'updated_at'];

        foreach ($values as $value) {
            $rows[] = [
                'scope' => $scope->scope,
                $scopeColumn => $scope->id,
                'organisation_id' => $scope->organisationId,
                'group' => $group,
                'key' => $value['key'],
                'value' => $value['value'],
                'encryption' => $value['encryption'],
                'value_version' => $value['value_version'],
                'revision' => $revision,
                'updated_by' => $actorPublicId,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ];
        }

        $connection->table(Setting::TABLE)->upsert($rows, ['scope', $scopeColumn, 'organisation_key', 'group', 'key'], $updatedColumns);

        foreach ($values as $value) {
            $key = $value['key'];
            $previousRow = $previousRowsByKey[$key] ?? null;
            // A row that held ciphertext stays masked even if its definition is no longer secret.
            $isSecret = $value['is_secret'] || $previousRow?->encryption !== null;
            $this->recorder->record(new SettingChangeData(
                scope: $scope->scope,
                scopeId: $scope->id,
                organisationId: $scope->organisationId,
                group: $group,
                key: $key,
                operation: match (true) {
                    $previousRow === null => SettingChangeData::CREATED,
                    $value['value'] === null => SettingChangeData::CLEARED,
                    default => SettingChangeData::UPDATED,
                },
                oldValue: $this->recordedValue($previousRow?->value, $isSecret),
                newValue: $this->recordedValue($value['value'], $isSecret),
                isSecret: $isSecret,
                revision: $revision,
                actorPublicId: $actorPublicId,
            ));
        }
    }

    /** The stored JSON decoded for the history; a secret's ciphertext never leaves as anything but a mask. */
    private function recordedValue(#[SensitiveParameter] mixed $storedJson, bool $isSecret): mixed
    {
        if (! is_string($storedJson)) {
            return null;
        }

        if ($isSecret) {
            return SettingChangeData::REDACTED;
        }

        // A corrupt earlier value must not block the write that replaces it.
        return json_decode($storedJson, true);
    }

    /**
     * Only a public UUID leaves the user table, so an internal key cannot become personal data here.
     *
     * @throws InvalidArgumentException when the bound resolver returns anything but a UUID or null
     */
    private function actorPublicId(): ?string
    {
        $publicId = $this->actors->actorPublicId();

        if ($publicId === null) {
            return null;
        }

        if (! Str::isUuid($publicId)) {
            throw new InvalidArgumentException('The settings actor resolver must return a UUID or null.');
        }

        return strtolower($publicId);
    }
}
