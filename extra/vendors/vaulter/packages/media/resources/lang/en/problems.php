<?php

declare(strict_types=1);

return [
    'blob_unavailable' => [
        'title' => 'Content unavailable',
        'detail' => 'The stored content of this file is no longer available.',
    ],
    'media_attachment_not_found' => [
        'title' => 'Media attachment not found',
        'detail' => 'The requested media attachment does not exist or is not accessible in this scope.',
    ],
    'media_collection_limit_exceeded' => [
        'title' => 'Collection limit exceeded',
        'detail' => 'The media collection has reached its maximum number of files.',
    ],
    'media_mime_type_not_allowed' => [
        'title' => 'Media type not allowed',
        'detail' => 'The detected file type is not accepted by this media collection.',
    ],
    'media_file_too_large' => [
        'title' => 'File too large',
        'detail' => 'The file exceeds the maximum allowed size for this media collection.',
    ],
    'media_invalid_collection' => [
        'title' => 'Invalid media collection',
        'detail' => 'The specified media collection is not registered for this model.',
    ],
    'media_infected_content' => [
        'title' => 'Unsafe file content',
        'detail' => 'The uploaded file did not pass content security scanning.',
    ],
    'media_conversion_failed' => [
        'title' => 'Media conversion failed',
        'detail' => 'The requested media variant could not be generated.',
    ],
];
