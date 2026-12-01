<?php

declare(strict_types=1);

namespace Qiick\Settings\Contracts;

use Qiick\Settings\Data\SettingChangeData;

/**
 * @api Records the history of settings writes, inside the write's own transaction.
 *
 * `record()` runs once per written key after the row is stored and before the
 * transaction commits, so a recorder that writes to the same database (an audit
 * log) commits or rolls back with the setting, and an exception rolls the write
 * back. A retried transaction records again. Secret values arrive masked.
 *
 * The package binds a no-op with `bindIf`; `qiick/laravel-audit` binds its
 * activity-log recorder with `bind` when both packages are installed, so it
 * wins in either provider order, and a product binding (registered after the
 * packages) wins over both.
 * Imports, key rotation and erasure are not recorded here: they report through
 * their own commands and `SubjectErasedEvent`.
 */
interface SettingsChangeRecorderContract
{
    public function record(SettingChangeData $change): void;
}
