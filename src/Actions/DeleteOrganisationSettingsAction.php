<?php

declare(strict_types=1);

namespace Qiick\Settings\Actions;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Qiick\Settings\Cache\SettingsGroupMemo;
use Qiick\Settings\Database\SettingsTable;
use Qiick\Settings\Database\SettingsWriteLock;
use Qiick\Settings\Events\OrganisationSettingsDeletedEvent;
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
        private Dispatcher $events,
    ) {}

    /**
     * Joins the product's deletion transaction on the settings connection. Flushes the memo and dispatches
     * {@see OrganisationSettingsDeletedEvent} after the outer commit.
     * The product owns authorisation and must prevent new writes for the deleted organisation.
     *
     * @throws InvalidArgumentException when the organisation ID is not a UUID
     * @throws RuntimeException when the settings store cannot complete the deletion
     */
    public function execute(#[SensitiveParameter] string $organisationId): int
    {
        $organisation = ScopeRef::organisation($organisationId);
        $canonicalOrganisationId = $organisation->id;
        $connection = $this->table->connection();

        return $connection->transaction(function () use ($connection, $organisation, $canonicalOrganisationId): int {
            try {
                $this->locks->acquireAll($connection);
                $this->retireRevisions($connection, $organisation);
                $deleted = $connection->table(Setting::TABLE)->where('organisation_id', $canonicalOrganisationId)->delete();
            } catch (QueryException) {
                throw new RuntimeException('Could not delete organisation settings.');
            }

            $connection->afterCommit(function () use ($canonicalOrganisationId, $deleted): void {
                $this->memo->flush();
                $this->events->dispatch(new OrganisationSettingsDeletedEvent($canonicalOrganisationId, $deleted));
            });

            return $deleted;
        });
    }

    /**
     * Advances the revision of the organisation's own groups past every value read before the deletion, so an
     * open form stays stale if the UUID is written again. Rows of its user and custom scopes name other
     * owners and are deleted.
     */
    private function retireRevisions(Connection $connection, ScopeRef $organisation): void
    {
        $groups = $connection->table(Setting::TABLE)->useWritePdo()
            ->where('scope', $organisation->scope)
            ->where('organisation_id', $organisation->id)
            ->distinct()
            ->pluck('group');

        foreach ($groups as $group) {
            if (is_string($group)) {
                $revision = $this->table->lockedRevision($organisation, $group);
                $this->table->storeRevision($organisation, $group, min($revision + 1, SettingsTable::MAX_REVISION));
            }
        }

        $connection->table(SettingsTable::REVISIONS_TABLE)
            ->where('organisation_key', $organisation->id)
            ->where('scope', '!=', $organisation->scope)
            ->delete();
    }
}
