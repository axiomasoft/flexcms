<?php

declare(strict_types=1);
use Flex\Site\Http\TrustHostsMiddleware;

/*
 * Declares which database holds each operations schema; the package refuses to run when a connection
 * points anywhere else. Every other setting keeps the default of core/operations.
 */
return [
    'require_physical_tenancy' => false,
    'routes' => [
        'enabled' => true,
        'prefix' => 'api',
        'middleware' => class_exists(TrustHostsMiddleware::class)
            ? [TrustHostsMiddleware::class]
            : [],
    ],
    'schema' => [
        'budget' => ['connection' => 'control', 'driver' => 'pgsql', 'database' => env('DB_CONTROL_DATABASE', 'control')],
        'tenant' => ['connection' => 'pgsql', 'driver' => 'pgsql', 'database' => env('DB_DATABASE', 'flexcms')],
    ],
];
