<?php

declare(strict_types=1);

return [
    'topology' => env('FLEX_TOPOLOGY', 'classic'),
    'problem_type_prefix' => env('FLEX_PROBLEM_TYPE_PREFIX', 'urn:flexcms:error:'),
    'scheduler_lock_store' => env('FLEX_SCHEDULER_LOCK_STORE', 'database'),
    'release' => [
        'write_barrier_file' => env('FLEXCMS_WRITE_BARRIER_FILE'),
    ],
    'central_db' => [
        'database' => env('DB_CENTRAL_DATABASE'),
        'host' => env('DB_CENTRAL_HOST'),
        'port' => env('DB_CENTRAL_PORT'),
        'username' => env('DB_CENTRAL_USERNAME'),
        'password' => env('DB_CENTRAL_PASSWORD'),
    ],
];
