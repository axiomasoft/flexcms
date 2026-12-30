<?php

declare(strict_types=1);

return [
    'active_kid' => env('FLEX_SETTINGS_ACTIVE_KID', 'k1'),
    'keys' => array_filter([
        'k1' => env('FLEX_SETTINGS_KEY_K1'),
    ], static fn (mixed $v): bool => is_string($v) && $v !== ''),
    'env_locked' => [],
];
