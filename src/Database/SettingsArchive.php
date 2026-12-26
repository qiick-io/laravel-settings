<?php

declare(strict_types=1);

namespace Qiick\Settings\Database;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use JsonException;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Config\SettingsConfig;
use Qiick\Settings\Definition;
use Qiick\Settings\Models\Setting;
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

    // A stored value may use all 512 levels that json_validate() accepts, and the row object adds one.
    private const int MAX_ROW_DEPTH = 513; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    private const int INSERT_CHUNK_SIZE = 50; // @pest-mutate-ignore: IncrementInteger,DecrementInteger

    public function __construct(
        private SettingsConfig $config,
        private DefinitionRegistry $definitions,
        private SettingsVerification $verification,
        private SettingsTable $table,
        private SettingsWriteLock $locks,
        private SettingsGroupMemo $memo,
    ) {}

    /**
     * Writes the archive in pieces, so the memory it needs does not grow with the store. Every row is
     * verified before the first piece is written, and both passes read the same snapshot.
     *
     * @param  Closure(string): void  $write
     */
    public function export(#[SensitiveParameter] Closure $write): void
    {
        $this->inSnapshot(function () use ($write): void {
            foreach ($this->exportedRows() as $row) {
                // Verification happens while the row is read.
            }

            $separator = '{"version":'.self::ARCHIVE_VERSION.',"settings":[';

            foreach ($this->exportedRows() as $row) {
                $write($separator.$row);
                $separator = ',';
            }

            $write(($separator === ',' ? '' : $separator).']}');
        });
    }

    /** Validates the whole file, then reads it again to insert its rows. */
    public function restore(string $file, bool $isDryRun): ?int
    {
        $stream = is_file($file) ? @fopen($file, 'rb') : false;

        if ($stream === false) {
            throw new InvalidArgumentException('The settings archive file is unreadable.');
        }

        try {
            $reader = new SettingsArchiveReader($stream);
            $version = $reader->version();

            if ($version !== self::FIRST_ARCHIVE_VERSION && $version !== self::ARCHIVE_VERSION) {
                throw new InvalidArgumentException('The settings archive version or structure is invalid.');
            }

            $count = 0;

            foreach ($this->validatedRows($reader, $version) as $row) {
                $count++;
            }

            return $isDryRun ? $count : $this->writeRows($reader, $version);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Runs the reads of an export against one committed state of the store.
     *
     * @param  Closure(): void  $read
     */
    private function inSnapshot(Closure $read): void
    {
        $connection = $this->table->connection();
        $isolation = $connection->transactionLevel() === 0 ? $connection->getDriverName() : null;
        $statement = 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ';

        // MySQL applies the level to the next transaction, PostgreSQL to the current one. A SQLite
        // transaction always reads one snapshot, and a caller's transaction keeps its own level.
        if ($isolation === 'mysql' || $isolation === 'mariadb') {
            $connection->statement($statement);
        }

        $connection->transaction(static function () use ($connection, $isolation, $statement, $read): void {
            if ($isolation === 'pgsql') {
                $connection->statement($statement);
            }

            $read();
        });
    }

    /** @return Generator<int, string> */
    private function exportedRows(): Generator
    {
        $definitions = $this->definitions->definitions();

        foreach (Setting::query()->useWritePdo()->lazyById(SettingsVerification::READ_CHUNK_SIZE) as $row) {
            if (! isset($definitions[$row->key])) {
                throw new OrphanedSettingException($row->id);
            }

            $this->verifyForTransfer($row, $definitions);
            $scope = $this->verification->scopeOf($row);

            yield $this->encodeRow([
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
    }

    /** Decodes one row of the file. A version-1 row gets the fields version 2 added. */
    private function decodedRow(#[SensitiveParameter] string $json, int $version): stdClass
    {
        try {
            $row = json_decode($json, depth: self::MAX_ROW_DEPTH, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // json_decode()'s own trace frame records the row, secrets included, so its exception never leaves.
            throw new InvalidArgumentException('The settings archive is not valid JSON.');
        }

        if (! $row instanceof stdClass) {
            throw new InvalidArgumentException('A settings archive row must be an object.');
        }

        if ($version === self::FIRST_ARCHIVE_VERSION) {
            if (property_exists($row, 'organisation_id') || property_exists($row, 'value_version')) {
                throw new InvalidArgumentException('A settings archive row has unexpected fields.');
            }

            $row->organisation_id = null;
            $row->value_version = 1;
        }

        $row->value = $this->importedJson(JsonText::objectMember($json, 'value'));
        $row->metadata = $this->importedJson(JsonText::objectMember($json, 'metadata'));

        return $row;
    }

    /**
     * Yields the storage columns of each row once the row is valid.
     *
     * @return Generator<int, array<string, int|string|null>>
     */
    private function validatedRows(SettingsArchiveReader $reader, int $version): Generator
    {
        $identities = [];
        $definitions = $this->definitions->definitions();
        $scopeColumn = $this->config->scopeIdColumn();

        foreach ($reader->rows() as $json) {
            $row = $this->storageRow($this->decodedRow($json, $version), $scopeColumn);
            $settings = (new Setting)->setRawAttributes($row, sync: true);
            $this->verifyForTransfer($settings, $definitions);
            $scope = $this->verification->scopeOf($settings);
            // shortcut: 16 bytes per row stay in memory (about 10 MB per 100,000 rows), check duplicates in the
            // database when an archive has millions of rows.
            $identity = hash('xxh128', serialize([$scope->scope, $scope->id, $scope->organisationKey(), $settings->key]), binary: true);

            if (isset($identities[$identity])) {
                throw new InvalidArgumentException('The settings archive contains a duplicate setting.');
            }

            // The duplicate check uses isset(), which only sees the key, so any stored value would do.
            $identities[$identity] = true; // @pest-mutate-ignore: TrueToFalse

            yield $row;
        }
    }

    /** Inserts every row under all write locks, or returns null when the table is not empty. */
    private function writeRows(SettingsArchiveReader $reader, int $version): ?int
    {
        $connection = $this->table->connection();

        return $connection->transaction(function () use ($connection, $reader, $version): ?int {
            $this->locks->acquireAll($connection);

            if ($connection->table(Setting::TABLE)->lockForUpdate()->first(['id']) !== null) {
                return null;
            }

            $count = 0;
            $chunk = [];

            // The rows are validated again: the file can have changed since the first pass.
            foreach ($this->validatedRows($reader, $version) as $row) {
                $chunk[] = $row;
                $count++;

                if (count($chunk) === self::INSERT_CHUNK_SIZE) {
                    $connection->table(Setting::TABLE)->insert($chunk);
                    $chunk = [];
                }
            }

            if ($chunk !== []) {
                $connection->table(Setting::TABLE)->insert($chunk);
            }

            $connection->afterCommit($this->memo->flush(...));

            return $count;
        });
    }

    /** @return array<string, int|string|null> */
    private function storageRow(#[SensitiveParameter] stdClass $input, string $scopeColumn): array
    {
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
        if ($this->verification->failureReason($row, $definitions, mustUseCurrentKey: true) !== null) {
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
