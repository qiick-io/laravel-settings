<?php

declare(strict_types=1);

namespace Qiick\Settings\Cache;

use Illuminate\Database\Eloquent\Collection;
use Qiick\Settings\Database\SettingsTable;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Support\SecretEnvelope;
use SensitiveParameter;
use Throwable;

/** @internal Keeps committed group values for one request or job; there is no persistent cache key. */
final class SettingsGroupMemo
{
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
        $groupKey = $this->groupKey($scope, $group);
        $isInTransaction = $this->table->connection()->transactionLevel() > 0;

        if (! $isInTransaction && isset($this->groups[$identity][$groupKey])) {
            return $this->groups[$identity][$groupKey];
        }

        $rows = $this->table->group($scope, $group)->get(['key', 'value', 'encryption', 'value_version'])->keyBy('key');

        if ($isInTransaction) {
            return $rows;
        }

        $memoRows = $this->memoRows($rows, $scope, $group);

        if ($memoRows === null) {
            return $rows;
        }

        return $this->groups[$identity][$groupKey] = $memoRows;
    }

    public function forget(ScopeRef $scope, string $group): void
    {
        unset($this->groups[$this->identity($scope->scope, $scope->id)][$this->groupKey($scope, $group)]);
    }

    /** Organisation deletion spans every scope, so clear the short-lived memo in one pass. */
    public function flush(): void
    {
        $this->groups = [];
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

            if ($definition->isSecret() && $row->getRawOriginal('value') !== null && ! $this->isCiphertext($row, $scope, $group)) {
                return null;
            }

            $memoRows->put($row->key, $row);
        }

        return $memoRows;
    }

    private function isCiphertext(#[SensitiveParameter] Setting $row, ScopeRef $scope, string $group): bool
    {
        $storedValue = $row->decodedValue();

        if (! SecretEnvelope::isKnownMarker($row->encryption) || ! is_string($storedValue)) {
            return false;
        }

        try {
            // A marker alone does not prove that the stored value is ciphertext.
            SecretEnvelope::decrypt($row->encryption, $storedValue, SecretEnvelope::associatedData($scope, $group, $row->key));
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    /** Groups of one scope and id are kept per organisation, so forgetScope() drops every organisation. */
    private function groupKey(ScopeRef $scope, string $group): string
    {
        return serialize([$scope->organisationKey(), $group]);
    }

    private function identity(string $scope, #[SensitiveParameter] string $id): string
    {
        // This memo lives only in the current process, so no persistent cache key needs a
        // version segment. The serialized shape itself is not observable through the API.
        return serialize([$scope, $id]); // @pest-mutate-ignore: RemoveArrayItem
    }
}
