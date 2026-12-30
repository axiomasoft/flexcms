<?php

declare(strict_types=1);

return [
    'mode' => env('FLEX_TOPOLOGY', 'classic'),
    'apps' => ['site'],
    'routes' => [
        '*' => 'local',
    ],
    'handlers' => [],
    'profiles' => [
        'classic' => [],
        'modular-box' => [],
        'distributed' => [],
    ],
];
