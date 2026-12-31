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

    /*
     * SHA-256 of `bootstrap/plan.json`, taken from the signed release manifest (`packageSetDigest`).
     * Without it a production host refuses to plan or apply schema changes.
     */
    'release_profile_sha256' => env('PROFILE_PLAN_SHA256', ''),

    'brand_name' => env('FLEXCMS_BRAND_NAME', 'FlexCMS'),
    'brand_color' => env('FLEXCMS_BRAND_COLOR'),
];
