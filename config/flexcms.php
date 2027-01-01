<?php

declare(strict_types=1);

return [
    /*
     * Identity of the installation this deployment serves (`sys_installations.installation_id`).
     * While it is empty, site routes and the admin panel answer 421.
     */
    'installation_id' => env('FLEXCMS_INSTALLATION_ID', ''),

    // Restricts this deployment to one App. Empty serves every App of the installation.
    'app_id' => env('FLEXCMS_APP_ID', ''),

    // Epoch assigned by the last restore, 64 hex characters. Empty means never restored.
    'restore_epoch' => env('FLEXCMS_RESTORE_EPOCH', ''),

    'deployment' => [
        /*
         * SHA-256 of `bootstrap/plan.json`, taken from the signed release manifest (`packageSetDigest`).
         * Without it a production host refuses to plan or apply schema changes.
         */
        'release_profile_sha256' => env('PROFILE_PLAN_SHA256', ''),

        // Optional path to topology.json proving physical independence of app and control clusters.
        'topology_path' => env('SITES_TOPOLOGY'),

        // Optional path to persisted trust-roots.json inspected by flex:doctor.
        'trust_roots_path' => env('FLEXCMS_TRUST_ROOTS_PATH'),

        'write_barrier_file' => env('FLEXCMS_WRITE_BARRIER_FILE'),

        /*
         * Optional platform/CMS capabilities mapped to their primary container binding.
         * `flex:doctor` reports any entry whose binding is absent in the active composition.
         */
        'optional_features' => [
            'chat' => 'Flex\\Chat\\Contracts\\ChatGateway',
            'custom-fields' => 'Flex\\CustomFields\\Values\\Contracts\\FieldValues',
            'import-export' => 'Flex\\ImportExport\\Contracts\\TransferResultReader',
            'intl' => 'Flex\\Intl\\Locale\\Contracts\\LocaleResolver',
            'notifications' => 'Flex\\Notifications\\Inbox\\Contracts\\NotificationCenter',
            'scheduler' => 'Flex\\Foundation\\Scheduling\\Contracts\\WakeupScheduler',
            'search' => 'Flex\\Search\\Query\\Contracts\\SearchDriverRegistry',
            'tenancy' => 'Flex\\Tenancy\\Identity\\Contracts\\IdentitySyncer',
            'webhooks' => 'Flex\\Webhooks\\Contracts\\WebhookSigner',
            'workflow' => 'Flex\\Workflow\\Contracts\\EngineAdapter',
        ],
    ],

    'brand' => [
        'name' => env('FLEXCMS_BRAND_NAME', 'FlexCMS'),
        'color' => env('FLEXCMS_BRAND_COLOR'),
    ],

    'media' => [
        'signing_key' => env('FLEXCMS_MEDIA_SIGNING_KEY'),
    ],

    'bundle' => [
        'max_unpacked_bytes' => (int) env('FLEXCMS_BUNDLE_MAX_UNPACKED_BYTES', 268_435_456),
        'max_blob_bytes' => (int) env('FLEXCMS_BUNDLE_MAX_BLOB_BYTES', 67_108_864),
        'max_section_bytes' => (int) env('FLEXCMS_BUNDLE_MAX_SECTION_BYTES', 33_554_432),
    ],
];
