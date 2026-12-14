<?php

declare(strict_types=1);

return [
    'migrations' => [
        'load' => env('SETTINGS_MIGRATIONS_LOAD', true),
    ],
    'columns' => [
        'scope_id' => 'scope_id',
    ],
    'encryption' => [
        'strict' => true,
    ],
];
