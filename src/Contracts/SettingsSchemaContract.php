<?php

declare(strict_types=1);

namespace Qiick\Settings\Contracts;

use Qiick\Settings\Definition;

/**
 * Declares the settings owned by a Laravel application.
 *
 * Tag implementations with SettingsSchemaContract::class in the application container.
 *
 * @api
 */
interface SettingsSchemaContract
{
    /** @return list<Definition> */
    public function definitions(): array;
}
