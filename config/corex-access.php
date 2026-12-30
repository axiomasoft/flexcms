<?php

declare(strict_types=1);

return [
    'panel' => env('COREX_ACCESS_PANEL', 'admin'),
    'policy_panels' => [],
    'cache' => [
        'store' => env('COREX_ACCESS_CACHE_STORE'),
    ],
    'workspace_scope_class' => null,
    'identity' => [
        'enabled' => (bool) env('COREX_ACCESS_IDENTITY_ENABLED', true),
        'connection' => env('COREX_ACCESS_IDENTITY_CONNECTION'),
        'table' => env('COREX_ACCESS_IDENTITY_TABLE', 'users'),
        'columns' => [
            'id' => 'id',
            'email' => 'email',
            'password' => 'password',
            'active' => 'is_active',
            'deleted_at' => 'deleted_at',
        ],
    ],
];
