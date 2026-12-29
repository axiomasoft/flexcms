<?php

declare(strict_types=1);

return [
    'unsafe_unbounded' => false,
    'disk' => env('CHATOM_ATTACHMENTS_DISK'),
    'allowed_types' => [],
    'max_size' => ['default' => 25 * 1024 * 1024],
];
