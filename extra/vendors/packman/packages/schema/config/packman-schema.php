<?php

declare(strict_types=1);

return [
    'connection' => null,
    'table_prefix' => 'pmn_',
    'module_prerequisite_set' => 'axiomasoft/packman-modules:tenant',
    'module_prerequisite_table' => 'mod_records',
    'baseline_pattern' => '/^2026_10_01_(\d{2})\d{4}_/',
    'auto_load_migrations' => true,
];
