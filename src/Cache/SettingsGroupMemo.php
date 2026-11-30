<?php

declare(strict_types=1);

namespace Qiick\Settings\Cache;

use Illuminate\Database\Eloquent\Collection;
use Qiick\Settings\Database\SettingsTable;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Secret;
use Qiick\Settings\Support\DefinitionRegistry;
use SensitiveParameter;
use Throwable;

/** @internal Keeps committed group values for one request or job. */
final class SettingsGroupMemo
{
    // A version segment keeps a process that hot-reloads package code from treating rows cached
    // under an older in-memory identity as current (pre-RC decision 13, versioned cache keys).
    private const int MEMO_VERSION = 1; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    /** @var array<string, array<array-key, Collection<array-key, Setting>>> */
    private array $groups = [];

    public function __construct(
        private readonly SettingsTable $table,
        private readonly DefinitionRegistry $definitions,
    ) {}

    /** @return Collection<array-key, Setting> */
    public function rows(ScopeRef $scope, string $group): Collection
    {
        $identity = $this->identity($scope->scope, $scope->id);
        $isInTransaction = $this->table->connection()->transactionLevel() > 0;

        if (! $isInTransaction && isset($this->groups[$identity][$group])) {
            return $this->groups[$identity][$group];
        }

        $rows = $this->table->group($scope, $group)->get(['key', 'value', 'encryption'])->keyBy('key');

        if ($isInTransaction) {
            return $rows;
        }

        $memoRows = $this->memoRows($rows, $scope, $group);

        if ($memoRows === null) {
            return $rows;
        }

        return $this->groups[$identity][$group] = $memoRows;
    }

    public function forget(ScopeRef $scope, string $group): void
    {
        unset($this->groups[$this->identity($scope->scope, $scope->id)][$group]);
    }

    public function countScope(string $scope, #[SensitiveParameter] string $id): int
    {
        return count(array_filter(
            $this->groups[$this->identity($scope, $id)] ?? [],
            static fn (Collection $rows): bool => $rows->isNotEmpty(),
        ));
    }

    public function forgetScope(string $scope, #[SensitiveParameter] string $id): void
    {
        unset($this->groups[$this->identity($scope, $id)]);
    }

    /**
     * Read the memoised rows for one scope without changing them.
     *
     * @return list<array{group: string, key: string, value: ?string}>
     */
    public function exportScope(string $scope, #[SensitiveParameter] string $id): array
    {
        $groups = $this->groups[$this->identity($scope, $id)] ?? [];
        ksort($groups);
        $rows = [];

        foreach ($groups as $group => $collection) {
            foreach ($collection->sortKeys() as $key => $row) {
                // A secret stays in the memo as ciphertext, never as readable data.
                if ($row->encryption !== null) {
                    continue;
                }

                $rawValue = $row->getRawOriginal('value');
                $rows[] = [
                    'group' => (string) $group,
                    'key' => (string) $key,
                    'value' => is_string($rawValue) ? $rawValue : null,
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  Collection<array-key, Setting>  $rows
     * @return Collection<array-key, Setting>|null
     */
    private function memoRows(#[SensitiveParameter] Collection $rows, ScopeRef $scope, string $group): ?Collection
    {
        $definitions = $this->definitions->definitions();
        $memoRows = new Collection;

        foreach ($rows as $row) {
            $definition = $definitions[$row->key] ?? null;

            // An orphaned row can hold an old secret. Keep it out of the memo.
            if ($definition === null || $definition->group() !== $group || ! in_array($scope->scope, $definition->scopeNames(), true)) {
                continue;
            }

            if ($definition->isSecret() && $row->getRawOriginal('value') !== null && ! $this->isCiphertext($row)) {
                return null;
            }

            $memoRows->put($row->key, $row);
        }

        return $memoRows;
    }

    private function isCiphertext(#[SensitiveParameter] Setting $row): bool
    {
        if ($row->encryption !== Setting::LARAVEL_ENCRYPTION || ! is_string($row->value)) {
            return false;
        }

        try {
            // A marker alone does not prove that the stored value is ciphertext.
            Secret::fromCiphertext($row->value)->reveal();
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    private function identity(string $scope, #[SensitiveParameter] string $id): string
    {
        // The version marker is part of the in-memory key format. Removing it cannot be
        // observed through the public API until the format changes again, so the marker
        // itself is exempt while its effect on the serialized shape is documented here.
        return serialize([self::MEMO_VERSION, $scope, $id]); // @pest-mutate-ignore: RemoveArrayItem
    }
}
