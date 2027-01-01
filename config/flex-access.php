<?php

declare(strict_types=1);

return [
    'panel' => env('FLEX_ACCESS_PANEL', 'admin'),
    'policy_panels' => [],
    'cache' => [
        'store' => env('FLEX_ACCESS_CACHE_STORE'),
    ],
    'workspace_scope_class' => null,
    'identity' => [
        'enabled' => (bool) env('FLEX_ACCESS_IDENTITY_ENABLED', true),
        'connection' => env('FLEX_ACCESS_IDENTITY_CONNECTION'),
        'table' => env('FLEX_ACCESS_IDENTITY_TABLE', 'users'),
        'columns' => [
            'id' => 'id',
            'email' => 'email',
            'password' => 'password',
            'active' => 'is_active',
            'deleted_at' => 'deleted_at',
        ],
    ],
];
