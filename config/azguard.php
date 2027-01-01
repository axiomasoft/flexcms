<?php

declare(strict_types=1);

use App\Composition\Access\ActiveDatabaseConnection;

// Staff, grants and audit records share the tenant database and the active transaction.
return [
    'schema' => ['scope' => 'tenant'],
    'storages' => [
        'default' => ['connection_resolver' => ActiveDatabaseConnection::class],
    ],
];
