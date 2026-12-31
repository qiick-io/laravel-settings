<?php

declare(strict_types=1);

namespace Qiick\Settings;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Qiick\Settings\Support\StorageIdentifier;

/**
 * @api An immutable reference to the owner of a settings group.
 *
 * `organisationId` is the organisation the settings belong to: the scope's own id
 * for `organisation`, the organisation of a per-organisation scope such as
 * {@see userInOrganisation()}, and null for instance-wide and global scopes. It is
 * part of the settings' natural key, so a user's settings in two organisations
 * and their global settings are three separate groups.
 */
final readonly class ScopeRef
{
    private function __construct(
        public string $scope,
        public string $id,
        public ?string $organisationId = null,
    ) {}

    public static function instance(): self
    {
        return new self('instance', '');
    }

    public static function organisation(string $uuid): self
    {
        $organisationId = self::organisationUuid($uuid);

        return new self('organisation', $organisationId, $organisationId);
    }

    /** A user's settings that apply only inside one organisation. */
    public static function userInOrganisation(Authenticatable $user, string $organisationUuid): self
    {
        return self::user($user)->inOrganisation($organisationUuid);
    }

    /**
     * The same scope and id, narrowed to one organisation.
     *
     * @throws InvalidArgumentException for an instance-like or organisation scope, which
     *                                  already has its organisation, or a non-UUID
     */
    public function inOrganisation(string $organisationUuid): self
    {
        if ($this->scope === 'organisation' || app(ScopeRegistry::class)->isInstanceLike($this->scope)) {
            throw new InvalidArgumentException('Only an identified, non-organisation settings scope can be narrowed to an organisation.');
        }

        return new self($this->scope, $this->id, self::organisationUuid($organisationUuid));
    }

    /** @internal The organisation as stored in the unique key: `''` when there is none. */
    public function organisationKey(): string
    {
        return $this->organisationId ?? '';
    }

    /** Uses public_id so storage, history and events share the same public identity. */
    public static function user(Authenticatable $user): self
    {
        $publicId = data_get($user, 'public_id');

        if (! is_string($publicId)) {
            throw new InvalidArgumentException('A user settings scope requires a public_id UUID.');
        }

        return self::userPublicId($publicId);
    }

    /**
     * Resolves registered scopes through the current Laravel application.
     *
     * @throws InvalidArgumentException when the organisation does not fit the scope
     */
    public static function of(string $scope, string $id, ?string $organisationId = null): self
    {
        $scopeRef = self::ofWithoutOrganisation($scope, $id);

        if ($scope === 'organisation') {
            // Null means "its own": the organisation scope always carries its id.
            if ($organisationId !== null && strtolower($organisationId) !== $scopeRef->id) {
                throw new InvalidArgumentException('An organisation settings scope belongs to its own organisation.');
            }

            return $scopeRef;
        }

        return $organisationId === null ? $scopeRef : $scopeRef->inOrganisation($organisationId);
    }

    private static function ofWithoutOrganisation(string $scope, string $id): self
    {
        if (app(ScopeRegistry::class)->isInstanceLike($scope)) {
            if ($id !== '') {
                throw new InvalidArgumentException('An instance-like settings scope requires an empty identifier.');
            }

            return new self($scope, '');
        }

        if ($scope === 'organisation') {
            return self::organisation($id);
        }

        if ($scope === 'user') {
            return self::userPublicId($id);
        }

        return self::identified($scope, $id);
    }

    private static function userPublicId(string $publicId): self
    {
        if (! Str::isUuid($publicId)) {
            throw new InvalidArgumentException('A user settings scope requires a public_id UUID.');
        }

        return new self('user', strtolower($publicId));
    }

    private static function organisationUuid(string $uuid): string
    {
        if (! Str::isUuid($uuid)) {
            throw new InvalidArgumentException('An organisation settings scope requires a UUID.');
        }

        return strtolower($uuid);
    }

    private static function identified(string $scope, string $id): self
    {
        if (! StorageIdentifier::isValid($id, StorageIdentifier::MAX_SCOPE_ID_LENGTH)) {
            throw new InvalidArgumentException('A settings scope identifier must fit in the scope ID column.');
        }

        return new self($scope, $id);
    }
}
