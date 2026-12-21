<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use JsonException;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Definition;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use Qiick\Settings\Support\DefinitionRegistry;
use Qiick\Settings\Support\JsonText;
use Qiick\Settings\Support\StorageIdentifier;
use SensitiveParameter;
use stdClass;
use ValueError;

/** @internal Transfers settings through validated, versioned JSON documents. */
final readonly class SettingsArchive
{
    // Line coverage never records a constant declaration, so Pest reports mutants of these values as uncovered;
    // the archive tests pin the version and a 51-row import that spans two chunks.
    private const int ARCHIVE_VERSION = 2; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    // Version 1 predates organisations and value versions; its rows restore with neither.
    private const int FIRST_ARCHIVE_VERSION = 1; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    private const int INSERT_CHUNK_SIZE = 50; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function __construct(
        private SettingsConfig $config,
        private DefinitionRegistry $definitions,
        private SettingsVerification $verification,
        private SettingsTable $table,
        private SettingsWriteLock $locks,
        private SettingsGroupMemo $memo,
    ) {}

    public function export(): string
    {
        $definitions = $this->definitions->definitions();
        $rows = [];

        foreach (Setting::query()->useWritePdo()->orderBy('id')->cursor() as $row) {
            if (! isset($definitions[$row->key])) {
                throw new OrphanedSettingException($row->id);
            }

            $this->verifyForTransfer($row, $definitions);
            $scope = $this->verification->scopeOf($row);
            $rows[] = $this->encodeRow([
                'scope' => $scope->scope,
                'scope_id' => $scope->id,
                'organisation_id' => $scope->organisationId,
                'group' => $row->group,
                'key' => $row->key,
                'value' => $this->rawJson($row, 'value'),
                'encryption' => $row->encryption,
                'value_version' => $row->storedValueVersion(),
                'revision' => $this->revision($row->revision),
                'metadata' => $this->rawJson($row, 'metadata'),
                'created_at' => $this->timestamp($row->getRawOriginal('created_at')),
                'updated_at' => $this->timestamp($row->getRawOriginal('updated_at')),
            ]);
        }

        return '{"version":'.self::ARCHIVE_VERSION.',"settings":['.implode(',', $rows).']}';
    }

    public function restore(string $file, bool $isDryRun): ?int
    {
        $inputs = $this->readArchive($file);
        [$rows, $groups] = $this->validatedRows($inputs);

        if ($isDryRun) {
            return count($rows);
        }

        return $this->writeRows($rows, $groups);
    }

    /**
     * Reads the envelope and returns its row inputs, a version-1 row given the fields version 2 added.
     *
     * @return array<array-key, mixed>
     */
    private function readArchive(string $file): array
    {
        if (! is_file($file) || ($contents = @file_get_contents($file)) === false) {
            throw new InvalidArgumentException('The settings archive file is unreadable.');
        }

        // Editors on Windows often prefix UTF-8 files with a BOM; JSON itself has no BOM.
        if (str_starts_with($contents, "\u{FEFF}")) {
            $contents = substr($contents, 3);
        }

        try {
            $document = json_decode($contents, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // json_decode()'s own trace frame records the whole archive, secrets included, so its exception never leaves.
            throw new InvalidArgumentException('The settings archive is not valid JSON.');
        }

        // json_decode() returns objects only as stdClass, and a decoded array or scalar has no version, so the
        // version check rejects it either way: dropping the instanceof test changes nothing.
        $version = $document instanceof stdClass ? $document->version ?? null : null; // @pest-mutate-ignore: InstanceOfToTrue

        if (! in_array($version, [self::FIRST_ARCHIVE_VERSION, self::ARCHIVE_VERSION], true) || ! is_array($document->settings ?? null)) {
            throw new InvalidArgumentException('The settings archive version or structure is invalid.');
        }

        $rawRows = JsonText::arrayElements(JsonText::objectMember($contents, 'settings') ?? '');

        if (count($rawRows) !== count($document->settings)) {
            throw new InvalidArgumentException('The settings archive version or structure is invalid.');
        }

        foreach ($document->settings as $index => $row) {
            if (! $row instanceof stdClass) {
                continue;
            }

            if ($version === self::FIRST_ARCHIVE_VERSION) {
                if (property_exists($row, 'organisation_id') || property_exists($row, 'value_version')) {
                    throw new InvalidArgumentException('A settings archive row has unexpected fields.');
                }

                $row->organisation_id = null;
                $row->value_version = 1;
            }

            $row->value = $this->importedJson(JsonText::objectMember($rawRows[$index], 'value'));
            $row->metadata = $this->importedJson(JsonText::objectMember($rawRows[$index], 'metadata'));
        }

        return $document->settings;
    }

    /**
     * Validates every row before any write and returns the rows and affected groups.
     *
     * @param  array<array-key, mixed>  $inputs
     * @return array{
     *     0: list<array<string, int|string|null>>,
     *     1: array<string, array{ScopeRef, string}>,
     * }
     */
    private function validatedRows(#[SensitiveParameter] array $inputs): array
    {
        $rows = [];
        $keys = [];
        $groups = [];
        $definitions = $this->definitions->definitions();
        $scopeColumn = $this->config->scopeIdColumn();

        foreach ($inputs as $input) {
            $row = $this->storageRow($input, $scopeColumn);
            $settings = (new Setting)->setRawAttributes($row, sync: true);
            $this->verifyForTransfer($settings, $definitions);
            $scope = $this->verification->scopeOf($settings);
            $group = $settings->group;
            $groupIdentity = serialize([$scope->scope, $scope->id, $scope->organisationKey(), $group]);
            $key = $settings->key;

            if (isset($keys[$groupIdentity][$key])) {
                throw new InvalidArgumentException('The settings archive contains a duplicate setting.');
            }

            // The duplicate check uses isset(), which only sees the key, so any stored value would do.
            $keys[$groupIdentity][$key] = true; // @pest-mutate-ignore: TrueToFalse
            $groups[$groupIdentity] = [$scope, $group];
            $rows[] = $row;
        }

        return [$rows, $groups];
    }

    /**
     * Inserts every validated row under all write locks, or returns null when the table is not empty.
     *
     * @param  list<array<string, int|string|null>>  $rows
     * @param  array<string, array{ScopeRef, string}>  $groups
     */
    private function writeRows(#[SensitiveParameter] array $rows, array $groups): ?int
    {
        $connection = $this->table->connection();

        return $connection->transaction(function () use ($connection, $rows, $groups): ?int {
            $this->locks->acquireAll($connection);
            $settings = $connection->table(Setting::TABLE);

            if ($settings->lockForUpdate()->first(['id']) !== null) {
                return null;
            }

            foreach (array_chunk($rows, self::INSERT_CHUNK_SIZE) as $chunk) {
                $connection->table(Setting::TABLE)->insert($chunk);
            }

            $connection->afterCommit(function () use ($groups): void {
                foreach ($groups as [$scope, $group]) {
                    $this->memo->forget($scope, $group);
                }
            });

            return count($rows);
        });
    }

    /** @return array<string, int|string|null> */
    private function storageRow(#[SensitiveParameter] mixed $input, string $scopeColumn): array
    {
        if (! $input instanceof stdClass) {
            throw new InvalidArgumentException('A settings archive row must be an object.');
        }

        $fields = get_object_vars($input);
        $required = ['scope', 'scope_id', 'organisation_id', 'group', 'key', 'value', 'encryption', 'value_version', 'revision', 'metadata', 'created_at', 'updated_at'];

        if (count($fields) !== count($required) || array_diff($required, array_keys($fields)) !== []) {
            throw new InvalidArgumentException('A settings archive row has unexpected fields.');
        }

        $scope = $fields['scope'];
        $scopeId = $fields['scope_id'];
        $group = $fields['group'];
        $key = $fields['key'];
        $encryption = $fields['encryption'];
        $organisationId = $fields['organisation_id'];

        if (! is_string($scope) || ! is_string($scopeId) || ! is_string($group) || ! is_string($key)
            || ($encryption !== null && ! is_string($encryption)) || ($organisationId !== null && ! is_string($organisationId))) {
            throw new InvalidArgumentException('A settings archive row has invalid field types.');
        }

        return [
            'scope' => $scope,
            $scopeColumn => $scopeId,
            'organisation_id' => $organisationId,
            'group' => $group,
            'key' => $key,
            'value' => $this->storedJson($fields['value']),
            'encryption' => $encryption,
            'value_version' => $this->valueVersion($fields['value_version']),
            'revision' => $this->revision($fields['revision']),
            'metadata' => $this->storedJson($fields['metadata']),
            // The columns are non-null, but a version-1 archive taken from a beta database can
            // carry null stamps; such a row is restored with the restore time so it still loads.
            'created_at' => $this->timestamp($fields['created_at']) ?? Date::now('UTC')->toDateTimeString(),
            'updated_at' => $this->timestamp($fields['updated_at']) ?? Date::now('UTC')->toDateTimeString(),
        ];
    }

    /** @param array<array-key, Definition> $definitions */
    private function verifyForTransfer(#[SensitiveParameter] Setting $row, array $definitions): void
    {
        if (! $this->verification->isValid($row, $definitions, mustUseCurrentKey: true)) {
            throw new InvalidArgumentException('A settings row did not pass transfer verification.');
        }
    }

    /**
     * @param  array{
     *     scope: string,
     *     scope_id: string,
     *     organisation_id: string|null,
     *     group: string,
     *     key: string,
     *     value: string|null,
     *     encryption: string|null,
     *     value_version: int,
     *     revision: int,
     *     metadata: string|null,
     *     created_at: string|null,
     *     updated_at: string|null
     * }  $row
     */
    private function encodeRow(#[SensitiveParameter] array $row): string
    {
        return '{'
            .'"scope":'.json_encode($row['scope'], JSON_THROW_ON_ERROR).','
            .'"scope_id":'.json_encode($row['scope_id'], JSON_THROW_ON_ERROR).','
            .'"organisation_id":'.json_encode($row['organisation_id'], JSON_THROW_ON_ERROR).','
            .'"group":'.json_encode($row['group'], JSON_THROW_ON_ERROR).','
            .'"key":'.json_encode($row['key'], JSON_THROW_ON_ERROR).','
            .'"value":'.($row['value'] ?? 'null').','
            .'"encryption":'.json_encode($row['encryption'], JSON_THROW_ON_ERROR).','
            .'"value_version":'.$row['value_version'].','
            .'"revision":'.$row['revision'].','
            .'"metadata":'.($row['metadata'] ?? 'null').','
            .'"created_at":'.json_encode($row['created_at'], JSON_THROW_ON_ERROR).','
            .'"updated_at":'.json_encode($row['updated_at'], JSON_THROW_ON_ERROR)
            .'}';
    }

    private function rawJson(#[SensitiveParameter] Setting $row, string $attribute): ?string
    {
        $raw = $row->getRawOriginal($attribute);

        if ($raw === null) {
            return null;
        }

        if (! is_string($raw) || ! json_validate($raw)) {
            throw new InvalidArgumentException('A settings JSON column has an invalid storage value.');
        }

        return $raw;
    }

    private function importedJson(?string $raw): ?string
    {
        if ($raw === null) {
            throw new InvalidArgumentException('A settings archive row has unexpected fields.');
        }

        return $raw === 'null' ? null : $raw;
    }

    private function storedJson(#[SensitiveParameter] mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || ! json_validate($value)) {
            throw new InvalidArgumentException('A settings archive row has invalid field types.');
        }

        return $value;
    }

    private function valueVersion(mixed $version): int
    {
        if (! is_int($version) || $version < 1 || $version > StorageIdentifier::MAX_VALUE_VERSION) {
            throw new InvalidArgumentException('A settings archive value version is outside the storage range.');
        }

        return $version;
    }

    private function revision(mixed $revision): int
    {
        if (! is_int($revision) || $revision < 1 || $revision > SettingsTable::MAX_REVISION) {
            throw new InvalidArgumentException('A settings archive revision is outside the storage range.');
        }

        return $revision;
    }

    /** Export keeps a beta database's null stamp as null: only a restore fills it. */
    private function timestamp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new InvalidArgumentException('A settings archive timestamp must be a string.');
        }

        try {
            $timestamp = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        } catch (ValueError) {
            throw new InvalidArgumentException('A settings archive timestamp is invalid.');
        }

        if ($timestamp === false || $timestamp->format('Y-m-d H:i:s') !== $value) {
            throw new InvalidArgumentException('A settings archive timestamp is invalid.');
        }

        return $value;
    }
}
