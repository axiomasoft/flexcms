<?php

declare(strict_types=1);

// Operator configuration. Provision/authenticate C10 separately; runtime never seeds it.
return [
    'installation_id' => env('MEDIA_RESTRICTIONS_INSTALLATION_ID'),
    'directory' => env('MEDIA_RESTRICTIONS_DIRECTORY'),
    'secret' => env('MEDIA_RESTRICTIONS_SECRET'),
];
