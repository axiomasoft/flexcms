<?php

declare(strict_types=1);

return [
    'panel' => env('FLEX_ACCESS_PANEL', 'app'),

    // Override the owning panel by local permission key for both record checks and listing queries.
    'policy_panels' => [],
];
