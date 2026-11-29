<?php

declare(strict_types=1);

namespace Qiick\Settings\Contracts;

/**
 * @api Names the actor behind the current settings write, stored as `settings.updated_by`.
 *
 * The default implementation reads the `public_id` of the user on the default guard. A product
 * whose writes also come from API keys, MCP clients or other guards binds its own implementation.
 */
interface SettingsActorResolverContract
{
    /** The actor's public UUID, or null for console, queue and system writes. */
    public function actorPublicId(): ?string;
}
