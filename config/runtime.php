<?php

declare(strict_types=1);

return [
    'app_id' => env('FLEX_APP_ID', 'site'),
    'topology' => env('FLEX_TOPOLOGY', 'classic'),
    'problem_type_prefix' => env('FLEX_PROBLEM_TYPE_PREFIX', 'urn:flexcms:error:'),
    'problem_emit_legacy_v1' => (bool) env('FLEX_PROBLEM_EMIT_LEGACY_V1', true),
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
