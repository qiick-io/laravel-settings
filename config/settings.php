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
        // Temporary switch for an upgrade: `v2` and `laravel-v1` secrets are not bound to settings, so any
        // value the application encrypted would be accepted. Turn it off after settings:reencrypt.
        'accept_legacy' => env('SETTINGS_ACCEPT_LEGACY_SECRETS', false),
    ],
];
