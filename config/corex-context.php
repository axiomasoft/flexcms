<?php

declare(strict_types=1);

use Tenant\Enums\IsolationMode;

return [
    'profile' => env('COREX_CONTEXT_PROFILE', 'single_site'),

    'profiles' => [
        'single_site' => [
            'isolation_mode' => IsolationMode::Single->value,
            'tenancy_enabled' => false,
            'database_isolation' => 'none',
            'control_connection' => 'control',
        ],
        'multi_site' => [
            'isolation_mode' => IsolationMode::Single->value,
            'tenancy_enabled' => false,
            'database_isolation' => 'logical_scope',
            'control_connection' => 'control',
        ],
        'saas' => [
            'isolation_mode' => IsolationMode::Tenant->value,
            'tenancy_enabled' => true,
            'database_isolation' => 'tenant_postgres',
            'control_connection' => 'control',
            'search_path' => ['public', 'pg_temp'],
        ],
    ],

    'cache' => [
        'forbidden_stores' => ['octane'],
    ],

    'settings' => [
        'autoload_max_bytes' => 65536,
    ],

    'queue' => [
        'context_key' => 'corex.execution_context',
    ],

    'octane' => [
        'flush_events' => [
            'Laravel\\Octane\\Events\\RequestReceived',
            'Laravel\\Octane\\Events\\RequestTerminated',
            'Laravel\\Octane\\Events\\WorkerErrorOccurred',
            'Laravel\\Octane\\Events\\OperationTerminated',
        ],
    ],
];
