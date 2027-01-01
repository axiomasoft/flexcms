<?php

declare(strict_types=1);

// Share published projections between workers even when unrelated caches are process-local.
// An explicitly selected store wins, including "array" on ephemeral installations.
return [
    'page_cache_store' => env('PUBLICATION_PAGE_CACHE_STORE', env('CACHE_STORE', 'file')),
];
