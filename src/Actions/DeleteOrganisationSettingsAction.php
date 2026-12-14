<?php

declare(strict_types=1);

namespace Qiick\Settings\Actions;

use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Database\SettingsTable;
use Qiick\Settings\Database\SettingsWriteLock;
use Qiick\Settings\Models\Setting;
use Qiick\Settings\ScopeRef;
use RuntimeException;
use SensitiveParameter;

/** @api Deletes settings across all scopes of an organisation the product is removing. */
final readonly class DeleteOrganisationSettingsAction
{
    public function __construct(
        private SettingsTable $table,
        private SettingsWriteLock $locks,
        private SettingsGroupMemo $memo,
    ) {}

    /**
     * Joins the product's deletion transaction on the settings connection and flushes its memo after commit.
     * The product owns authorisation and must prevent new writes for the deleted organisation.
     *
     * @throws InvalidArgumentException when the organisation ID is not a UUID
     * @throws RuntimeException when the settings store cannot complete the deletion
     */
    public function execute(#[SensitiveParameter] string $organisationId): int
    {
        $canonicalOrganisationId = ScopeRef::organisation($organisationId)->id;

        try {
            $connection = $this->table->connection();

            return $connection->transaction(function () use ($connection, $canonicalOrganisationId): int {
                $this->locks->acquireAll($connection);
                $deleted = $connection->table(Setting::TABLE)->where('organisation_id', $canonicalOrganisationId)->delete();
                $connection->afterCommit($this->memo->flush(...));

                return $deleted;
            });
        } catch (QueryException) {
            throw new RuntimeException('Could not delete organisation settings.');
        }
    }
}
