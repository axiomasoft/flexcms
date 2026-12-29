<?php

declare(strict_types=1);

use Tenant\Laravel\Enums\RuntimeProfile;

return [
    'runtime_profile' => RuntimeProfile::PgDatabase->value,
    'central_connection' => 'central',
    /** @var string|list<string>|null */
    'database_search_path' => null,
    'cache_stores' => ['tenant'],
    'central_cache_stores' => ['central'],
    'queue_control_store' => null,
    'facilities' => ['database' => true, 'cache' => true, 'session' => true, 'storage' => true],
    'storage_driver' => 'local',
    'shared' => [],
];
