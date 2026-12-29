<?php

declare(strict_types=1);

return [
    'provider_tag' => 'packman.panels.providers',

    'views' => [
        'connection' => env('PACKMAN_PANELS_VIEWS_CONNECTION'),
        'table' => 'sys_saved_views',
        'scopes_table' => 'sys_saved_view_scopes',
        'limits' => [
            'max_presentation_keys' => 50,
            'max_presentation_depth' => 3,
            'max_presentation_key_bytes' => 128,
            'max_presentation_string_bytes' => 4096,
            'max_filter_depth' => 4,
            'max_filter_nodes' => 50,
            'max_columns' => 50,
            'max_sorts' => 5,
            'max_in_values' => 100,
            'max_payload_bytes' => 65536,
        ],
    ],

    'defaults' => [
        'resource_prefix' => true,
        'cache' => [
            'store' => null,
            'ttl' => 300,
            'generation' => 1,
        ],
        'consistency' => [
            'reads' => 'primary',
            'state_refresh' => 'request',
        ],
        'trace_decisions' => false,
    ],
];
