<?php

declare(strict_types=1);

// Tenant owns the remaining settings. A distributed deployment declares its dedicated control store.
$store = env('FLEX_TENANT_CENTRAL_CACHE_STORE');

return $store === null ? [] : ['central_cache_stores' => [$store]];
