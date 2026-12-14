<?php

declare(strict_types=1);

namespace Qiick\Settings\Events;

/** @api Gives product audit listeners the public organisation UUID and committed deletion count. */
final readonly class OrganisationSettingsDeletedEvent
{
    public function __construct(
        public string $organisationId,
        public int $deletedRows,
    ) {}
}
