<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Support\SecretEnvelope;
use Qiick\Settings\UndecryptableSettingException;
use SensitiveParameter;

/**
 * @internal Moves secrets that are not under the current `APP_KEY`, cipher and
 * marker (a previous key, an old cipher or an unbound legacy format) to
 * the current marker, under the group write lock, without changing the setting
 * or its scope.
 */
final readonly class SettingsKeyRotation
{
    public function __construct(
        private SettingsConfig $config,
        private SettingsTable $table,
        private SettingsWriteLock $locks,
        private SettingsVerification $verification,
        private SettingsGroupMemo $memo,
    ) {}

    /** @return array{eligible: int, unreadable: int, refused: int} `refused` is the part of `unreadable` in a legacy format the configuration refuses. */
    public function run(bool $isDryRun): array
    {
        $currentMarker = SecretEnvelope::currentMarker();
        $counts = ['eligible' => 0, 'unreadable' => 0, 'refused' => 0];

        foreach (Setting::query()->useWritePdo()->whereNotNull('encryption')->lazyById() as $row) {
            try {
                $scope = $this->verification->scopeOf($row);
            } catch (InvalidArgumentException) {
                $counts['unreadable']++;

                continue;
            }

            $status = $isDryRun
                ? $this->replacement($row, $scope, $currentMarker, isDryRun: true)['status']
                : $this->rotate($row, $scope, $currentMarker);

            if ($status !== 'current') {
                $counts[$status]++;
            }

            if ($status === 'unreadable' && SecretEnvelope::isLegacyMarker($row->encryption) && ! $this->config->shouldAcceptLegacySecrets()) {
                $counts['refused']++;
            }
        }

        return $counts;
    }

    /** @return 'current'|'eligible'|'unreadable' */
    private function rotate(#[SensitiveParameter] Setting $row, ScopeRef $scope, string $currentMarker): string
    {
        $connection = $this->table->connection();
        $group = $row->group;
        $id = $this->table->identityOf($row);

        return $connection->transaction(function () use ($connection, $scope, $group, $id, $currentMarker): string {
            $this->locks->acquire($connection, $scope, [$group]);
            $query = $this->table->group($scope, $group)->where('id', $id)->whereNotNull('encryption');
            $latest = $query->lockForUpdate()->first();

            if ($latest === null) {
                return 'current';
            }

            // After the row check: locking the revision creates it, which would restore an erased owner's UUID.
            $revision = $this->table->lockedRevision($scope, $group);
            $replacement = $this->replacement($latest, $scope, $currentMarker, isDryRun: false);

            if ($replacement['encrypted'] !== null) {
                $nextRevision = $this->table->nextWriteRevision($scope, $revision);
                $query->toBase()->update([
                    'value' => json_encode($replacement['encrypted']['ciphertext'], JSON_THROW_ON_ERROR),
                    'encryption' => $replacement['encrypted']['encryption'],
                    'revision' => SettingsTable::sequence($nextRevision),
                    'updated_at' => Date::now('UTC')->toDateTimeString(),
                ]);
                $this->table->storeRevision($scope, $group, $nextRevision);
                $connection->afterCommit(fn () => $this->memo->forget($scope, $group));
            }

            return $replacement['status'];
        });
    }

    /** @return array{status: 'current'|'eligible'|'unreadable', encrypted: array{encryption: string, ciphertext: string}|null} */
    private function replacement(#[SensitiveParameter] Setting $row, ScopeRef $scope, string $currentMarker, bool $isDryRun): array
    {
        $value = $row->decodedValue();

        if (! is_string($value)) {
            return ['status' => 'unreadable', 'encrypted' => null];
        }

        $associatedData = SecretEnvelope::associatedData($scope, $row->group, $row->key);

        try {
            $plaintext = SecretEnvelope::decrypt($row->encryption, $value, $associatedData);
        } catch (UndecryptableSettingException) {
            return ['status' => 'unreadable', 'encrypted' => null];
        }

        if ($row->encryption === $currentMarker) {
            return ['status' => 'current', 'encrypted' => null];
        }

        return [
            'status' => 'eligible',
            'encrypted' => $isDryRun ? null : SecretEnvelope::encrypt($plaintext, $associatedData),
        ];
    }
}
