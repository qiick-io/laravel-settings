<?php

declare(strict_types=1);

namespace Qiick\Settings\Support;

use Qiick\Settings\Contracts\SettingsChangeRecorderContract;
use Qiick\Settings\Data\SettingChangeData;

/** @internal The default recorder: keeps no history until a product or `qiick/laravel-audit` binds one. */
final class NullSettingsChangeRecorder implements SettingsChangeRecorderContract
{
    public function record(SettingChangeData $change): void {}
}
