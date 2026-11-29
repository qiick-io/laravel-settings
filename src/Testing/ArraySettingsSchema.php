<?php

declare(strict_types=1);

namespace Qiick\Settings\Testing;

use Qiick\Settings\Contracts\SettingsSchemaContract;
use Qiick\Settings\Definition;

/** @api Supplies a list of definitions for an application's tests. */
final readonly class ArraySettingsSchema implements SettingsSchemaContract
{
    /** @param list<Definition> $definitions */
    public function __construct(private array $definitions) {}

    /** @return list<Definition> */
    public function definitions(): array
    {
        return $this->definitions;
    }
}
