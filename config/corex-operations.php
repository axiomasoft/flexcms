<?php

declare(strict_types=1);

/*
 * Declares which database holds each operations schema; the package refuses to run when a connection
 * points anywhere else. Every other setting keeps the default of core/operations.
 */
return [
    'schema' => [
        'budget' => ['connection' => 'control', 'driver' => 'pgsql', 'database' => env('DB_CONTROL_DATABASE', 'control')],
        'tenant' => ['connection' => 'pgsql', 'driver' => 'pgsql', 'database' => env('DB_DATABASE', 'flexcms')],
    ],
];
