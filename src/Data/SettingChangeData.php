<?php

declare(strict_types=1);

namespace Qiick\Settings\Data;

use Qiick\Settings\Contracts\SettingsChangeRecorderContract;

/**
 * @api One written setting, as {@see SettingsChangeRecorderContract} receives it.
 *
 * Values are the stored JSON values (an enum as its backing value). For a secret,
 * a non-null value is the string `[redacted]` and null stays null, so a history
 * shows that a secret was set, changed or cleared and never its plaintext or
 * ciphertext. `scopeId` is the stored scope identifier, which for the `user`
 * scope is the owner's lowercase public UUID.
 */
final readonly class SettingChangeData
{
    public const string CREATED = 'created';

    public const string UPDATED = 'updated';

    public const string CLEARED = 'cleared';

    public const string REDACTED = '[redacted]';

    /**
     * @param  'created'|'updated'|'cleared'  $operation  created: no row before; cleared: the new value is null
     */
    public function __construct(
        public string $scope,
        public string $scopeId,
        public ?string $organisationId,
        public string $group,
        public string $key,
        public string $operation,
        public mixed $oldValue,
        public mixed $newValue,
        public bool $isSecret,
        public int $revision,
        public ?string $actorPublicId,
    ) {}
}
