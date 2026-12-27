<?php

declare(strict_types=1);

namespace Qiick\Settings\Export;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Database\SettingsTable;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\Support\DefinitionRegistry;
use RuntimeException;
use SensitiveParameter;

/**
 * @api GDPR Art. 15 / 20 export of one person's data held by this package.
 *
 * The stores are the store names of `ErasureReport`: the `settings` table, the revision of
 * each of the person's groups (`settings_group_revisions`) and the in-process group memo
 * (`cache:settings`). All are `observed`, because this package
 * cannot tell whether an application or the person supplied a value. Durable data comes
 * from the tables only: the memo is a per-process copy of committed rows, so the export
 * never reads it and lists `cache:settings` empty to keep the eraser's store names (F37).
 * Rows in the person's own user scope carry the full setting; rows they only authored in
 * another scope carry just the natural key and the last-write time, because the value
 * can belong to that scope's owner. Every cell is a scalar or null (F37), so a value or
 * metadata document travels as JSON text. Ciphertext never leaves the package: an own
 * secret is disclosed as `"value": null` with `"is_secret": true`.
 */
final readonly class SettingsExporter
{
    public function __construct(
        private SettingsConfig $config,
        private SettingsTable $table,
        private DefinitionRegistry $definitions,
    ) {}

    /**
     * Export the person's own scope and the rows they last wrote in other scopes.
     *
     * Own-scope rows are reported in full with the person's public UUID as their scope
     * ID; another owner's rows are reduced to the natural key and `updated_at`, with a
     * public scope ID for an organisation and null for another user or a custom owner.
     * The internal user key is accepted for fleet compatibility. The public UUID matches ownership.
     * No lock is taken, no event is dispatched and neither the tables nor the memo are
     * changed, and the memo is never read. Unknown public IDs are validated but unused: this package identifies
     * settings by their natural key, not by a public UUID per row. With an organisation,
     * only rows of that organisation (`organisation_id`) are exported.
     *
     * @param  list<string>  $publicIds
     * @return array{
     *     settings: array{basis: 'observed', rows: list<array<string, scalar|null>>},
     *     settings_group_revisions: array{basis: 'observed', rows: list<array<string, scalar|null>>},
     *     'cache:settings': array{basis: 'observed', rows: list<never>},
     * }
     *
     * @throws InvalidArgumentException when a public ID or the organisation ID is not a UUID
     */
    public function export(
        #[SensitiveParameter] string $userId,
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] array $publicIds = [],
        #[SensitiveParameter] ?string $organisationId = null,
    ): array {
        $this->validate($userPublicId, $publicIds);

        if ($organisationId !== null && ! Str::isUuid($organisationId)) {
            throw new InvalidArgumentException('The organisation ID must be a UUID.');
        }

        $publicId = strtolower($userPublicId);
        $organisationKey = $organisationId === null ? null : strtolower($organisationId);
        $scopeColumn = $this->config->scopeIdColumn();

        try {
            $connection = $this->table->connection();
            // A replica can lag a committed write or erasure in the primary settings store.
            $rows = $connection->table(Setting::TABLE)->useWritePdo()
                ->select('scope', $scopeColumn, 'organisation_id', 'group', 'key', 'value', 'encryption', 'metadata', 'revision', 'created_at', 'updated_at', 'updated_by')
                ->where(static function (Builder $query) use ($scopeColumn, $publicId): void {
                    $query->where('scope', 'user')->where($scopeColumn, $publicId)
                        ->orWhere('updated_by', $publicId);
                })
                ->when($organisationKey !== null, static fn (Builder $query): Builder => $query->where('organisation_id', $organisationKey))
                ->orderBy('scope')
                ->orderBy('group')
                ->orderBy('key')
                ->get();
            $revisions = $connection->table(SettingsTable::REVISIONS_TABLE)->useWritePdo()
                ->where('scope', 'user')
                ->where('scope_id', $publicId)
                ->when($organisationKey !== null, static fn (Builder $query): Builder => $query->where('organisation_key', $organisationKey))
                ->orderBy('organisation_key')
                ->orderBy('group')
                ->get(['organisation_key', 'group', 'revision']);
        } catch (QueryException) {
            // A database exception can include the subject's identifier in its query bindings.
            throw new RuntimeException('Could not export user settings.');
        }

        $settingsRows = [];
        $definitions = $this->definitions->definitions();

        foreach ($rows as $row) {
            $isOwnScope = $row->scope === 'user' && $row->{$scopeColumn} === $publicId;

            if (! $isOwnScope) {
                // Value and metadata can belong to the other owner; erasure only clears
                // this person's authorship reference, so export the same thin reference.
                $settingsRows[] = [
                    'scope' => $this->scalar($row->scope),
                    'scope_id' => $this->publicScopeId($row->scope, $row->{$scopeColumn}),
                    'organisation_id' => $this->scalar($row->organisation_id),
                    'group' => $this->scalar($row->group),
                    'key' => $this->scalar($row->key),
                    'updated_at' => $this->utcTimestamp($row->updated_at),
                ];

                continue;
            }

            $definition = is_string($row->key) ? $definitions[$row->key] ?? null : null;
            // Fail closed: a declared secret stored without its marker (a legacy or backfilled
            // row) is still a secret, and the marker alone is enough for an undeclared key.
            $isSecret = $row->encryption !== null || $definition?->isSecret() === true;

            $settingsRows[] = [
                'scope' => $this->scalar($row->scope),
                'scope_id' => $publicId,
                'organisation_id' => $this->scalar($row->organisation_id),
                'group' => $this->scalar($row->group),
                'key' => $this->scalar($row->key),
                // Art. 15 discloses that the person has a secret, never its ciphertext.
                'value' => $isSecret ? null : $this->jsonText($row->value),
                'is_secret' => $isSecret,
                // Product metadata on a secret row can hold a digest or other derived material.
                'metadata' => $isSecret ? null : $this->jsonText($row->metadata),
                'revision' => $this->scalar($row->revision),
                'created_at' => $this->utcTimestamp($row->created_at),
                'updated_at' => $this->utcTimestamp($row->updated_at),
                // An authorship reference to another person is not this person's data.
                'updated_by' => is_string($row->updated_by)
                    && strcasecmp($row->updated_by, $publicId) === 0
                        ? $publicId
                        : null,
            ];
        }

        $revisionRows = [];

        foreach ($revisions as $revision) {
            $revisionRows[] = [
                'scope' => 'user',
                'scope_id' => $publicId,
                'organisation_id' => $revision->organisation_key === '' ? null : $this->scalar($revision->organisation_key),
                'group' => $this->scalar($revision->group),
                'revision' => $this->scalar($revision->revision),
            ];
        }

        return [
            'settings' => ['basis' => 'observed', 'rows' => $settingsRows],
            SettingsTable::REVISIONS_TABLE => ['basis' => 'observed', 'rows' => $revisionRows],
            'cache:settings' => ['basis' => 'observed', 'rows' => []],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $publicIds
     */
    private function validate(
        #[SensitiveParameter] string $userPublicId,
        #[SensitiveParameter] array $publicIds,
    ): void {
        if (! Str::isUuid($userPublicId)) {
            throw new InvalidArgumentException('The public ID must be a UUID.');
        }

        foreach ($publicIds as $publicId) {
            if (! is_string($publicId) || ! Str::isUuid($publicId)) {
                throw new InvalidArgumentException('Every public ID must be a UUID.');
            }
        }
    }

    /**
     * Disclose the public organisation UUID or the empty instance-like identifier.
     * Another user's UUID and custom scope identifiers may identify another owner.
     */
    private function publicScopeId(mixed $scope, mixed $scopeId): ?string
    {
        // The scope ID is a string column on every engine, so a non-string value cannot
        // reach this guard through the public API; it only narrows the type for PHPStan.
        if (! is_string($scopeId)) {
            return null; // @pest-mutate-ignore: RemoveEarlyReturn
        }

        if ($scopeId === '') {
            return '';
        }

        if ($scope === 'organisation' && Str::isUuid($scopeId)) {
            return strtolower($scopeId);
        }

        return null;
    }

    private function scalar(mixed $value): string|int|float|bool|null
    {
        return is_scalar($value) ? $value : null;
    }

    /**
     * Pass the stored document through as the database returns it. Decoding and
     * re-encoding would round integers beyond PHP's range and fail on numbers beyond
     * a float's, so spacing and key order stay the database engine's. Text that is not
     * valid JSON (SQLite does not check the column) is withheld as null: invalid UTF-8
     * would make the whole export fail to serialise.
     */
    private function jsonText(#[SensitiveParameter] mixed $value): ?string
    {
        return is_string($value) && json_validate($value) ? $value : null;
    }

    /** Interpret stored wall-clock times as UTC and emit whole-second RFC 3339. */
    private function utcTimestamp(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $format = str_contains($value, '.') ? '!Y-m-d H:i:s.u' : '!Y-m-d H:i:s';
        $timestamp = DateTimeImmutable::createFromFormat($format, $value, new DateTimeZone('UTC'));

        return $timestamp === false ? null : $timestamp->format('Y-m-d\TH:i:s\Z');
    }
}
