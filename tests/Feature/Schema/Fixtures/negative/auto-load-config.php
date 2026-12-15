<?php

declare(strict_types=1);

// Negative fixture required by T02: failing host configuration with auto_load_migrations enabled.
return [
    'packman' => [
        'schema' => [
            'auto_load_migrations' => true,
        ],
    ],
];
