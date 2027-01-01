<?php

declare(strict_types=1);

$schedulerStore = env('FLEX_SCHEDULER_LOCK_STORE');

return [
    'topology' => env('FLEX_TOPOLOGY', 'classic'),
    'problem_type_prefix' => env('FLEX_PROBLEM_TYPE_PREFIX', 'urn:flexcms:error:'),
    ...($schedulerStore === null ? [] : ['scheduler_lock_store' => $schedulerStore]),
    'release' => [
        'write_barrier_file' => env('FLEXCMS_WRITE_BARRIER_FILE'),
    ],
];
