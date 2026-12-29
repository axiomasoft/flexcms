<?php

declare(strict_types=1);

return [
    'default' => env('DB_CONNECTION', 'pgsql'),
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', ':memory:'),
            'prefix' => '',
            'foreign_key_constraints' => (bool) env('DB_FOREIGN_KEYS', true),
        ],
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'flexcms'),
            'username' => env('DB_USERNAME', 'postgres'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => env('DB_SCHEMA', 'public'),
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],
        'control' => [
            'driver' => 'pgsql',
            'url' => env('DB_CONTROL_URL'),
            'host' => env('DB_CONTROL_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('DB_CONTROL_PORT', env('DB_PORT', '5432')),
            'database' => env('DB_CONTROL_DATABASE', 'control'),
            'username' => env('DB_CONTROL_USERNAME', env('DB_USERNAME', 'postgres')),
            'password' => env('DB_CONTROL_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CONTROL_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => env('DB_CONTROL_SCHEMA', 'public'),
            'sslmode' => env('DB_CONTROL_SSLMODE', 'prefer'),
        ],
    ],
    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],
];
