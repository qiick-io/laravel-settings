<?php

declare(strict_types=1);

namespace Qiick\Settings\Support;

use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Support\Str;
use Qiick\Settings\Contracts\SettingsActorResolverContract;

/** @internal Resolves the public ID of the user on the default guard; users without a UUID `public_id` are not recorded. */
final class DefaultGuardActorResolver implements SettingsActorResolverContract
{
    public function actorPublicId(): ?string
    {
        $publicId = data_get(app(AuthFactory::class)->guard()->user(), 'public_id');

        return is_string($publicId) && Str::isUuid($publicId) ? $publicId : null;
    }
}
