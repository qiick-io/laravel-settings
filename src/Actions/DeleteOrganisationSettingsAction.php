<?php

declare(strict_types=1);

namespace Qiick\Settings\Actions;

use Illuminate\Contracts\Events\Dispatcher;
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
        $canonicalOrganisationId = ScopeRef::organisation($organisationId)->id;
        $connection = $this->table->connection();

        return $connection->transaction(function () use ($connection, $canonicalOrganisationId): int {
            try {
                $this->locks->acquireAll($connection);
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
}
